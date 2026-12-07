<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\ReceiptsVoucher;
use App\Models\Sale;
use App\Models\VoucherMaster;

class TransactionService
{
    protected $voucherService;

    public function __construct(VoucherService $voucherService)
    {
        $this->voucherService = $voucherService;
    }

    /**
     * Create a Receipt Voucher from a Posted Sale using V2 standard.
     */
    /**
     * Create a Receipt Voucher from a Posted Sale using V2 standard.
     * Supports split payments (multiple accounts).
     */
    public function createReceiptFromSale(Sale $sale, array $accountIds = [], array $amounts = [], $changeAccountId = null)
    {
        \Log::info("TransactionService V2: Called for Sale ID {$sale->id}");

        // 1. Validation
        if ($sale->sale_status !== 'posted') {
            \Log::warning('TransactionService: Not posted, aborting.');

            return;
        }

        // Filter out empty or invalid entries
        $accountIds = array_filter($accountIds, function ($value) {
            return ! empty($value);
        });

        // Determine if we have valid input arrays, otherwise fallback to Sale Cash
        if (empty($accountIds)) {
            // Fallback: Check if Sale has a cash value (Legacy support or Hidden Input)
            $cash = $sale->cash ?? 0;
            if ($cash > 0) {
                \Log::info("TransactionService: Using fallback Cash amount: $cash");
                $balanceService = app(\App\Services\BalanceService::class);
                $accountIds = [$balanceService->getCashAccountId()];
                $amounts = [$cash];
            } else {
                \Log::info('TransactionService: No payment info provided (Credit Sale), aborting receipt creation.');

                return;
            }
        }

        try {
            $balanceService = app(\App\Services\BalanceService::class);
            $customerControlAccountId = $balanceService->getAccountsReceivableId();
            $totalReceived = 0;
            $lines = [];

            // 2. Prepare Debit Lines (Money In - accounts customer paid into)
            foreach ($accountIds as $index => $accId) {
                $amount = (float) ($amounts[$index] ?? 0);
                if ($amount > 0) {
                    $totalReceived += $amount;

                    $lines[] = [
                        'account_id' => $accId,
                        'debit' => $amount,
                        'credit' => 0,
                        'narration' => "Payment received from Invoice #{$sale->invoice_no}",
                    ];
                }
            }

            if ($totalReceived <= 0) {
                \Log::info('TransactionService: Total received amount is 0, skipping receipt voucher.');

                return;
            }

            // 3. Handle Change Given (Money Out from chosen change account)
            $changeAmount = 0;
            if ($sale->change > 0) {
                $changeAmount = (float) $sale->change;
            }

            if ($changeAmount > 0) {
                $actualChangeAccId = $changeAccountId ?: ($sale->change_account_id ?: $balanceService->getCashAccountId());
                
                $lines[] = [
                    'account_id' => $actualChangeAccId,
                    'debit' => 0,
                    'credit' => $changeAmount,
                    'narration' => "Change returned to customer for Invoice #{$sale->invoice_no}",
                ];
            }

            // 4. Net settlement applied to invoice / customer receivable
            $netPaid = $totalReceived - $changeAmount;
            if ($netPaid > 0) {
                $creditAccountId = $sale->customer_id ? $customerControlAccountId : $balanceService->getSalesRevenueId();
                $lines[] = [
                    'account_id' => $creditAccountId,
                    'debit' => 0,
                    'credit' => $netPaid,
                    'narration' => "Payment for Invoice #{$sale->invoice_no}",
                ];
            }

            // 5. Voucher Header
            $voucherData = [
                'voucher_type' => VoucherMaster::TYPE_RECEIPT,
                'date' => now()->format('Y-m-d'),
                'status' => VoucherMaster::STATUS_POSTED, // Auto-post
                'payment_from' => $sale->customer_id ? 'Customer' : 'Walk-in',
                'party_type' => $sale->customer_id ? Customer::class : null,
                'party_id' => $sale->customer_id,
                'remarks' => "Auto-Receipt for Sale Invoice #{$sale->invoice_no}. Received: $totalReceived" . ($changeAmount > 0 ? " (Change: $changeAmount)" : ""),
            ];

            // 6. Create via VoucherService
            $voucher = $this->voucherService->createVoucher($voucherData, $lines, auth()->id());

            // 7. SYNC TO LEGACY CUSTOMER LEDGER (Critical for "Customer Balance" view)
            if ($sale->customer_id) {
                $lastEntry = \App\Models\CustomerLedger::where('customer_id', $sale->customer_id)
                    ->lockForUpdate()
                    ->orderBy('id', 'desc')
                    ->first();

                $prevBal = $lastEntry ? $lastEntry->closing_balance : 0;
                $newBal = $prevBal - $netPaid;

                \Log::info("Legacy Ledger (Receipt): Customer #{$sale->customer_id}. Prev: {$prevBal} - Paid: {$netPaid} = New: {$newBal}");

                \App\Models\CustomerLedger::create([
                    'customer_id' => $sale->customer_id,
                    'admin_or_user_id' => auth()->id() ?? 1,
                    'description' => "Receipt #{$voucher->voucher_no} for Invoice #{$sale->invoice_no}",
                    'previous_balance' => $prevBal,
                    'closing_balance' => $newBal,
                    'opening_balance' => 0,
                ]);

                $cust = \App\Models\Customer::find($sale->customer_id);
                if ($cust) {
                    $cust->previous_balance = $newBal;
                    $cust->save();
                }
            }

            \Log::info("TransactionService: V2 Receipt Created: {$voucher->voucher_no} for net amount $netPaid (Received: $totalReceived, Change: $changeAmount)");

            return $voucher->voucher_no;

        } catch (\Exception $e) {
            \Log::error('TransactionService V2 Error: '.$e->getMessage());
        }
    }

    /**
     * Create a Payment Voucher for a Purchase.
     * Debit: Accounts Payable (Vendor) | Credit: Cash/Bank
     */
    public function createPaymentForPurchase(\App\Models\Purchase $purchase, array $accountIds = [], array $amounts = [])
    {
        \Log::info("TransactionService: Create Payment for Purchase #{$purchase->invoice_no}");

        // Filter valid inputs
        $accountIds = array_filter($accountIds, fn ($val) => ! empty($val));

        if (empty($accountIds)) {
            \Log::info('TransactionService: No payment accounts provided, skipping payment.');

            return;
        }

        try {
            $balanceService = app(\App\Services\BalanceService::class);
            $apAccountId = $balanceService->getAccountsPayableId(); // We need to ensure this method exists

            $totalPaid = 0;
            $lines = [];

            // 1. Prepare Credit Lines (Money Out - Cash/Bank)
            foreach ($accountIds as $index => $accId) {
                $amount = (float) ($amounts[$index] ?? 0);
                if ($amount > 0) {
                    $totalPaid += $amount;
                    $lines[] = [
                        'account_id' => $accId,
                        'debit' => 0,
                        'credit' => $amount, // Money leaving asset
                        'narration' => "Payment for Purchase #{$purchase->invoice_no}",
                    ];
                }
            }

            if ($totalPaid <= 0) {
                return;
            }

            // 2. Prepare Debit Line (Accounts Payable - Liability Decreases)
            $vendorName = '';
            if ($purchase->vendor) {
                $vendorName = $purchase->vendor->name;
            }

            $lines[] = [
                'account_id' => $apAccountId,
                'debit' => $totalPaid,
                'credit' => 0,
                'narration' => "Payment to Vendor {$vendorName}",
            ];

            // 3. Voucher Header
            $voucherData = [
                'voucher_type' => VoucherMaster::TYPE_PAYMENT,
                'date' => now()->format('Y-m-d'),
                'status' => VoucherMaster::STATUS_POSTED,
                'payment_from' => 'Vendor', // Or 'System'
                'party_type' => \App\Models\Vendor::class,
                'party_id' => $purchase->vendor_id,
                'remarks' => "Auto-Payment for Purchase #{$purchase->invoice_no}",
            ];

            // 4. Create Voucher
            $this->voucherService->createVoucher($voucherData, $lines, auth()->id());

            // 5. Update Legacy Vendor Ledger (Critical for consistency)
            if ($purchase->vendor_id) {
                // Fetch latest ledger to get current balance
                $lastEntry = \App\Models\VendorLedger::where('vendor_id', $purchase->vendor_id)
                    ->lockForUpdate() 
                    ->orderBy('id', 'desc')
                    ->first();

                $prevBal = $lastEntry ? $lastEntry->closing_balance : 0;
                // Payment reduces payable balance (Debit Vendor)
                // Note: Vendor balance in this system seems to be Credit-based (Payable = Positive)
                $newBal = $prevBal - $totalPaid;

                \Log::info("Legacy Ledger (Payment): Vendor #{$purchase->vendor_id}. Prev: {$prevBal} - Paid: {$totalPaid} = New: {$newBal}");

                \App\Models\VendorLedger::updateOrCreate(
                    ['vendor_id' => $purchase->vendor_id],
                    [
                        'admin_or_user_id' => auth()->id() ?? 1,
                        'previous_balance' => $prevBal,
                        'closing_balance' => $newBal,
                        'opening_balance' => $lastEntry ? $lastEntry->opening_balance : 0,
                    ]
                );
            }

            // Update Paid Amount in Purchase
            $purchase->paid_amount = $totalPaid;
            $purchase->due_amount = max(0, $purchase->net_amount - $purchase->paid_amount);
            $purchase->save();

            \Log::info("Payment Voucher Created for Purchase #{$purchase->invoice_no}");

        } catch (\Exception $e) {
            \Log::error('TransactionService Payment Error: '.$e->getMessage());
            throw $e;
        }
    }

    public function createPurchaseVoucher(\App\Models\Purchase $purchase)
    {
        \Log::info("TransactionService: Create Voucher for Purchase #{$purchase->invoice_no}");

        try {
            $balanceService = app(\App\Services\BalanceService::class);
            $expenseAccountId = $balanceService->getPurchaseExpenseId();
            $apAccountId = $balanceService->getAccountsPayableId();

            $lines = [];

            // 1. Debit Purchase Expense
            $lines[] = [
                'account_id' => $expenseAccountId,
                'debit' => $purchase->net_amount,
                'credit' => 0,
                'narration' => "Purchase Invoice #{$purchase->invoice_no}",
            ];

            // 2. Credit Accounts Payable (Vendor Liability)
            $lines[] = [
                'account_id' => $apAccountId,
                'debit' => 0,
                'credit' => $purchase->net_amount,
                'narration' => "Payable to Vendor " . ($purchase->vendor->name ?? ''),
            ];

            // 3. Voucher Header
            // Using TYPE_PAYMENT so it appears in 'all_Payment_vochers' listing as requested
            $voucherData = [
                'voucher_type' => \App\Models\VoucherMaster::TYPE_JOURNAL, 
                'date' => $purchase->purchase_date ? \Carbon\Carbon::parse($purchase->purchase_date)->format('Y-m-d') : now()->format('Y-m-d'),
                'status' => \App\Models\VoucherMaster::STATUS_POSTED,
                'party_type' => \App\Models\Vendor::class,
                'party_id' => $purchase->vendor_id,
                'remarks' => "Purchase Voucher #{$purchase->invoice_no}",
            ];

            // 4. Create Voucher
            $this->voucherService->createVoucher($voucherData, $lines, auth()->id());

            \Log::info("Purchase Voucher Created for Invoice #{$purchase->invoice_no}");

        } catch (\Exception $e) {
            \Log::error('TransactionService Purchase Voucher Error: ' . $e->getMessage());
            // We log but don't rethrow to avoid blocking main flow if config is missing
        }
    }
    
    /**
     * Create a Purchase Return Voucher (Debit Note).
     * Debit: Accounts Payable (Vendor) | Credit: Purchase Return / Inventory
     */
    public function createPurchaseReturnVoucher(\App\Models\PurchaseReturn $return)
    {
        \Log::info("TransactionService: Create Voucher for Purchase Return #{$return->return_invoice}");

        try {
            $balanceService = app(\App\Services\BalanceService::class);
            // Use Purchase Expense Account (Contra) or a specific Return Account
            $expenseAccountId = $balanceService->getPurchaseExpenseId(); 
            $apAccountId = $balanceService->getAccountsPayableId();

            $lines = [];

            // 1. Debit Accounts Payable (Vendor Liability Reduces)
            $lines[] = [
                'account_id' => $apAccountId,
                'debit' => $return->net_amount,
                'credit' => 0,
                'narration' => "Debit Note for Return #{$return->return_invoice}",
            ];

            // 2. Credit Purchase Expense (Inventory Value Reduces)
            $lines[] = [
                'account_id' => $expenseAccountId,
                'debit' => 0,
                'credit' => $return->net_amount,
                'narration' => "Purchase Return #{$return->return_invoice}",
            ];

            // 3. Voucher Header
            // Use Journal Type or a specific 'Debit Note' type if available. 
            // Using TYPE_JOURNAL for general ledger adjustment.
            $voucherData = [
                'voucher_type' => \App\Models\VoucherMaster::TYPE_JOURNAL, 
                'date' => $return->return_date ? \Carbon\Carbon::parse($return->return_date)->format('Y-m-d') : now()->format('Y-m-d'),
                'status' => \App\Models\VoucherMaster::STATUS_POSTED,
                'party_type' => \App\Models\Vendor::class,
                'party_id' => $return->vendor_id,
                'remarks' => $return->remarks ?? "Purchase Return #{$return->return_invoice}",
            ];

            // 4. Create Voucher
            $this->voucherService->createVoucher($voucherData, $lines, auth()->id());

            // 5. SYNC TO VENDOR LEDGER
            if ($return->vendor_id) {
                $lastEntry = \App\Models\VendorLedger::where('vendor_id', $return->vendor_id)
                    ->lockForUpdate()
                    ->orderBy('id', 'desc')
                    ->first();

                $prevBal = $lastEntry ? (float)$lastEntry->closing_balance : (float)(
                    \App\Models\Vendor::find($return->vendor_id)->opening_balance ?? 0
                );
                $creditToVendor = (float)$return->net_amount - (float)($return->paid ?? 0);
                $newBal = $prevBal - $creditToVendor;

                \App\Models\VendorLedger::create([
                    'vendor_id'        => $return->vendor_id,
                    'admin_or_user_id' => auth()->id() ?? 1,
                    'description'      => "Purchase Return #{$return->return_invoice}",
                    'previous_balance' => $prevBal,
                    'closing_balance'  => $newBal,
                    'opening_balance'  => 0,
                ]);

                $vendor = \App\Models\Vendor::find($return->vendor_id);
                if ($vendor) {
                    $vendor->previous_balance = $newBal;
                    $vendor->save();
                }

                // Adjust Purchase Dues
                $remainingCredit = $creditToVendor;
                if ($return->purchase_id && $remainingCredit > 0) {
                    $targetPur = \App\Models\Purchase::find($return->purchase_id);
                    if ($targetPur && (float)$targetPur->due_amount > 0) {
                        $adj = min((float)$targetPur->due_amount, $remainingCredit);
                        $targetPur->due_amount -= $adj;
                        $targetPur->paid_amount += $adj;
                        $targetPur->save();
                        $remainingCredit -= $adj;
                    }
                }

                if ($remainingCredit > 0) {
                    $pendingPurchases = \App\Models\Purchase::where('vendor_id', $return->vendor_id)
                        ->where('due_amount', '>', 0)
                        ->orderBy('purchase_date', 'asc')
                        ->orderBy('id', 'asc')
                        ->get();

                    foreach ($pendingPurchases as $pp) {
                        if ($remainingCredit <= 0) break;
                        $adj = min((float)$pp->due_amount, $remainingCredit);
                        $pp->due_amount -= $adj;
                        $pp->paid_amount += $adj;
                        $pp->save();
                        $remainingCredit -= $adj;
                    }
                }
            }

            \Log::info("Purchase Return Voucher Created for Invoice #{$return->return_invoice}");

        } catch (\Exception $e) {
            \Log::error('TransactionService Purchase Return Voucher Error: ' . $e->getMessage());
        }
    }

    /**
     * Create Journal Voucher for Sale Return (Credit Note)
     * Dr. Sales Revenue (Reduces Income)
     * Cr. Accounts Receivable (Reduces Customer Debt)
     */
    public function createSaleReturnVoucher(\App\Models\SaleReturn $return)
    {
        \Log::info("TransactionService: Create Voucher for Sale Return #{$return->return_invoice}");

        try {
            $balanceService = app(\App\Services\BalanceService::class);
            // Sales Revenue Account
            $salesRevenueId = $balanceService->getSalesRevenueId(); 
            $arAccountId = $balanceService->getAccountsReceivableId();

            $lines = [];

            // 1. Debit Sales Revenue (Income Reduces)
            $lines[] = [
                'account_id' => $salesRevenueId,
                'debit' => $return->net_amount,
                'credit' => 0,
                'narration' => "Credit Note for Return #{$return->return_invoice}",
            ];

            // 2. Credit Accounts Receivable (Customer Debt Reduces)
            $lines[] = [
                'account_id' => $arAccountId,
                'debit' => 0,
                'credit' => $return->net_amount,
                'narration' => "Sale Return #{$return->return_invoice}",
            ];

            // 3. Voucher Header
            $voucherData = [
                'voucher_type' => \App\Models\VoucherMaster::TYPE_JOURNAL, 
                'date' => $return->return_date ? \Carbon\Carbon::parse($return->return_date)->format('Y-m-d') : now()->format('Y-m-d'),
                'status' => \App\Models\VoucherMaster::STATUS_POSTED,
                'party_type' => \App\Models\Customer::class,
                'party_id' => $return->customer_id,
                'remarks' => $return->remarks ?? "Sale Return #{$return->return_invoice}",
            ];

            // 4. Create Voucher
            $this->voucherService->createVoucher($voucherData, $lines, auth()->id());

            // 5. SYNC TO CUSTOMER LEDGER & UPDATE OUTSTANDING BALANCES
            if ($return->customer_id) {
                $creditToCustomer = (float)$return->net_amount - (float)($return->paid ?? 0);
                if ($creditToCustomer > 0) {
                    $lastEntry = \App\Models\CustomerLedger::where('customer_id', $return->customer_id)
                        ->lockForUpdate()
                        ->orderBy('id', 'desc')
                        ->first();

                    $prevBal = $lastEntry ? (float)$lastEntry->closing_balance : (float)(
                        \App\Models\Customer::find($return->customer_id)->opening_balance ?? 0
                    );
                    $newBal = $prevBal - $creditToCustomer;

                    $saleRef = $return->sale ? " for Invoice #{$return->sale->invoice_no}" : "";
                    \App\Models\CustomerLedger::create([
                        'customer_id'      => $return->customer_id,
                        'admin_or_user_id' => auth()->id() ?? 1,
                        'description'      => "Sale Return #{$return->return_invoice}{$saleRef}",
                        'previous_balance' => $prevBal,
                        'closing_balance'  => $newBal,
                        'opening_balance'  => 0,
                    ]);

                    $cust = \App\Models\Customer::find($return->customer_id);
                    if ($cust) {
                        $cust->previous_balance = $newBal;
                        $cust->save();
                    }

                    // 6. Adjust Pending Invoice Dues (FIFO)
                    $remainingCredit = $creditToCustomer;
                    if ($return->sale_id && $remainingCredit > 0) {
                        $targetSale = \App\Models\Sale::find($return->sale_id);
                        if ($targetSale && (float)$targetSale->due_amount > 0) {
                            $adj = min((float)$targetSale->due_amount, $remainingCredit);
                            $targetSale->due_amount -= $adj;
                            $targetSale->paid_amount += $adj;
                            $targetSale->payment_status = $targetSale->due_amount <= 0 ? 'paid' : 'partial';
                            $targetSale->save();
                            $remainingCredit -= $adj;
                        }
                    }

                    if ($remainingCredit > 0) {
                        $pendingSales = \App\Models\Sale::where('customer_id', $return->customer_id)
                            ->whereNotIn('sale_status', ['cancelled', 'returned'])
                            ->where('due_amount', '>', 0)
                            ->orderBy('created_at', 'asc')
                            ->orderBy('id', 'asc')
                            ->get();

                        foreach ($pendingSales as $ps) {
                            if ($remainingCredit <= 0) break;
                            $adj = min((float)$ps->due_amount, $remainingCredit);
                            $ps->due_amount -= $adj;
                            $ps->paid_amount += $adj;
                            $ps->payment_status = $ps->due_amount <= 0 ? 'paid' : 'partial';
                            $ps->save();
                            $remainingCredit -= $adj;
                        }
                    }
                }
            }

            \Log::info("Sale Return Voucher Created for Invoice #{$return->return_invoice}");

        } catch (\Exception $e) {
            \Log::error('TransactionService Sale Return Voucher Error: ' . $e->getMessage());
        }
    }

    /**
     * Check whether text mentions `#<invoiceNo>` as an exact token so `#INV-1` never matches `#INV-10`.
     */
    public static function matchesInvoiceToken(?string $text, string $invoiceNo): bool
    {
        $invoiceNo = trim($invoiceNo);
        if ($invoiceNo === '' || $text === null || $text === '') {
            return false;
        }

        $pattern = '/(?:^|[^A-Za-z0-9_-])#' . preg_quote($invoiceNo, '/') . '(?![A-Za-z0-9_-])/';

        return (bool) preg_match($pattern, $text);
    }

    /**
     * Retrieve saved receipt allocations (account_id + amount) and change account for editing a sale.
     *
     * Priority:
     * 1. Receipt VoucherMaster + VoucherDetail debit lines created by createReceiptFromSale().
     * 2. Legacy JournalEntry cash/bank debit lines referencing this invoice.
     * 3. Legacy ReceiptsVoucher JSON allocations referencing this invoice.
     * 4. Sale header cash / paid_amount (for unposted bookings/quotations or legacy sales).
     */
    public function getReceiptDataForSale(Sale $sale, array $cashBankAccountIds = []): array
    {
        $invoiceNo = trim((string) ($sale->invoice_no ?? ''));
        $changeAccountId = $sale->change_account_id ? (int) $sale->change_account_id : null;
        $receipts = [];

        if (empty($cashBankAccountIds)) {
            $cashBankAccountIds = Account::whereHas('head', function ($q) {
                $q->whereIn('name', ['Cash', 'Bank']);
            })->pluck('id')->map(fn ($id) => (int) $id)->all();
        } else {
            $cashBankAccountIds = array_values(array_map('intval', $cashBankAccountIds));
        }

        // 1. Primary source: posted/draft receipt VoucherMaster rows for this invoice
        if ($invoiceNo !== '') {
            $vouchers = VoucherMaster::with('details')
                ->where('voucher_type', VoucherMaster::TYPE_RECEIPT)
                ->where('status', '!=', VoucherMaster::STATUS_CANCELLED)
                ->where(function ($q) use ($invoiceNo) {
                    $q->where('remarks', 'like', "%#{$invoiceNo}%")
                        ->orWhereHas('details', function ($dq) use ($invoiceNo) {
                            $dq->where('narration', 'like', "%#{$invoiceNo}%");
                        });
                })
                ->orderBy('id')
                ->get();

            foreach ($vouchers as $voucher) {
                $matchedVoucher = self::matchesInvoiceToken($voucher->remarks, $invoiceNo)
                    || $voucher->details->contains(fn ($d) => self::matchesInvoiceToken($d->narration, $invoiceNo));

                if (! $matchedVoucher) {
                    continue;
                }

                foreach ($voucher->details as $detail) {
                    $debit = (float) ($detail->debit ?? 0);
                    $credit = (float) ($detail->credit ?? 0);

                    if ($debit > 0 && $detail->account_id) {
                        $receipts[] = [
                            'account_id' => (int) $detail->account_id,
                            'amount' => round($debit, 2),
                        ];
                    }

                    if (! $changeAccountId && $credit > 0 && $detail->account_id && stripos((string) $detail->narration, 'change returned') !== false) {
                        $changeAccountId = (int) $detail->account_id;
                    }
                }
            }
        }

        // 2. Fallback: JournalEntry debit lines on Cash/Bank accounts referencing this invoice
        if (empty($receipts) && $invoiceNo !== '' && ! empty($cashBankAccountIds)) {
            $journalEntries = JournalEntry::whereIn('account_id', $cashBankAccountIds)
                ->where('debit', '>', 0)
                ->where('description', 'like', "%#{$invoiceNo}%")
                ->orderBy('id')
                ->get();

            foreach ($journalEntries as $entry) {
                $desc = (string) ($entry->description ?? '');
                $lowerDesc = strtolower($desc);
                if (str_contains($lowerDesc, 'reversal') || str_contains($lowerDesc, 'return') || str_contains($lowerDesc, 'refund')) {
                    continue;
                }
                if (self::matchesInvoiceToken($desc, $invoiceNo) && $entry->account_id) {
                    $receipts[] = [
                        'account_id' => (int) $entry->account_id,
                        'amount' => round((float) $entry->debit, 2),
                    ];
                }
            }
        }

        // 3. Fallback: Legacy ReceiptsVoucher records linked to this invoice
        if (empty($receipts) && $invoiceNo !== '') {
            $legacyVouchers = ReceiptsVoucher::where('remarks', 'like', "%#{$invoiceNo}%")
                ->orderBy('id')
                ->get();

            foreach ($legacyVouchers as $rv) {
                if (! self::matchesInvoiceToken($rv->remarks, $invoiceNo)) {
                    continue;
                }
                $accIds = json_decode($rv->row_account_id ?? '[]', true);
                $amounts = json_decode($rv->row_amount ?? '[]', true);
                if (! is_array($accIds) || ! is_array($amounts)) {
                    continue;
                }
                foreach ($accIds as $idx => $accId) {
                    $amt = (float) ($amounts[$idx] ?? 0);
                    if (! empty($accId) && $amt > 0) {
                        $receipts[] = [
                            'account_id' => (int) $accId,
                            'amount' => round($amt, 2),
                        ];
                    }
                }
            }
        }

        // 4. Fallback: Sale header cash / paid_amount (bookings, quotations, or header-only legacy sales)
        if (empty($receipts)) {
            $rawCash = (float) ($sale->cash ?? 0);
            $fallbackAmount = $rawCash > 0 ? $rawCash : (float) ($sale->paid_amount ?? 0);

            if ($fallbackAmount > 0) {
                $fallbackAccountId = $changeAccountId ?: $this->resolveDefaultReceiptAccountId($cashBankAccountIds);
                if ($fallbackAccountId) {
                    $receipts[] = [
                        'account_id' => (int) $fallbackAccountId,
                        'amount' => round($fallbackAmount, 2),
                    ];
                }
            }
        }

        return [
            'receipts' => $receipts,
            'change_account_id' => $changeAccountId,
        ];
    }

    /**
     * Resolve the default Cash/Easypaisa receipt account ID for fallback rows.
     */
    private function resolveDefaultReceiptAccountId(array $cashBankAccountIds = []): ?int
    {
        if (! empty($cashBankAccountIds)) {
            $preferred = Account::whereIn('id', $cashBankAccountIds)
                ->orderBy('title')
                ->get()
                ->first(function ($acc) {
                    $title = strtolower((string) $acc->title);

                    return str_contains($title, 'cash') || str_contains($title, 'easypaisa');
                });

            if ($preferred) {
                return (int) $preferred->id;
            }

            return (int) $cashBankAccountIds[0];
        }

        try {
            return app(BalanceService::class)->getCashAccountId();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
