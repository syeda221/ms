<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\AccountHead;
use App\Models\ExpenseCategory;
use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\ExpenseVoucher;
use App\Models\Narration;
use App\Models\PaymentVoucher;
use App\Models\ReceiptsVoucher;
use App\Models\VendorLedger;
use App\Models\Voucher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class VoucherController extends Controller
{
    public function index($type)
    {

        // Sirf selected type ka data laa lo
        $vouchers = Voucher::where('voucher_type', $type)->latest()->get();
        $narration = Narration::where('expense_head', $type)->get();

        return view('admin_panel.accounts.expenses', [
            'vouchers' => $vouchers,
            'type' => $type,
            'narration' => $narration,
        ]);
    }

    public function store(Request $request)
    {
        // Validate that arrays are present and match in length
        $request->validate([
            'date' => 'required',
            'type' => 'required',
            'person' => 'required',
            'narration' => 'required',
            'amount' => 'required',
        ]);

        // Loop through each row and create a voucher
        foreach ($request->date as $index => $date) {
            Voucher::create([
                'voucher_type' => $request->sub_head,
                'sales_officer' => auth()->user()->name,
                'date' => $date,
                'type' => $request->type[$index],
                'person' => $request->person[$index],
                'sub_head' => $request->sub_head[$index] ?? null,
                'narration' => $request->narration[$index],
                'amount' => $request->amount[$index],
                'status' => 'draft',
            ]);
        }

        return back()->with('success', 'Vouchers saved successfully!');
    }

    /**
     * Display the specified resource.
     */
    public function show(Voucher $voucher)
    {
        //
    }

    public function receipt($id)
    {
        $voucher = Voucher::findOrFail($id);

        $customerName = $voucher->person; // Default
        $customerAddress = '-';
        $closingBalance = 0;

        // yahan accounts bhi show karwayn all heads
        // bank cash
        if ($voucher->type === 'Main Customer' && $voucher->mainCustomer) {
            $customerName = $voucher->mainCustomer->customer_name;
            $customerAddress = $voucher->mainCustomer->address;
            $closingBalance = $voucher->mainCustomer->closing_balance;
        } elseif ($voucher->type === 'Sub Customer' && $voucher->subCustomer) {
            $customerName = $voucher->subCustomer->customer_name;
            $customerAddress = $voucher->subCustomer->address;
            $closingBalance = $voucher->subCustomer->closing_balance;
        }

        return view('admin_panel.accounts.receipt', compact('voucher', 'customerName', 'customerAddress', 'closingBalance'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Voucher $voucher)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Voucher $voucher)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Voucher $voucher)
    {
        //
    }

    public function all_recepit_vochers()
    {
        // V2: Fetch Receipt Vouchers only
        $receipts = \App\Models\VoucherMaster::where('voucher_type', \App\Models\VoucherMaster::TYPE_RECEIPT)
            ->with('party') // Eager load the polymorphic party
            ->orderBy('id', 'DESC')
            ->get();

        foreach ($receipts as $voucher) {
            $typeLabel = '-';
            $partyName = '-';

            if ($voucher->party) {
                // Determine Label from Class Name
                $class = get_class($voucher->party);
                if (str_contains($class, 'Customer')) {
                    $typeLabel = 'Customer';
                    $partyName = $voucher->party->customer_name ?? $voucher->party->name ?? '-';
                } elseif (str_contains($class, 'Vendor')) {
                    $typeLabel = 'Vendor';
                    $partyName = $voucher->party->name ?? '-';
                } elseif (str_contains($class, 'Account')) {
                    $typeLabel = 'Account';
                    $partyName = $voucher->party->title ?? '-';
                } else {
                    $typeLabel = class_basename($class);
                    $partyName = $voucher->party->name ?? '-';
                }
            }

            // Attach for View
            $voucher->type_label = $typeLabel;
            $voucher->party_name = $partyName;

            // Map old fields to new fields for View compatibility (or update View)
            // View uses: rvid, receipt_date, entry_date
            $voucher->rvid = $voucher->voucher_no;
            $voucher->receipt_date = $voucher->date->format('Y-m-d');
            $voucher->entry_date = $voucher->created_at->format('Y-m-d');

            // Fix: Map total_amount to amount for View compatibility
            if (! isset($voucher->amount)) {
                $voucher->amount = $voucher->total_amount;
            }
        }

        return view('admin_panel.vochers.all_recepit_vochers', compact('receipts'));
    }

    public function print($id)
    {
        \Log::info('Print Voucher Requested. ID: '.$id);

        // 0. Party Transfer / Internal Transfer (Only if explicitly marked in remarks)
        $partyTransfer = \App\Models\VoucherMaster::where('id', $id)
            ->whereIn('voucher_type', [\App\Models\VoucherMaster::TYPE_JOURNAL, \App\Models\VoucherMaster::TYPE_CONTRA, 'transfer'])
            ->where(function($q) {
                $q->where('remarks', 'like', '%Party Transfer:%')
                  ->orWhere('remarks', 'like', '%Internal Transfer:%');
            })
            ->first();

        if ($partyTransfer) {
            $partyTransfer->load(['details.account']);

            $sourceName = '';
            $destName = '';
            if ($partyTransfer->remarks && (str_contains($partyTransfer->remarks, 'Party Transfer:') || str_contains($partyTransfer->remarks, 'Internal Transfer:'))) {
                $parts = explode('->', $partyTransfer->remarks);
                $srcPart = trim(preg_replace('/^(Party|Internal)\s*Transfer:\s*/i', '', $parts[0]));
                $sourceName = $srcPart;
                if (isset($parts[1])) {
                    $destPart = trim(explode('|', $parts[1])[0]);
                    $destName = $destPart;
                }
            } else {
                $sourceName = $partyTransfer->remarks ?: 'Transfer';
            }

            $rows = [];
            foreach ($partyTransfer->details as $detail) {
                $rows[] = [
                    'account_name' => $detail->account->title ?? '-',
                    'narration'    => $detail->narration,
                    'debit'        => (float) $detail->debit,
                    'credit'       => (float) $detail->credit,
                ];
            }

            return view('admin_panel.vochers.party_transfer_print', compact('partyTransfer', 'sourceName', 'destName', 'rows'));
        }

        // 1. Try ReceiptsVoucher first (Direct ID, RVID, or resolved via VoucherMaster remarks)
        $legacyRec = ReceiptsVoucher::where('id', $id)->orWhere('rvid', $id)->first();
        if (! $legacyRec) {
            $vmCheck = \App\Models\VoucherMaster::find($id);
            if ($vmCheck && $vmCheck->remarks) {
                if (preg_match('/(?:Ref:\s*|#)(RVID-[0-9]+)/i', $vmCheck->remarks, $m)) {
                    $legacyRec = ReceiptsVoucher::where('rvid', $m[1])->first();
                }
            }
        }

        if ($legacyRec) {
            $voucher = $legacyRec;
            $voucher->account_head_ids = json_decode($voucher->row_account_head, true) ?? [];
            $voucher->account_ids      = json_decode($voucher->row_account_id, true) ?? [];
            $voucher->discount_values  = json_decode($voucher->discount_value, true) ?? [];
            $voucher->rates            = json_decode($voucher->rate, true) ?? [];
            $voucher->amounts          = json_decode($voucher->amount, true) ?? [];
            $voucher->narrations       = json_decode($voucher->narration_id, true) ?? [];

            $rows = [];
            if (!empty($voucher->account_ids)) {
                foreach ($voucher->account_ids as $index => $accountId) {
                    $account     = DB::table('accounts')->where('id', $accountId)->first();
                    $accountHead = isset($voucher->account_head_ids[$index])
                        ? DB::table('account_heads')->where('id', $voucher->account_head_ids[$index])->first()
                        : null;

                    $rows[] = [
                        'account_id'   => $accountId,
                        'account_name' => $account->title ?? '—',
                        'amount'       => (float) ($voucher->amounts[$index] ?? 0),
                        'narration'    => $voucher->narrations[$index] ?? '—',
                        'head_name'    => $accountHead->name ?? '—',
                    ];
                }
            }

            $party = null;
            $previousBalance = 0.0;
            $balanceAfter = 0.0;

            if ($voucher->type === 'vendor') {
                $party = DB::table('vendors')->where('id', $voucher->party_id)->first();
                $cleanRvid = preg_replace('/[^0-9]/', '', (string)$voucher->rvid);
                $ledger = DB::table('vendor_ledgers')
                    ->where('vendor_id', $voucher->party_id)
                    ->where(function($q) use ($voucher, $cleanRvid) {
                        $q->where('description', 'like', "%{$voucher->rvid}%");
                        if ($cleanRvid) {
                            $q->orWhere('description', 'like', "%RVID-{$cleanRvid}%")
                              ->orWhere('description', 'like', "%RVID-0{$cleanRvid}%");
                        }
                    })
                    ->orderByDesc('id')
                    ->first();

                if ($ledger) {
                    $previousBalance = (float) $ledger->previous_balance;
                    $balanceAfter = (float) $ledger->closing_balance;
                } else {
                    $priorLedger = DB::table('vendor_ledgers')
                        ->where('vendor_id', $voucher->party_id)
                        ->where(function($q) use ($voucher, $cleanRvid) {
                            $q->where('description', 'not like', "%{$voucher->rvid}%");
                            if ($cleanRvid) {
                                $q->where('description', 'not like', "%RVID-{$cleanRvid}%")
                                  ->where('description', 'not like', "%RVID-0{$cleanRvid}%");
                            }
                        })
                        ->where('created_at', '<=', $voucher->created_at)
                        ->orderByDesc('id')
                        ->first();
                    $previousBalance = $priorLedger ? (float) $priorLedger->closing_balance : (float) ($party->opening_balance ?? 0.0);
                    $balanceAfter = $previousBalance + (float) $voucher->total_amount;
                }
            } elseif (in_array($voucher->type, ['customer', 'walkin'])) {
                $party = DB::table('customers')->where('id', $voucher->party_id)->first();
                $cleanRvid = preg_replace('/[^0-9]/', '', (string)$voucher->rvid);
                $ledger = DB::table('customer_ledgers')
                    ->where('customer_id', $voucher->party_id)
                    ->where(function($q) use ($voucher, $cleanRvid) {
                        $q->where('description', 'like', "%{$voucher->rvid}%");
                        if ($cleanRvid) {
                            $q->orWhere('description', 'like', "%RVID-{$cleanRvid}%")
                              ->orWhere('description', 'like', "%RVID-0{$cleanRvid}%");
                        }
                    })
                    ->orderByDesc('id')
                    ->first();

                if ($ledger) {
                    $previousBalance = (float) $ledger->previous_balance;
                    $balanceAfter = (float) $ledger->closing_balance;
                } else {
                    $priorLedger = DB::table('customer_ledgers')
                        ->where('customer_id', $voucher->party_id)
                        ->where(function($q) use ($voucher, $cleanRvid) {
                            $q->where('description', 'not like', "%{$voucher->rvid}%");
                            if ($cleanRvid) {
                                $q->where('description', 'not like', "%RVID-{$cleanRvid}%")
                                  ->where('description', 'not like', "%RVID-0{$cleanRvid}%");
                            }
                        })
                        ->where('created_at', '<=', $voucher->created_at)
                        ->orderByDesc('id')
                        ->first();
                    $previousBalance = $priorLedger ? (float) $priorLedger->closing_balance : (float) ($party->opening_balance ?? 0.0);
                    $balanceAfter = $previousBalance - (float) $voucher->total_amount;
                }
            } elseif (is_numeric($voucher->type)) {
                $accountHead = DB::table('account_heads')->where('id', $voucher->type)->first();
                $account     = DB::table('accounts')->where('id', $voucher->party_id)->first();
                if ($account) {
                    $party = (object) [
                        'name'      => $account->title ?? '—',
                        'address'   => '—',
                        'phone'     => $account->account_code ?? '—',
                        'head_name' => $accountHead->name ?? '—',
                    ];
                }
                $balanceAfter = $previousBalance - (float) $voucher->total_amount;
            }

            $allocations = \App\Models\PaymentAllocation::with(['sale'])
                ->where('voucher_type', 'receipt')
                ->where(function($q) use ($voucher) {
                    $q->where('voucher_id', $voucher->id)
                      ->orWhere('voucher_no', $voucher->rvid);
                })
                ->get();

            return view('admin_panel.vochers.print', compact('voucher', 'rows', 'party', 'previousBalance', 'balanceAfter', 'allocations'));
        }

        // 2. Fallback: Pure V2 VoucherMaster of type receipt
        $voucherV2 = \App\Models\VoucherMaster::where('id', $id)
            ->where('voucher_type', \App\Models\VoucherMaster::TYPE_RECEIPT)
            ->first();

        if ($voucherV2) {
            \Log::info('Found V2 Voucher: '.$voucherV2->voucher_no);
            $voucherV2->load(['details.account', 'party']);

            $debitSum = (float) $voucherV2->details->where('debit', '>', 0)->sum('debit');
            $voucherAmount = $debitSum > 0 ? $debitSum : (float) ($voucherV2->total_amount ?: $voucherV2->amount);

            $voucher = (object) [
                'id'           => $voucherV2->id,
                'rvid'         => $voucherV2->voucher_no,
                'receipt_date' => $voucherV2->date ? $voucherV2->date->format('Y-m-d') : now()->format('Y-m-d'),
                'total_amount' => $voucherAmount,
                'remarks'      => $voucherV2->remarks,
                'type'         => $voucherV2->party_type === \App\Models\Vendor::class ? 'vendor' : 'customer',
                'party_id'     => $voucherV2->party_id,
            ];

            $rows = [];
            foreach ($voucherV2->details as $d) {
                if ($d->debit > 0) {
                    $rows[] = [
                        'account_id'   => $d->account_id,
                        'account_name' => $d->account->title ?? '—',
                        'amount'       => (float) $d->debit,
                        'narration'    => $d->narration ?: ($voucherV2->remarks ?: '—'),
                        'head_name'    => '—',
                    ];
                }
            }

            $party = $voucherV2->party;
            $previousBalance = 0.0;
            $balanceAfter = 0.0;

            if ($voucher->type === 'customer' && $voucher->party_id) {
                $party = DB::table('customers')->where('id', $voucher->party_id)->first();
                $cleanRvid = preg_replace('/[^0-9]/', '', (string)$voucher->rvid);
                $ledger = DB::table('customer_ledgers')
                    ->where('customer_id', $voucher->party_id)
                    ->where(function($q) use ($voucher, $cleanRvid) {
                        $q->where('description', 'like', "%{$voucher->rvid}%");
                        if ($cleanRvid) {
                            $q->orWhere('description', 'like', "%RVID-{$cleanRvid}%")
                              ->orWhere('description', 'like', "%RVID-0{$cleanRvid}%");
                        }
                    })
                    ->orderByDesc('id')
                    ->first();
                if ($ledger) {
                    $previousBalance = (float) $ledger->previous_balance;
                    $balanceAfter = (float) $ledger->closing_balance;
                } else {
                    $balanceAfter = app(\App\Services\BalanceService::class)->getCustomerBalance((int) $voucher->party_id);
                    $previousBalance = $balanceAfter + (float) $voucher->total_amount;
                }
            }

            $allocations = \App\Models\PaymentAllocation::where('voucher_type', 'receipt')
                ->where('voucher_id', $voucherV2->id)
                ->get();

            return view('admin_panel.vochers.print', compact('voucher', 'rows', 'party', 'previousBalance', 'balanceAfter', 'allocations'));
        }

        abort(404, 'Receipt Voucher not found');
    }

    public function getAccountsByHead($headId)
    {
        $accounts = Account::where('head_id', $headId)->where('status', 1)->get();

        // echo "<pre>";
        // print_r($accounts);
        // echo "</pre>";
        // dd();
        return response()->json($accounts);
    }

    public function getOpeningBalance($type, $id)
    {
        if ($type === 'customer' || $type === 'walkin') {
            $customer = Customer::find($id);

            // echo "<pre>";
            // print_r($customer);
            // echo "<pre>";
            // dd();
            return response()->json([
                'opening_balance' => $customer->opening_balance ?? 0,
            ]);
        }

        // Account case
        $account = AccountHead::find($id);

        return response()->json([
            'opening_balance' => $account->opening_balance ?? 0,
        ]);
    }

    public function recepit_vochers()
    {
        $narrations = \App\Models\Narration::where('expense_head', 'Receipts Voucher')
            ->pluck('narration', 'id');
        $AccountHeads = AccountHead::whereIn('name', ['Cash', 'bank', 'cash', 'Bank'])->get();

        // echo "<pre>";
        // print_r($AccountHeads) ;
        // echo "<pre>";
        // dd();

        // Last RVID nikalna
        $lastVoucher = \App\Models\ReceiptsVoucher::latest('id')->first();

        // Next ID generate karna
        $nextId = $lastVoucher ? $lastVoucher->id + 1 : 1;
        $nextRvid = 'RVID-'.str_pad($nextId, 3, '0', STR_PAD_LEFT);

        return view('admin_panel.vochers.reciepts_vouchers', compact('narrations', 'AccountHeads', 'nextRvid'));
    }

    public function store_rec_vochers(Request $request)
    {
        $normalizedReceiptDate = $this->normalizeVoucherDate($request->receipt_date ?: $request->payment_date);
        $normalizedEntryDate = $this->normalizeVoucherDate($request->entry_date ?: $normalizedReceiptDate);
        $request->merge([
            'receipt_date' => $normalizedReceiptDate,
            'entry_date' => $normalizedEntryDate,
            'row_account_id' => $request->filled('row_account_id') ? $request->row_account_id : ($request->filled('header_account_id') ? [$request->header_account_id] : null),
        ]);

        $request->validate([
            'vendor_type' => 'required',
            'vendor_id' => 'required',
            'row_account_id' => 'required|array|min:1',
            'amount' => 'required|array|min:1',
        ]);

        // Compute authoritative total from valid (account_id, amount > 0) rows
        $validRows = [];
        $computedTotal = 0.0;
        foreach ($request->input('row_account_id', []) as $idx => $accId) {
            $amt = (float) ($request->input("amount.{$idx}", 0));
            if (!empty($accId) && $amt > 0) {
                $validRows[] = [
                    'account_id' => (int) $accId,
                    'amount' => round($amt, 2),
                    'narration' => $request->input("narration_text.{$idx}") ?: 'Receipt',
                ];
                $computedTotal += round($amt, 2);
            }
        }
        $computedTotal = round($computedTotal, 2);
        if (empty($validRows) || $computedTotal <= 0) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'amount' => 'Please select a valid Deposit Account and enter an amount greater than 0.',
            ]);
        }
        $request->merge(['total_amount' => $computedTotal]);

        DB::beginTransaction();
        try {
            $rvid = $request->rvid ?: \App\Models\ReceiptsVoucher::generateRVID(auth()->id());
            $narrationIds = [];

            if ($request->narration_id && is_array($request->narration_id)) {
                foreach ($request->narration_id as $index => $narrId) {
                    $manualText = $request->narration_text[$index] ?? null;
                    $manualType = $request->narration_type_text[$index] ?? 'Manual';

                    if (empty($narrId) && ! empty($manualText)) {
                        // Auto expense_head set based on voucher type
                        $expenseHead = 'Receipts Voucher';
                        if (stripos($manualType, 'Receipt') !== false || $request->voucher_type == 'receipt') {
                            $expenseHead = 'Receipts Voucher';
                        }

                        $new = \App\Models\Narration::create([
                            'expense_head' => $expenseHead,
                            'narration' => $manualText,
                        ]);

                        $narrationIds[] = (string) $new->id; // store as string → ["7"]
                    } else {
                        $narrationIds[] = (string) $narrId; // force string format
                    }
                }
            }

            $voucherData = [
                'rvid' => $rvid,
                'receipt_date' => $request->receipt_date,
                'entry_date' => $request->entry_date,
                'type' => $request->vendor_type,
                'party_id' => $request->vendor_id,
                'tel' => $request->tel,
                'remarks' => $request->remarks,

                'narration_id' => json_encode($narrationIds),
                'reference_no' => json_encode($request->reference_no),
                'row_account_head' => json_encode($request->row_account_head),
                'row_account_id' => json_encode($request->row_account_id),
                'discount_value' => json_encode($request->discount_value),
                // 'kg'               => json_encode($request->kg),
                'rate' => json_encode($request->rate),
                'amount' => json_encode($request->amount),
                'total_amount' => $request->total_amount,
                'processed' => true,
            ];

            $rec = ReceiptsVoucher::create($voucherData);

            // ✅ BILL-BY-BILL PAYMENT ALLOCATIONS (FIFO / MANUAL)
            if ($request->has('allocations') && is_array($request->allocations)) {
                foreach ($request->allocations as $invoiceId => $allocData) {
                    $allocAmt = isset($allocData['amount']) ? (float) $allocData['amount'] : 0;
                    if ($allocAmt > 0) {
                        \App\Models\PaymentAllocation::create([
                            'voucher_type' => 'receipt',
                            'voucher_id'   => $rec->id,
                            'voucher_no'   => $rvid,
                            'invoice_type' => 'sale',
                            'invoice_id'   => $invoiceId,
                            'invoice_no'   => $allocData['invoice_no'] ?? null,
                            'amount'       => $allocAmt,
                            'date'         => $request->receipt_date,
                        ]);

                        $sale = \App\Models\Sale::lockForUpdate()->find($invoiceId);
                        if ($sale) {
                            $newPaid = (float) $sale->paid_amount + $allocAmt;
                            $newDue = max(0, (float) $sale->total_net - $newPaid);
                            $sale->update([
                                'paid_amount'    => $newPaid,
                                'due_amount'     => $newDue,
                                'payment_status' => $newDue <= 0 ? 'paid' : 'partial',
                            ]);
                        }
                    }
                }
            }

            // ✅ V2 VOUCHER INTEGRATION (Atomic — never swallow errors)
            \Log::info('V2 Integration Start. Type: '.$request->vendor_type.', ID: '.$request->vendor_id);

            $vType = strtolower($request->vendor_type);
            $partyType = null;
            $creditAccountId = null;
            $balanceService = app(\App\Services\BalanceService::class);

            if ($vType == 'customer' || $vType == 'walkin') {
                $partyType = \App\Models\Customer::class;
                $creditAccountId = $balanceService->getAccountsReceivableId();
            } elseif ($vType == 'vendor') {
                $partyType = \App\Models\Vendor::class;
                $creditAccountId = $balanceService->getAccountsPayableId();
            } else {
                $partyType = \App\Models\Account::class;
                $creditAccountId = $request->vendor_id;
            }

            if (!$creditAccountId) {
                throw new \Exception("Control/Credit account could not be resolved for party type: {$vType}");
            }

            $v2Lines = [];
            foreach ($validRows as $row) {
                $v2Lines[] = [
                    'account_id' => $row['account_id'],
                    'debit' => $row['amount'],
                    'credit' => 0,
                    'narration' => $row['narration'],
                ];
            }

            $totalAmt = $computedTotal;
            $v2Lines[] = [
                'account_id' => $creditAccountId,
                'debit' => 0,
                'credit' => $totalAmt,
                'narration' => 'Receipt from '.$request->vendor_type,
            ];

            app(\App\Services\VoucherService::class)->createVoucher([
                'voucher_type' => 'receipt',
                'date' => $request->receipt_date,
                'status' => 'posted',
                'party_type' => $partyType,
                'party_id' => $request->vendor_id,
                'remarks' => trim(($request->remarks ?? '')." (Ref: $rvid)"),
            ], $v2Lines, auth()->id());

            // ✅ Also update CustomerLedger / VendorLedger & sync master balance
            if (($vType == 'customer' || $vType == 'walkin') && $totalAmt > 0) {
                $latestLedger = CustomerLedger::where('customer_id', $request->vendor_id)->latest('id')->first();
                $prevBal = $latestLedger ? (float) $latestLedger->closing_balance : (float) (
                    \App\Models\Customer::find($request->vendor_id)->opening_balance ?? 0
                );
                $newBal = $prevBal - $totalAmt;
                CustomerLedger::create([
                    'customer_id'      => $request->vendor_id,
                    'admin_or_user_id' => auth()->id() ?? 1,
                    'previous_balance' => $prevBal,
                    'opening_balance'  => 0,
                    'closing_balance'  => $newBal,
                    'description'      => 'Receipt Voucher '.$rvid,
                ]);

                $cust = \App\Models\Customer::find($request->vendor_id);
                if ($cust) {
                    $cust->previous_balance = $balanceService->getCustomerBalance((int) $request->vendor_id);
                    $cust->save();
                }
            } elseif ($vType == 'vendor' && $totalAmt > 0) {
                $latestLedger = VendorLedger::where('vendor_id', $request->vendor_id)->latest('id')->first();
                $prevBal = $latestLedger ? (float) $latestLedger->closing_balance : (float) (
                    \App\Models\Vendor::find($request->vendor_id)->opening_balance ?? 0
                );
                $newBal = $prevBal + $totalAmt;
                VendorLedger::create([
                    'vendor_id'        => $request->vendor_id,
                    'admin_or_user_id' => auth()->id() ?? 1,
                    'previous_balance' => $prevBal,
                    'opening_balance'  => 0,
                    'closing_balance'  => $newBal,
                    'description'      => 'Receipt Voucher '.$rvid,
                ]);

                $vend = \App\Models\Vendor::find($request->vendor_id);
                if ($vend) {
                    $vend->previous_balance = $balanceService->getVendorBalance((int) $request->vendor_id);
                    $vend->save();
                }
            }

            DB::commit();

            $targetPrintId = $rec->id;

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Receipt Voucher saved successfully!',
                    'voucher_id' => $targetPrintId,
                    'print_url' => route('print', $targetPrintId),
                    'all_vouchers_url' => route('all_recepit_vochers'),
                ]);
            }

            return redirect()->route('print', $targetPrintId)->with('success', 'Receipt Voucher saved successfully!');
        } catch (\Exception $e) {
            DB::rollBack();

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }

            return back()->with('error', $e->getMessage());
        }
    }

    public function Payment_vochers()
    {
        $narrations = \App\Models\Narration::where('expense_head', 'Payment voucher')
            ->pluck('narration', 'id');
        $AccountHeads = AccountHead::whereIn('name', ['Cash', 'bank', 'cash', 'Bank'])->get();
        // echo"<pre>";
        // print_r($AccountHeads);
        // echo"</pre>";
        // dd();

        // Last RVID nikalna
        $lastVoucher = \App\Models\PaymentVoucher::latest('id')->first();

        // Next ID generate karna
        $nextId = $lastVoucher ? $lastVoucher->id + 1 : 1;
        $nextPVID = 'PVID-'.str_pad($nextId, 3, '0', STR_PAD_LEFT);

        return view('admin_panel.vochers.payment_vochers.payment_vouchers', compact('narrations', 'AccountHeads', 'nextPVID'));
    }

    public function store_Pay_vochers(Request $request)
    {
        $normalizedReceiptDate = $this->normalizeVoucherDate($request->receipt_date ?: $request->payment_date);
        $normalizedEntryDate = $this->normalizeVoucherDate($request->entry_date ?: $normalizedReceiptDate);
        $request->merge([
            'receipt_date' => $normalizedReceiptDate,
            'entry_date' => $normalizedEntryDate,
            'row_account_id' => $request->filled('row_account_id') ? $request->row_account_id : ($request->filled('header_account_id') ? [$request->header_account_id] : null),
        ]);

        $request->validate([
            'vendor_type' => 'required',
            'vendor_id' => 'required',
            'row_account_id' => 'required|array|min:1',
            'amount' => 'required|array|min:1',
        ]);

        // Compute authoritative total from valid (account_id, amount > 0) rows
        $validRows = [];
        $computedTotal = 0.0;
        foreach ($request->input('row_account_id', []) as $idx => $accId) {
            $amt = (float) ($request->input("amount.{$idx}", 0));
            if (!empty($accId) && $amt > 0) {
                $validRows[] = [
                    'account_id' => (int) $accId,
                    'amount' => round($amt, 2),
                    'narration' => $request->input("narration_text.{$idx}") ?: 'Receipt',
                ];
                $computedTotal += round($amt, 2);
            }
        }
        $computedTotal = round($computedTotal, 2);
        if (empty($validRows) || $computedTotal <= 0) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'amount' => 'Please select a valid Deposit Account and enter an amount greater than 0.',
            ]);
        }
        $request->merge(['total_amount' => $computedTotal]);

        DB::beginTransaction();
        try {
            $pvid = PaymentVoucher::generateInvoiceNo();
            $narrationIds = [];

            // Narration handling (assuming multiple narrations from table)
            if ($request->narration_id) {
                foreach ($request->narration_id as $index => $narrId) {
                    $manualText = $request->narration_text[$index] ?? null;
                    if (empty($narrId) && ! empty($manualText)) {
                        $new = \App\Models\Narration::create([
                            'expense_head' => 'Payment voucher',
                            'narration' => $manualText,
                        ]);
                        $narrationIds[] = (string) $new->id;
                    } else {
                        $narrationIds[] = (string) $narrId;
                    }
                }
            }

            // In this new design:
            // Header = Source (Account) -> row_account_id (Single)
            // Table = Destination (Party) -> vendor_type[], vendor_id[] (Multiple)

            $voucherData = [
                'pvid' => $pvid,
                'receipt_date' => $request->receipt_date,
                'entry_date' => $request->entry_date,

                // Store Header Source as single values
                'row_account_head' => $request->header_account_head,
                'row_account_id' => $request->header_account_id,
                'remarks' => $request->remarks,

                // Store Table Destinations as JSON
                'type' => json_encode($request->vendor_type),
                'party_id' => json_encode($request->vendor_id),
                'narration_id' => json_encode($narrationIds),
                'reference_no' => json_encode($request->reference_no),
                'discount_value' => json_encode($request->discount_value),
                'rate' => json_encode($request->rate),
                'amount' => json_encode($request->amount),
                'total_amount' => $request->total_amount,
            ];

            $payment = PaymentVoucher::create($voucherData);

            // ✅ BILL-BY-BILL PAYMENT ALLOCATIONS (FOR VENDOR BILLS)
            if ($request->has('allocations') && is_array($request->allocations)) {
                foreach ($request->allocations as $invoiceId => $allocData) {
                    $allocAmt = isset($allocData['amount']) ? (float) $allocData['amount'] : 0;
                    if ($allocAmt > 0) {
                        \App\Models\PaymentAllocation::create([
                            'voucher_type' => 'payment',
                            'voucher_id'   => $payment->id,
                            'voucher_no'   => $pvid,
                            'invoice_type' => 'purchase',
                            'invoice_id'   => $invoiceId,
                            'invoice_no'   => $allocData['invoice_no'] ?? null,
                            'amount'       => $allocAmt,
                            'date'         => $request->receipt_date,
                        ]);

                        $purchase = \App\Models\Purchase::lockForUpdate()->find($invoiceId);
                        if ($purchase) {
                            $newPaid = (float) $purchase->paid_amount + $allocAmt;
                            $newDue = max(0, (float) $purchase->net_amount - $newPaid);
                            $purchase->update([
                                'paid_amount'    => $newPaid,
                                'due_amount'     => $newDue,
                                'payment_status' => $newDue <= 0 ? 'paid' : 'partial',
                            ]);
                        }
                    }
                }
            }

            $totalAmount = (float) $request->total_amount;

            // ✅ V2 VOUCHER INTEGRATION (Primary Logic for printing and GL)
            try {
                \Log::info('V2 Payment Integration Start. Header Account: '.$request->header_account_id);

                $balanceService = app(\App\Services\BalanceService::class);
                $vendorIds = \Illuminate\Support\Arr::wrap($request->vendor_id);
                $vendorTypes = \Illuminate\Support\Arr::wrap($request->vendor_type);
                $firstRow = null;
                if (!empty($vendorIds)) {
                    $firstRow = [
                        'type' => $vendorTypes[0] ?? null,
                        'id'   => $vendorIds[0] ?? null,
                    ];
                }

                $partyType = null;
                if ($firstRow) {
                    $fType = strtolower($firstRow['type']);
                    if ($fType == 'customer' || $fType == 'walkin') {
                        $partyType = \App\Models\Customer::class;
                    } elseif ($fType == 'vendor') {
                        $partyType = \App\Models\Vendor::class;
                    } else {
                        $partyType = \App\Models\Account::class;
                    }
                }

                $v2Lines = [];
                // 1. DEBIT SIDE (AP / AR / Accounts) - Table Destinations
                if (!empty($vendorIds) && $request->amount) {
                    foreach ($vendorIds as $idx => $partyId) {
                        $type = $vendorTypes[$idx] ?? ($vendorTypes[0] ?? null);
                        $amt = (float) ($request->amount[$idx] ?? 0);
                        if ($amt <= 0) {
                            continue;
                        }

                        $controlAccountId = null;
                        if ($type == 'vendor') {
                            $controlAccountId = $balanceService->getAccountsPayableId();
                        } elseif ($type == 'customer' || $type == 'walkin') {
                            $controlAccountId = $balanceService->getAccountsReceivableId();
                        } else {
                            $controlAccountId = $partyId;
                        }

                        if ($controlAccountId) {
                            $v2Lines[] = [
                                'account_id' => $controlAccountId,
                                'debit' => $amt,
                                'credit' => 0,
                                'narration' => $request->narration_text[$idx] ?? "Payment to " . $type,
                            ];
                        }
                    }
                }

                // 2. CREDIT SIDE (Cash/Bank) - Header Source
                if ($totalAmount > 0 && $request->header_account_id) {
                    $v2Lines[] = [
                        'account_id' => $request->header_account_id,
                        'debit' => 0,
                        'credit' => $totalAmount,
                        'narration' => $request->remarks ?: "Payment from Cash/Bank",
                    ];
                }

                if (! empty($v2Lines)) {
                    app(\App\Services\VoucherService::class)->createVoucher([
                        'voucher_type' => 'payment',
                        'date' => $request->receipt_date,
                        'status' => 'posted',
                        'party_type' => $partyType,
                        'party_id' => $firstRow ? $firstRow['id'] : null,
                        'remarks' => $request->remarks." (Ref: $pvid)",
                    ], $v2Lines, auth()->id());

                    \Log::info('V2 Payment Voucher Created Successfully.');
                }
            } catch (\Exception $e) {
                \Log::error('V2 Payment Sync Error: '.$e->getMessage());
            }

            /**
             * STEP 2: Legacy Table Destinations (Parties) - Update polymorphic ledger balances (Closing balances)
             */
            $legacyVendorIds = \Illuminate\Support\Arr::wrap($request->vendor_id);
            $legacyVendorTypes = \Illuminate\Support\Arr::wrap($request->vendor_type);
            if (!empty($legacyVendorIds) && $request->amount) {
                foreach ($legacyVendorIds as $index => $partyId) {
                    $type = $legacyVendorTypes[$index] ?? ($legacyVendorTypes[0] ?? null);
                    $rowAmount = isset($request->amount[$index]) ? (float) $request->amount[$index] : 0;

                    if ($rowAmount <= 0) {
                        continue;
                    }

                    if ($type === 'vendor') {
                        $ledger = VendorLedger::where('vendor_id', $partyId)->latest('id')->first();
                        $bal = $ledger ? (float) $ledger->closing_balance : (float) (\App\Models\Vendor::find($partyId)->opening_balance ?? 0);
                        $newBal = $bal - $rowAmount; // ✅ MINUS: payment reduces vendor balance
                        $vlData = [
                            'vendor_id'         => $partyId,
                            'admin_or_user_id'  => auth()->id() ?? 1,
                            'opening_balance'   => 0,
                            'previous_balance'  => $bal,
                            'closing_balance'   => $newBal,
                        ];
                        if (\Illuminate\Support\Facades\Schema::hasColumn('vendor_ledgers', 'description')) {
                            $vlData['description'] = 'Payment Voucher '.$pvid;
                        }
                        VendorLedger::create($vlData);

                        $vend = \App\Models\Vendor::find($partyId);
                        if ($vend && \Illuminate\Support\Facades\Schema::hasColumn('vendors', 'previous_balance')) {
                            $vend->previous_balance = $newBal;
                            $vend->save();
                        }

                    } elseif ($type === 'customer' || $type === 'walkin') {
                        $ledger = CustomerLedger::where('customer_id', $partyId)->latest('id')->first();
                        $bal = $ledger ? (float) $ledger->closing_balance : (float) (\App\Models\Customer::find($partyId)->opening_balance ?? 0);
                        $newBal = $bal + $rowAmount; // ✅ PLUS: paying customer increases customer balance
                        CustomerLedger::create([
                            'customer_id'      => $partyId,
                            'admin_or_user_id' => auth()->id() ?? 1,
                            'previous_balance' => $bal,
                            'opening_balance'  => 0,
                            'closing_balance'  => $newBal,
                            'description'      => 'Payment Voucher '.$pvid,
                        ]);

                        $cust = \App\Models\Customer::find($partyId);
                        if ($cust) {
                            $cust->previous_balance = $newBal;
                            $cust->save();
                        }
                    } elseif ($type) {
                        // Account ID in table
                        $acc = Account::find($partyId);
                        if ($acc) {
                            $acc->current_balance = $acc->current_balance + $rowAmount;
                            $acc->save();
                        }
                    }
                }
            }

            DB::commit();

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Payment Voucher saved successfully!',
                    'voucher_id' => $payment->id,
                    'print_url' => route('Paymentprint', $payment->id),
                    'all_vouchers_url' => route('all_Payment_vochers'),
                ]);
            }

            return redirect()->route('all_Payment_vochers')->with('success', 'Payment Voucher saved successfully!');
        } catch (\Exception $e) {
            DB::rollBack();

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }

            return back()->with('error', $e->getMessage());
        }
    }

    public function all_Payment_vochers()
    {
        // V2: Fetch Payment Vouchers only
        $receipts = \App\Models\VoucherMaster::where('voucher_type', \App\Models\VoucherMaster::TYPE_PAYMENT)
            ->with('party') // Eager load the polymorphic party
            ->orderBy('id', 'DESC')
            ->get();

        foreach ($receipts as $voucher) {
            $typeLabel = '-';
            $partyName = '-';

            if ($voucher->party) {
                // Determine Label from Class Name
                $class = get_class($voucher->party);
                if (str_contains($class, 'Customer')) {
                    $typeLabel = 'Customer';
                    $partyName = $voucher->party->customer_name ?? $voucher->party->name ?? '-';
                } elseif (str_contains($class, 'Vendor')) {
                    $typeLabel = 'Vendor';
                    $partyName = $voucher->party->name ?? '-';
                } elseif (str_contains($class, 'Account')) {
                    $typeLabel = 'Account';
                    $partyName = $voucher->party->title ?? '-';
                } else {
                    $typeLabel = class_basename($class);
                    $partyName = $voucher->party->name ?? '-';
                }
            }

            // Attach for View
            $voucher->type_label = $typeLabel;
            $voucher->party_name = $partyName;

            // Map fields for View compatibility
            $voucher->pvid = $voucher->voucher_no;
            $voucher->receipt_date = $voucher->date->format('Y-m-d');
            $voucher->entry_date = $voucher->created_at->format('Y-m-d');

            // Fix for view expecting 'amount' field
            if (! isset($voucher->amount)) {
                $voucher->amount = $voucher->total_amount;
            }
        }

        return view('admin_panel.vochers.payment_vochers.all_payment_vochers', compact('receipts'));
    }

    public function Paymentprint($id)
    {
        // 1. Try PaymentVoucher first (Direct ID, PVID, or resolved via VoucherMaster remarks)
        $legacyPay = \App\Models\PaymentVoucher::where('id', $id)->orWhere('pvid', $id)->first();
        if (! $legacyPay) {
            $vmCheck = \App\Models\VoucherMaster::find($id);
            if ($vmCheck && $vmCheck->remarks) {
                if (preg_match('/(?:Ref:\s*|#)(PVID-[0-9]+)/i', $vmCheck->remarks, $m)) {
                    $legacyPay = \App\Models\PaymentVoucher::where('pvid', $m[1])->first();
                }
            }
        }

        if ($legacyPay) {
            $voucher = $legacyPay;

            // Decode JSON arrays
            $narrations   = json_decode($voucher->narration_id, true) ?? [];
            $references   = json_decode($voucher->reference_no, true) ?? [];
            $accountHeads = json_decode($voucher->row_account_head, true) ?? [];
            $accounts     = json_decode($voucher->row_account_id, true) ?? [];
            $amounts      = json_decode($voucher->amount, true) ?? [];

            // 🧾 Build detailed rows
            $rows = [];
            foreach ($narrations as $index => $narrId) {
                $narration   = DB::table('narrations')->where('id', $narrId)->value('narration');
                $ref         = $references[$index] ?? null;
                $accountHead = DB::table('account_heads')->where('id', $accountHeads[$index] ?? null)->value('name');
                $account     = DB::table('accounts')->where('id', $accounts[$index] ?? null)->first();
                $amount      = (float) ($amounts[$index] ?? 0);

                $rows[] = [
                    'narration'    => $narration,
                    'reference'    => $ref,
                    'account_head' => $accountHead,
                    'account_name' => $account->title ?? null,
                    'account_code' => $account->account_code ?? null,
                    'amount'       => $amount,
                ];
            }

            // 🧩 Party setup
            $party = null;
            $previousBalance = 0.0;
            $balanceAfter = 0.0;

            if (is_numeric($voucher->type)) {
                $accountHead = DB::table('account_heads')->where('id', $voucher->type)->first();
                $account     = DB::table('accounts')->where('id', $voucher->party_id)->first();

                if ($account) {
                    $party = (object) [
                        'name'      => $account->title ?? '—',
                        'address'   => '—',
                        'phone'     => $account->account_code ?? '—',
                        'head_name' => $accountHead->name ?? '—',
                    ];
                }
                $previousBalance = (float) ($account->opening_balance ?? 0);
                $balanceAfter    = $previousBalance - (float) $voucher->total_amount;
            } elseif ($voucher->type === 'vendor') {
                $party = DB::table('vendors')->where('id', $voucher->party_id)->first();
                $cleanPvid = preg_replace('/[^0-9]/', '', (string)$voucher->pvid);
                $ledger = DB::table('vendor_ledgers')
                    ->where('vendor_id', $voucher->party_id)
                    ->where(function($q) use ($voucher, $cleanPvid) {
                        $q->where('description', 'like', "%{$voucher->pvid}%");
                        if ($cleanPvid) {
                            $q->orWhere('description', 'like', "%PVID-{$cleanPvid}%")
                              ->orWhere('description', 'like', "%PVID-0{$cleanPvid}%");
                        }
                    })
                    ->orderByDesc('id')
                    ->first();

                if ($ledger) {
                    $previousBalance = (float) $ledger->previous_balance;
                    $balanceAfter    = (float) $ledger->closing_balance;
                } else {
                    $priorLedger = DB::table('vendor_ledgers')
                        ->where('vendor_id', $voucher->party_id)
                        ->where(function($q) use ($voucher, $cleanPvid) {
                            $q->where('description', 'not like', "%{$voucher->pvid}%");
                            if ($cleanPvid) {
                                $q->where('description', 'not like', "%PVID-{$cleanPvid}%")
                                  ->where('description', 'not like', "%PVID-0{$cleanPvid}%");
                            }
                        })
                        ->where('created_at', '<=', $voucher->created_at)
                        ->orderByDesc('id')
                        ->first();
                    $previousBalance = $priorLedger ? (float) $priorLedger->closing_balance : (float) ($party->opening_balance ?? 0.0);
                    $balanceAfter    = $previousBalance - (float) $voucher->total_amount;
                }
            } elseif ($voucher->type === 'customer') {
                $party = DB::table('customers')->where('id', $voucher->party_id)->first();
                $cleanPvid = preg_replace('/[^0-9]/', '', (string)$voucher->pvid);
                $ledger = DB::table('customer_ledgers')
                    ->where('customer_id', $voucher->party_id)
                    ->where(function($q) use ($voucher, $cleanPvid) {
                        $q->where('description', 'like', "%{$voucher->pvid}%");
                        if ($cleanPvid) {
                            $q->orWhere('description', 'like', "%PVID-{$cleanPvid}%")
                              ->orWhere('description', 'like', "%PVID-0{$cleanPvid}%");
                        }
                    })
                    ->orderByDesc('id')
                    ->first();

                if ($ledger) {
                    $previousBalance = (float) $ledger->previous_balance;
                    $balanceAfter    = (float) $ledger->closing_balance;
                } else {
                    $priorLedger = DB::table('customer_ledgers')
                        ->where('customer_id', $voucher->party_id)
                        ->where(function($q) use ($voucher, $cleanPvid) {
                            $q->where('description', 'not like', "%{$voucher->pvid}%");
                            if ($cleanPvid) {
                                $q->where('description', 'not like', "%PVID-{$cleanPvid}%")
                                  ->where('description', 'not like', "%PVID-0{$cleanPvid}%");
                            }
                        })
                        ->where('created_at', '<=', $voucher->created_at)
                        ->orderByDesc('id')
                        ->first();
                    $previousBalance = $priorLedger ? (float) $priorLedger->closing_balance : (float) ($party->opening_balance ?? 0.0);
                    $balanceAfter    = $previousBalance - (float) $voucher->total_amount;
                }
            } elseif ($voucher->type === 'walkin') {
                $party = DB::table('customers')
                    ->where('id', $voucher->party_id)
                    ->where('customer_type', 'Walking Customer')
                    ->first();
                $balanceAfter = $previousBalance - (float) $voucher->total_amount;
            }

            $allocations = \App\Models\PaymentAllocation::with(['purchase'])
                ->where('voucher_type', 'payment')
                ->where(function($q) use ($voucher) {
                    $q->where('voucher_id', $voucher->id)
                      ->orWhere('voucher_no', $voucher->pvid);
                })
                ->get();

            return view('admin_panel.vochers.payment_vochers.print', compact('voucher', 'rows', 'party', 'previousBalance', 'balanceAfter', 'allocations'));
        }

        // 2. Fallback: Try V2 VoucherMaster
        $voucherV2 = \App\Models\VoucherMaster::find($id);

        if ($voucherV2) {
            $voucherV2->load(['details.account', 'party']);

            $voucher = (object) [
                'pvid'         => $voucherV2->voucher_no,
                'receipt_date' => $voucherV2->date ? $voucherV2->date->format('Y-m-d') : now()->format('Y-m-d'),
                'total_amount' => $voucherV2->amount ?: $voucherV2->total_amount,
                'remarks'      => $voucherV2->remarks,
                'type'         => 'unknown',
            ];

            $rows = [];
            foreach ($voucherV2->details as $detail) {
                if ($voucherV2->voucher_type === 'payment' && $detail->debit > 0) {
                    continue; // Skip Dr side
                }

                $headName = $detail->account->accountHead->name ?? '-';
                $accName  = $detail->account->title ?? '-';
                $accCode  = $detail->account->account_code ?? '-';

                $rows[] = [
                    'narration'    => $detail->narration,
                    'reference'    => '-',
                    'account_head' => $headName,
                    'account_name' => $accName,
                    'account_code' => $accCode,
                    'amount'       => $detail->credit > 0 ? $detail->credit : $detail->debit,
                ];
            }

            $party = $voucherV2->party;
            $previousBalance = 0.0;
            $balanceAfter = 0.0;

            if ($party) {
                if ($party instanceof \App\Models\Customer) {
                    $voucher->type = ($party->customer_type == 'Walking Customer') ? 'walkin' : 'customer';
                    $party->name = $party->customer_name;
                    $party->address = $party->address ?? '-';
                    $party->mobile = $party->mobile ?? '-';

                    $ledgerEntry = \App\Models\CustomerLedger::where('customer_id', $party->id)
                        ->where('description', 'like', "%{$voucherV2->voucher_no}%")
                        ->orderByDesc('id')
                        ->first();
                    if ($ledgerEntry) {
                        $previousBalance = (float) $ledgerEntry->previous_balance;
                        $balanceAfter = (float) $ledgerEntry->closing_balance;
                    }
                } elseif ($party instanceof \App\Models\Vendor) {
                    $voucher->type = 'vendor';
                    $party->name = $party->name;
                    $party->address = $party->address ?? '-';
                    $party->phone = $party->phone ?? '-';

                    $ledgerEntry = \App\Models\VendorLedger::where('vendor_id', $party->id)
                        ->where('description', 'like', "%{$voucherV2->voucher_no}%")
                        ->orderByDesc('id')
                        ->first();
                    if ($ledgerEntry) {
                        $previousBalance = (float) $ledgerEntry->previous_balance;
                        $balanceAfter = (float) $ledgerEntry->closing_balance;
                    }
                } elseif ($party instanceof \App\Models\Account) {
                    $voucher->type = '1';
                    $party->name = $party->title;
                    $party->phone = $party->account_code;
                    $party->head_name = $party->accountHead->name ?? 'Account';
                    $previousBalance = (float) ($party->opening_balance ?? 0);
                    $balanceAfter = $previousBalance - (float) $voucher->total_amount;
                }
            }

            $allocations = \App\Models\PaymentAllocation::where('voucher_type', 'payment')
                ->where('voucher_id', $voucherV2->id)
                ->get();

            return view('admin_panel.vochers.payment_vochers.print', compact('voucher', 'rows', 'party', 'previousBalance', 'balanceAfter', 'allocations'));
        }

        abort(404, 'Payment Voucher not found');
    }

    /**
     * Reusable live balance lookup for voucher forms.
     * type: customer | walkin | vendor | account
     * Returns net ledger balance with DR/CR label computed from the actual ledger.
     */
    public function voucherBalance($type, $id)
    {
        $type = strtolower((string) $type);
        $balanceService = app(\App\Services\BalanceService::class);
        $balance = 0.0;
        $label = 'Dr';

        if (in_array($type, ['customer', 'walkin'])) {
            $balance = $balanceService->getCustomerBalance((int) $id);
            $label = $balance >= 0 ? 'Dr' : 'Cr';
        } elseif ($type === 'vendor') {
            $balance = $balanceService->getVendorBalance((int) $id);
            $label = $balance >= 0 ? 'Cr' : 'Dr';
        } else {
            // Cash / Bank / any control account
            $balance = $balanceService->getAccountBalance((int) $id);
            $label = $balance >= 0 ? 'Dr' : 'Cr';
        }

        $zero = abs($balance) < 0.005;
        $display = $zero
            ? 'Rs. 0'
            : 'Rs. '.number_format(abs($balance), 2).' '.$label;

        return response()->json([
            'balance' => round($balance, 2),
            'label'   => $zero ? '' : $label,
            'display' => $display,
            'type'    => $type,
            'id'      => (int) $id,
        ]);
    }

    public function getPendingInvoices($type, $id)
    {
        try {
            $invoices = [];
            if ($type === 'customer' || $type === 'walkin') {
                $sales = \App\Models\Sale::where('customer_id', $id)
                    ->whereNotIn('sale_status', ['cancelled', 'returned'])
                    ->where('due_amount', '>', 0)
                    ->orderBy('created_at', 'asc')
                    ->orderBy('id', 'asc')
                    ->get();

                foreach ($sales as $s) {
                    $invoices[] = [
                        'id'           => $s->id,
                        'invoice_no'   => $s->invoice_no ?: ('INV-' . str_pad($s->id, 4, '0', STR_PAD_LEFT)),
                        'date'         => $s->created_at ? $s->created_at->format('d-m-Y') : '',
                        'total_amount' => (float) $s->total_net,
                        'paid_amount'  => (float) $s->paid_amount,
                        'due_amount'   => (float) $s->due_amount,
                    ];
                }
            } elseif ($type === 'vendor') {
                $purchases = \App\Models\Purchase::where('vendor_id', $id)
                    ->where('due_amount', '>', 0)
                    ->orderBy('purchase_date', 'asc')
                    ->orderBy('id', 'asc')
                    ->get();

                foreach ($purchases as $p) {
                    $invoices[] = [
                        'id'           => $p->id,
                        'invoice_no'   => $p->invoice_no ?: ('PUR-' . str_pad($p->id, 4, '0', STR_PAD_LEFT)),
                        'date'         => $p->purchase_date ? \Carbon\Carbon::parse($p->purchase_date)->format('d-m-Y') : ($p->created_at ? $p->created_at->format('d-m-Y') : ''),
                        'total_amount' => (float) $p->net_amount,
                        'paid_amount'  => (float) $p->paid_amount,
                        'due_amount'   => (float) $p->due_amount,
                    ];
                }
            }

            return response()->json([
                'success'  => true,
                'invoices' => $invoices,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'invoices' => []
            ], 500);
        }
    }

    public function partyList(Request $request)
    {
        $type = $request->type ?? 'customer';
        $search = $request->search ?? $request->q ?? '';
        $data = [];

        try {
            $balanceService = app(\App\Services\BalanceService::class);

            if ($type == 'vendor') {
                $query = \Illuminate\Support\Facades\DB::table('vendors')
                    ->select('id', 'name', 'phone as mobile', 'address', 'opening_balance');

                if ($search) {
                    $query->where(function($q) use ($search) {
                        $q->where('name', 'like', "%{$search}%")
                          ->orWhere('phone', 'like', "%{$search}%");
                    });
                }

                $vendors = $query->orderBy('name')->get();
                foreach ($vendors as $vendor) {
                    $vendor->closing_balance = $balanceService->getVendorBalance($vendor->id);
                    $bal = number_format(abs($vendor->closing_balance), 0);
                    $lbl = $vendor->closing_balance >= 0 ? 'Cr' : 'Dr';
                    $vendor->customer_name = $vendor->name;
                    $vendor->text = $vendor->name . " (Bal: {$bal} {$lbl})";
                    $data[] = $vendor;
                }
            } elseif ($type == 'customer' || $type == 'walkin') {
                $query = \App\Models\Customer::query();

                if ($type == 'walkin') {
                    $query->where('customer_type', 'Walking Customer');
                }

                if ($search) {
                    $query->where(function ($q) use ($search) {
                        $q->where('customer_name', 'like', "%{$search}%")
                          ->orWhere('customer_id',   'like', "%{$search}%")
                          ->orWhere('mobile',        'like', "%{$search}%");
                    });
                }

                $customers = $query->orderBy('customer_name')
                    ->get(['id', 'customer_id', 'customer_name', 'mobile', 'address', 'status', 'opening_balance']);

                foreach ($customers as $customer) {
                    $customer->closing_balance = $balanceService->getCustomerBalance($customer->id);
                    $bal = number_format(abs($customer->closing_balance), 0);
                    $lbl = $customer->closing_balance >= 0 ? 'Dr' : 'Cr';
                    
                    $customer->text = ($customer->customer_id ? $customer->customer_id . ' — ' : '') . $customer->customer_name . " (Bal: {$bal} {$lbl})";
                    $customer->name = $customer->customer_name;
                    $customer->remarks = $customer->status;
                    $data[] = $customer;
                }
            } elseif (is_numeric($type)) {
                $query = \App\Models\Account::where('head_id', $type);
                if ($search) {
                    $query->where(function($q) use ($search) {
                        $q->where('title', 'like', "%{$search}%")
                          ->orWhere('account_code', 'like', "%{$search}%");
                    });
                }
                $accounts = $query->orderBy('title')->get();
                foreach ($accounts as $acc) {
                    $acc->closing_balance = $acc->current_balance ?? 0;
                    $acc->mobile = $acc->account_code;
                    $acc->name = $acc->title;
                    $acc->customer_name = $acc->title;
                    $acc->text = $acc->title . " [{$acc->account_code}]";
                    $data[] = $acc;
                }
            }
        } catch (\Exception $e) {
            \Log::error('Party List Error: '.$e->getMessage());

            return response()->json([]);
        }

        return response()->json($data);
    }

    public function expense_vochers()
    {
        $narrations = \App\Models\Narration::where('expense_head', 'Expense voucher')
            ->pluck('narration', 'id');
        $expenseCategories = \App\Models\ExpenseCategory::orderBy('name')->get();
        $AccountHeads = AccountHead::whereIn('name', ['Cash', 'bank', 'cash', 'Bank'])->get();

        // Last RVID nikalna
        $lastVoucher = \App\Models\ExpenseVoucher::latest('id')->first();

        // Next ID generate karna
        $nextId = $lastVoucher ? $lastVoucher->id + 1 : 1;
        $nextRvid = 'EVID-'.str_pad($nextId, 3, '0', STR_PAD_LEFT);

        return view('admin_panel.vochers.expense_vochers.expense_vouchers', compact('narrations', 'expenseCategories', 'AccountHeads', 'nextRvid'));
    }

    public function store_expense_vochers(Request $request)
    {
        $normalizedEntryDate = $this->normalizeVoucherDate($request->entry_date);
        $request->merge([
            'entry_date' => $normalizedEntryDate
        ]);

        $request->validate([
            'vendor_type' => 'required',
            'vendor_id' => 'required',
            'row_account_id' => 'required|array|min:1',
            'amount' => 'required|array|min:1',
        ]);

        // Compute authoritative total from valid (account_id, amount > 0) rows
        $validRows = [];
        $computedTotal = 0.0;
        foreach ($request->input('row_account_id', []) as $idx => $accId) {
            $amt = (float) ($request->input("amount.{$idx}", 0));
            if (!empty($accId) && $amt > 0) {
                $validRows[] = [
                    'account_id' => (int) $accId,
                    'amount' => round($amt, 2),
                    'narration' => $request->input("narration_text.{$idx}") ?: 'Receipt',
                ];
                $computedTotal += round($amt, 2);
            }
        }
        $computedTotal = round($computedTotal, 2);
        if (empty($validRows) || $computedTotal <= 0) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'amount' => 'Please select a valid Deposit Account and enter an amount greater than 0.',
            ]);
        }
        $request->merge(['total_amount' => $computedTotal]);

        DB::beginTransaction();
        try {
            $evid = ExpenseVoucher::generateInvoiceNo();
            $narrationIds = [];

            if ($request->narration_id && is_array($request->narration_id)) {
                foreach ($request->narration_id as $index => $narrId) {
                    $manualText = $request->narration_text[$index] ?? null;
                    $manualType = $request->narration_type_text[$index] ?? 'Manual';

                    if (empty($narrId) && ! empty($manualText)) {
                        // Auto expense_head set based on voucher type
                        $expenseHead = 'Expense voucher';
                        if (stripos($manualType, 'Receipt') !== false || $request->voucher_type == 'receipt') {
                            $expenseHead = 'Expense voucher';
                        }

                        $new = \App\Models\Narration::create([
                            'expense_head' => $expenseHead,
                            'narration' => $manualText,
                        ]);

                        $narrationIds[] = (string) $new->id; // store as string → ["7"]
                    } else {
                        $narrationIds[] = (string) $narrId; // force string format
                    }
                }
            }
            $voucherData = [
                'evid' => $evid,
                'entry_date' => $request->entry_date,
                'type' => $request->vendor_type,
                'party_id' => $request->vendor_id,
                'tel' => $request->tel,
                'remarks' => $request->remarks,
                'reference_no' => $request->ref_no_header,
                'narration_id' => json_encode($narrationIds),
                'row_account_head' => json_encode($request->row_account_head ?? array_fill(0, count($request->row_account_id ?? []), "0")),
                'row_account_id' => json_encode($request->row_account_id),
                'amount' => json_encode($request->amount),
                'total_amount' => $request->total_amount,
            ];

            $expense = ExpenseVoucher::create($voucherData);

            $amount = (float) $request->total_amount;

            $journalService = app(\App\Services\JournalEntryService::class);
            $balanceService = app(\App\Services\BalanceService::class);

            /**
             * STEP 1: Expense Accounts (row side) → PLUS (Debit)
             */
            // Find or create "Expense" Account Head
            $expenseHead = AccountHead::firstOrCreate(
                ['name' => 'Expense'],
                ['opening_balance' => 0]
            );

            // Find or create "General Expense" Account
            $generalExpenseAccount = Account::firstOrCreate(
                ['account_code' => 'GEN-EXP'],
                [
                    'head_id' => $expenseHead->id,
                    'title' => 'General Expense',
                    'opening_balance' => 0,
                    'current_balance' => 0,
                    'type' => 'Debit',
                    'status' => 1
                ]
            );

            if ($request->row_account_id && $request->amount) {
                foreach ($request->row_account_id as $index => $accId) {
                    $rowAmount = isset($request->amount[$index]) ? (float) $request->amount[$index] : 0;

                    if ($rowAmount > 0) {
                        $categoryName = DB::table('expense_categories')->where('id', $accId)->value('name') ?? 'General Expense';
                        
                        $journalService->recordEntry(
                            $expense,
                            $generalExpenseAccount->id,
                            $rowAmount, // Debit Expense
                            0, // Credit
                            "Expense Voucher #$evid ($categoryName)",
                            $request->entry_date ?? date('Y-m-d')
                        );
                    }
                }
            }

            /**
             * STEP 2: Party side → MINUS
             */
            if ($request->vendor_type === 'vendor') {
                $ledger = VendorLedger::where('vendor_id', $request->vendor_id)->latest('id')->first();
                if ($ledger) {
                    $ledger->previous_balance = $ledger->closing_balance;
                    $ledger->closing_balance = $ledger->closing_balance - $amount; // MINUS
                    $ledger->save();
                } else {
                    VendorLedger::create([
                        'vendor_id' => $request->vendor_id,
                        'admin_or_user_id' => auth()->id() ?? 1,
                        'opening_balance' => 0,
                        'previous_balance' => 0,
                        'closing_balance' => -$amount,
                    ]);
                }

                // Credit Vendor Liability Side
                $journalService->recordEntry(
                    $expense,
                    $balanceService->getAccountsPayableId(),
                    0, // Debit
                    $amount, // Credit vendor liability
                    "Expense Voucher #$evid",
                    $request->entry_date ?? date('Y-m-d'),
                    \App\Models\Vendor::find($request->vendor_id)
                );
            } elseif ($request->vendor_type === 'customer') {
                $ledger = CustomerLedger::where('customer_id', $request->vendor_id)->latest('id')->first();
                if ($ledger) {
                    $ledger->previous_balance = $ledger->closing_balance;
                    $ledger->closing_balance = $ledger->closing_balance - $amount; // MINUS
                    $ledger->save();
                } else {
                    CustomerLedger::create([
                        'customer_id' => $request->vendor_id,
                        'admin_or_user_id' => auth()->id() ?? 1,
                        'previous_balance' => 0,
                        'opening_balance' => 0,
                        'closing_balance' => -$amount,
                    ]);
                }

                // Credit Customer Receivable Side
                $journalService->recordEntry(
                    $expense,
                    $balanceService->getAccountsReceivableId(),
                    0, // Debit
                    $amount, // Credit Accounts Receivable
                    "Expense Voucher #$evid",
                    $request->entry_date ?? date('Y-m-d'),
                    \App\Models\Customer::find($request->vendor_id)
                );
            } else {
                // yahan vendor_type numeric (1,2,3) hai → matlab Account ID
                $account = Account::find($request->vendor_id);
                if ($account) {
                    // Credit Cash/Bank Side
                    $journalService->recordEntry(
                        $expense,
                        $account->id,
                        0, // Debit
                        $amount, // Credit Cash/Bank
                        "Expense Voucher #$evid",
                        $request->entry_date ?? date('Y-m-d')
                    );
                }
            }

            DB::commit();

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Expense Voucher saved successfully!',
                    'voucher_id' => $expense->id,
                    'print_url' => route('expenseprint', $expense->id),
                    'all_vouchers_url' => route('all_expense_vochers'),
                ]);
            }

            return redirect()->route('all_expense_vochers')->with('success', 'Expense Voucher saved successfully!');
        } catch (\Exception $e) {
            DB::rollBack();

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }

            return back()->with('error', $e->getMessage());
        }
    }

    public function all_expense_vochers()
    {
        $receipts = \App\Models\ExpenseVoucher::orderBy('id', 'DESC')->get();

        foreach ($receipts as $voucher) {
            $partyName = '-';
            $typeLabel = '-';

            // 🧩 If type is numeric → Account Head / Account
            if (is_numeric($voucher->type)) {
                $accountHead = DB::table('account_heads')->where('id', $voucher->type)->first();
                $account = DB::table('accounts')->where('id', $voucher->party_id)->first();

                $typeLabel = $accountHead->name ?? 'Account';
                $partyName = $account->title ?? '-';
            } elseif ($voucher->type === 'vendor') {
                $vendor = DB::table('vendors')->where('id', $voucher->party_id)->first();
                $typeLabel = 'Vendor';
                $partyName = $vendor->name ?? '-';
            } elseif ($voucher->type === 'customer') {
                $customer = DB::table('customers')->where('id', $voucher->party_id)->first();
                $typeLabel = 'Customer';
                $partyName = $customer->customer_name ?? '-';
            } elseif ($voucher->type === 'walkin') {
                $walkin = DB::table('customers')
                    ->where('id', $voucher->party_id)
                    ->where('customer_type', 'Walking Customer')
                    ->first();
                $typeLabel = 'Walk-in';
                $partyName = $walkin->customer_name ?? '-';
            } else {
                $account = DB::table('accounts')->where('id', $voucher->party_id)->first();
                $typeLabel = 'Account';
                $partyName = $account->title ?? '-';
            }

            // 🔗 Attach extra fields for Blade
            $voucher->type_label = $typeLabel;
            $voucher->party_name = $partyName;
        }

        return view('admin_panel.vochers.expense_vochers.all_expense_vochers', compact('receipts'));
    }

    public function expenseprint($id)
    {
        $voucher = \App\Models\ExpenseVoucher::findOrFail($id);

        // Decode JSON arrays safely
        $narrations = json_decode($voucher->narration_id, true) ?? [];
        $references = json_decode($voucher->reference_no, true) ?? [];
        $accountHeads = json_decode($voucher->row_account_head, true) ?? [];
        $accounts = json_decode($voucher->row_account_id, true) ?? [];
        $amounts = json_decode($voucher->amount, true) ?? [];

        // 🧾 Prepare detailed rows
        $rows = [];
        foreach ($narrations as $index => $narrId) {
            $narration = DB::table('narrations')->where('id', $narrId)->value('narration');
            $ref = $references[$index] ?? null;

            // Check if it is a new custom category or a legacy account
            $accId = $accounts[$index] ?? null;
            $expenseCategory = DB::table('expense_categories')->where('id', $accId)->first();
            if ($expenseCategory) {
                $accountHead = 'Expense Category';
                $accountName = $expenseCategory->name;
                $accountCode = $expenseCategory->code;
            } else {
                $accountHead = DB::table('account_heads')->where('id', $accountHeads[$index] ?? null)->value('name');
                $account = DB::table('accounts')->where('id', $accId)->first();
                $accountName = $account->title ?? null;
                $accountCode = $account->account_code ?? null;
            }

            $amount = (float) ($amounts[$index] ?? 0);

            $rows[] = [
                'narration' => $narration,
                'reference' => $ref,
                'account_head' => $accountHead,
                'account_name' => $accountName,
                'account_code' => $accountCode,
                'amount' => $amount,
            ];
        }

        // 🧩 Party Setup Based on Type
        $party = null;
        $previousBalance = 0;

        if (is_numeric($voucher->type)) {
            // ✅ Account Head type (numeric)
            $accountHead = DB::table('account_heads')->where('id', $voucher->type)->first();
            $account = DB::table('accounts')->where('id', $voucher->party_id)->first();

            if ($account) {
                $party = (object) [
                    'name' => $account->title ?? '—',
                    'address' => '—',
                    'phone' => $account->account_code ?? '—',
                    'head_name' => $accountHead->name ?? '—',
                ];
            }

            $previousBalance = $account->opening_balance ?? 0;
        } elseif ($voucher->type === 'vendor') {
            // ✅ Vendor Type
            $party = DB::table('vendors')->where('id', $voucher->party_id)->first();
            $previousBalance = DB::table('vendor_ledgers')
                ->where('vendor_id', $voucher->party_id)
                ->orderByDesc('id')
                ->value('closing_balance') ?? 0;
        } elseif ($voucher->type === 'customer') {
            // ✅ Customer Type
            $party = DB::table('customers')->where('id', $voucher->party_id)->first();
            $previousBalance = DB::table('customer_ledgers')
                ->where('customer_id', $voucher->party_id)
                ->orderByDesc('id')
                ->value('closing_balance') ?? 0;
        } elseif ($voucher->type === 'walkin') {
            // ✅ Walking Customer
            $party = DB::table('customers')
                ->where('id', $voucher->party_id)
                ->where('customer_type', 'Walking Customer')
                ->first();
        }

        return view('admin_panel.vochers.expense_vochers.print', compact('voucher', 'rows', 'party', 'previousBalance'));
    }

    public function fetchReceiptVouchers(Request $request)
    {

        // Fetch all accounts for the dropdown
        $accounts = \Illuminate\Support\Facades\DB::table('accounts')
            ->select('id', 'title', 'head_id')
            ->orderBy('title')
            ->get()
            ->map(function ($account) {
                // Get account head name
                $headName = \Illuminate\Support\Facades\DB::table('account_heads')
                    ->where('id', $account->head_id)
                    ->value('name');

                return [
                    'id' => $account->id,
                    'title' => $account->title,
                    'head_name' => $headName,
                    'display_name' => ($headName ? $headName.' - ' : '').$account->title,
                ];
            });

        return response()->json([
            'accounts' => $accounts,
        ]);
    }

    public function destroyReceiptVoucher($id)
    {
        $request->validate([
            'vendor_type' => 'required',
            'vendor_id' => 'required',
            'row_account_id' => 'required|array|min:1',
            'amount' => 'required|array|min:1',
        ]);

        // Compute authoritative total from valid (account_id, amount > 0) rows
        $validRows = [];
        $computedTotal = 0.0;
        foreach ($request->input('row_account_id', []) as $idx => $accId) {
            $amt = (float) ($request->input("amount.{$idx}", 0));
            if (!empty($accId) && $amt > 0) {
                $validRows[] = [
                    'account_id' => (int) $accId,
                    'amount' => round($amt, 2),
                    'narration' => $request->input("narration_text.{$idx}") ?: 'Receipt',
                ];
                $computedTotal += round($amt, 2);
            }
        }
        $computedTotal = round($computedTotal, 2);
        if (empty($validRows) || $computedTotal <= 0) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'amount' => 'Please select a valid Deposit Account and enter an amount greater than 0.',
            ]);
        }
        $request->merge(['total_amount' => $computedTotal]);

        DB::beginTransaction();
        try {
            // 1. Try finding V2 VoucherMaster
            $voucherMaster = \App\Models\VoucherMaster::where('id', $id)
                ->where('voucher_type', \App\Models\VoucherMaster::TYPE_RECEIPT)
                ->first();

            $legacyRec = null;
            if ($voucherMaster) {
                // Find matching legacy ReceiptsVoucher if exists
                $legacyRec = ReceiptsVoucher::where('rvid', $voucherMaster->voucher_no)
                    ->orWhere('remarks', 'like', "%{$voucherMaster->voucher_no}%")
                    ->first();
                if (!$legacyRec && preg_match('/Ref:\s*([^)]+)/', $voucherMaster->remarks ?? '', $m)) {
                    $legacyRec = ReceiptsVoucher::where('rvid', trim($m[1]))->first();
                }
            } else {
                // Check if $id is from legacy ReceiptsVoucher
                $legacyRec = ReceiptsVoucher::find($id);
                if ($legacyRec) {
                    $voucherMaster = \App\Models\VoucherMaster::where('voucher_type', \App\Models\VoucherMaster::TYPE_RECEIPT)
                        ->where(function($q) use ($legacyRec) {
                            $q->where('voucher_no', $legacyRec->rvid)
                              ->orWhere('remarks', 'like', "%{$legacyRec->rvid}%");
                        })
                        ->first();
                }
            }

            if (!$voucherMaster && !$legacyRec) {
                return back()->with('error', 'Receipt Voucher not found.');
            }

            $journalService = app(\App\Services\JournalEntryService::class);

            if ($voucherMaster) {
                // Reverse Journal Entries and update Account Balances
                $journalService->reverseEntriesForSource($voucherMaster);

                // Delete Details
                $voucherMaster->details()->delete();

                // Delete linked customer ledger entry if any
                $partyId = $voucherMaster->party_id;
                $vNo = $voucherMaster->voucher_no;
                if ($partyId && \Illuminate\Support\Facades\Schema::hasColumn('customer_ledgers', 'description')) {
                    CustomerLedger::where('customer_id', $partyId)
                        ->where(function($q) use ($vNo, $legacyRec) {
                            $q->where('description', 'like', "%{$vNo}%");
                            if ($legacyRec && $legacyRec->rvid) {
                                $q->orWhere('description', 'like', "%{$legacyRec->rvid}%");
                            }
                        })->delete();
                }

                $voucherMaster->delete();

                if ($partyId && $voucherMaster->party_type === \App\Models\Customer::class) {
                    $cust = \App\Models\Customer::find($partyId);
                    if ($cust) {
                        $cust->previous_balance = app(\App\Services\BalanceService::class)->getCustomerBalance((int) $partyId);
                        $cust->save();
                    }
                }
            }

            if ($legacyRec) {
                $journalService->reverseEntriesForSource($legacyRec);
                $legacyRec->delete();
            }

            // Revert Payment Allocations
            $allocQuery = \App\Models\PaymentAllocation::where('voucher_type', 'receipt');
            $vNoList = [];
            $vIdList = [];
            if ($legacyRec) {
                $vIdList[] = $legacyRec->id;
                if ($legacyRec->rvid) $vNoList[] = $legacyRec->rvid;
            }
            if ($voucherMaster) {
                $vIdList[] = $voucherMaster->id;
                if ($voucherMaster->voucher_no) $vNoList[] = $voucherMaster->voucher_no;
            }
            $allocations = $allocQuery->where(function($q) use ($vIdList, $vNoList) {
                if (!empty($vIdList)) $q->whereIn('voucher_id', $vIdList);
                if (!empty($vNoList)) $q->orWhereIn('voucher_no', $vNoList);
            })->get();

            foreach ($allocations as $alloc) {
                if ($alloc->invoice_type === 'sale') {
                    $sale = \App\Models\Sale::lockForUpdate()->find($alloc->invoice_id);
                    if ($sale) {
                        $newPaid = max(0, (float) $sale->paid_amount - (float) $alloc->amount);
                        $newDue = max(0, (float) $sale->total_net - $newPaid);
                        $sale->update([
                            'paid_amount'    => $newPaid,
                            'due_amount'     => $newDue,
                            'payment_status' => $newDue <= 0 ? 'paid' : ($newPaid > 0 ? 'partial' : 'unpaid'),
                        ]);
                    }
                }
                $alloc->delete();
            }

            DB::commit();

            return back()->with('success', 'Receipt Voucher deleted successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Receipt Voucher Delete Error: ' . $e->getMessage());
            return back()->with('error', 'Failed to delete Receipt Voucher: ' . $e->getMessage());
        }
    }

    public function destroyPaymentVoucher($id)
    {
        $request->validate([
            'vendor_type' => 'required',
            'vendor_id' => 'required',
            'row_account_id' => 'required|array|min:1',
            'amount' => 'required|array|min:1',
        ]);

        // Compute authoritative total from valid (account_id, amount > 0) rows
        $validRows = [];
        $computedTotal = 0.0;
        foreach ($request->input('row_account_id', []) as $idx => $accId) {
            $amt = (float) ($request->input("amount.{$idx}", 0));
            if (!empty($accId) && $amt > 0) {
                $validRows[] = [
                    'account_id' => (int) $accId,
                    'amount' => round($amt, 2),
                    'narration' => $request->input("narration_text.{$idx}") ?: 'Receipt',
                ];
                $computedTotal += round($amt, 2);
            }
        }
        $computedTotal = round($computedTotal, 2);
        if (empty($validRows) || $computedTotal <= 0) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'amount' => 'Please select a valid Deposit Account and enter an amount greater than 0.',
            ]);
        }
        $request->merge(['total_amount' => $computedTotal]);

        DB::beginTransaction();
        try {
            // 1. Try finding V2 VoucherMaster
            $voucherMaster = \App\Models\VoucherMaster::where('id', $id)
                ->where('voucher_type', \App\Models\VoucherMaster::TYPE_PAYMENT)
                ->first();

            $legacyPayment = null;
            if ($voucherMaster) {
                $legacyPayment = PaymentVoucher::where('pvid', $voucherMaster->voucher_no)
                    ->orWhere('remarks', 'like', "%{$voucherMaster->voucher_no}%")
                    ->first();
                if (!$legacyPayment && preg_match('/Ref:\s*([^)]+)/', $voucherMaster->remarks ?? '', $m)) {
                    $legacyPayment = PaymentVoucher::where('pvid', trim($m[1]))->first();
                }
            } else {
                $legacyPayment = PaymentVoucher::find($id);
                if ($legacyPayment) {
                    $voucherMaster = \App\Models\VoucherMaster::where('voucher_type', \App\Models\VoucherMaster::TYPE_PAYMENT)
                        ->where(function($q) use ($legacyPayment) {
                            $q->where('voucher_no', $legacyPayment->pvid)
                              ->orWhere('remarks', 'like', "%{$legacyPayment->pvid}%");
                        })
                        ->first();
                }
            }

            if (!$voucherMaster && !$legacyPayment) {
                return back()->with('error', 'Payment Voucher not found.');
            }

            $journalService = app(\App\Services\JournalEntryService::class);

            if ($voucherMaster) {
                // Reverse Journal Entries and update Account Balances
                $journalService->reverseEntriesForSource($voucherMaster);

                // Delete Details
                $voucherMaster->details()->delete();

                // Clean up customer ledger entries if applicable
                $partyId = $voucherMaster->party_id;
                $vNo = $voucherMaster->voucher_no;
                if ($partyId && \Illuminate\Support\Facades\Schema::hasColumn('customer_ledgers', 'description')) {
                    CustomerLedger::where('customer_id', $partyId)
                        ->where(function($q) use ($vNo, $legacyPayment) {
                            $q->where('description', 'like', "%{$vNo}%");
                            if ($legacyPayment && $legacyPayment->pvid) {
                                $q->orWhere('description', 'like', "%{$legacyPayment->pvid}%");
                            }
                        })->delete();
                }

                $voucherMaster->delete();

                if ($partyId && $voucherMaster->party_type === \App\Models\Customer::class) {
                    $cust = \App\Models\Customer::find($partyId);
                    if ($cust) {
                        $cust->previous_balance = app(\App\Services\BalanceService::class)->getCustomerBalance((int) $partyId);
                        $cust->save();
                    }
                }
            }

            if ($legacyPayment) {
                $journalService->reverseEntriesForSource($legacyPayment);
                $legacyPayment->delete();
            }

            // Revert Payment Allocations
            $allocQuery = \App\Models\PaymentAllocation::where('voucher_type', 'payment');
            $vNoList = [];
            $vIdList = [];
            if ($legacyPayment) {
                $vIdList[] = $legacyPayment->id;
                if ($legacyPayment->pvid) $vNoList[] = $legacyPayment->pvid;
            }
            if ($voucherMaster) {
                $vIdList[] = $voucherMaster->id;
                if ($voucherMaster->voucher_no) $vNoList[] = $voucherMaster->voucher_no;
            }
            $allocations = $allocQuery->where(function($q) use ($vIdList, $vNoList) {
                if (!empty($vIdList)) $q->whereIn('voucher_id', $vIdList);
                if (!empty($vNoList)) $q->orWhereIn('voucher_no', $vNoList);
            })->get();

            foreach ($allocations as $alloc) {
                if ($alloc->invoice_type === 'purchase') {
                    $purchase = \App\Models\Purchase::lockForUpdate()->find($alloc->invoice_id);
                    if ($purchase) {
                        $newPaid = max(0, (float) $purchase->paid_amount - (float) $alloc->amount);
                        $newDue = max(0, (float) $purchase->net_amount - $newPaid);
                        $purchase->update([
                            'paid_amount'    => $newPaid,
                            'due_amount'     => $newDue,
                            'payment_status' => $newDue <= 0 ? 'paid' : ($newPaid > 0 ? 'partial' : 'unpaid'),
                        ]);
                    }
                }
                $alloc->delete();
            }

            DB::commit();

            return back()->with('success', 'Payment Voucher deleted successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Payment Voucher Delete Error: ' . $e->getMessage());
            return back()->with('error', 'Failed to delete Payment Voucher: ' . $e->getMessage());
        }
    }

    public function destroyExpenseVoucher($id)
    {
        $request->validate([
            'vendor_type' => 'required',
            'vendor_id' => 'required',
            'row_account_id' => 'required|array|min:1',
            'amount' => 'required|array|min:1',
        ]);

        // Compute authoritative total from valid (account_id, amount > 0) rows
        $validRows = [];
        $computedTotal = 0.0;
        foreach ($request->input('row_account_id', []) as $idx => $accId) {
            $amt = (float) ($request->input("amount.{$idx}", 0));
            if (!empty($accId) && $amt > 0) {
                $validRows[] = [
                    'account_id' => (int) $accId,
                    'amount' => round($amt, 2),
                    'narration' => $request->input("narration_text.{$idx}") ?: 'Receipt',
                ];
                $computedTotal += round($amt, 2);
            }
        }
        $computedTotal = round($computedTotal, 2);
        if (empty($validRows) || $computedTotal <= 0) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'amount' => 'Please select a valid Deposit Account and enter an amount greater than 0.',
            ]);
        }
        $request->merge(['total_amount' => $computedTotal]);

        DB::beginTransaction();
        try {
            $expense = ExpenseVoucher::find($id);

            if (!$expense) {
                return back()->with('error', 'Expense Voucher not found.');
            }

            $journalService = app(\App\Services\JournalEntryService::class);

            // 1. Reverse all journal entries (this restores cash/bank/general expense account balances)
            $journalService->reverseEntriesForSource($expense);

            // 2. Revert customer ledger if affected
            $evid = $expense->evid;
            if ($expense->type === 'customer' && $expense->party_id) {
                if (\Illuminate\Support\Facades\Schema::hasColumn('customer_ledgers', 'description')) {
                    CustomerLedger::where('customer_id', $expense->party_id)
                        ->where('description', 'like', "%{$evid}%")
                        ->delete();
                }
            }

            // 3. Delete expense voucher
            $expense->delete();

            DB::commit();

            if (request()->ajax() || request()->wantsJson()) {
                return response()->json(['success' => true, 'message' => 'Expense Voucher deleted successfully.']);
            }
            return back()->with('success', 'Expense Voucher deleted successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Expense Voucher Delete Error: ' . $e->getMessage());
            if (request()->ajax() || request()->wantsJson()) {
                return response()->json(['message' => 'Failed to delete Expense Voucher: ' . $e->getMessage()], 500);
            }
            return back()->with('error', 'Failed to delete Expense Voucher: ' . $e->getMessage());
        }
    }

    /**
     * Store Party-to-Party Transfer Voucher
     */
    public function store_party_transfer(Request $request)
    {
        if ($request->has('transfer_date')) {
            $request->merge(['transfer_date' => $this->normalizeVoucherDate($request->transfer_date)]);
        }

        $request->validate([
            'transfer_date' => 'required|date',
            'source_party_type' => 'required|in:customer,vendor',
            'source_party_id' => 'required',
            'destination_party_type' => 'required|in:customer,vendor',
            'destination_party_id' => 'required',
            'amount' => 'required|numeric|min:0.01',
            'remarks' => 'nullable|string',
        ]);

        if ($request->source_party_type === $request->destination_party_type && $request->source_party_id == $request->destination_party_id) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Source party and Destination party cannot be the same.',
                ], 422);
            }
            return back()->with('error', 'Source party and Destination party cannot be the same.');
        }

        $request->validate([
            'vendor_type' => 'required',
            'vendor_id' => 'required',
            'row_account_id' => 'required|array|min:1',
            'amount' => 'required|array|min:1',
        ]);

        // Compute authoritative total from valid (account_id, amount > 0) rows
        $validRows = [];
        $computedTotal = 0.0;
        foreach ($request->input('row_account_id', []) as $idx => $accId) {
            $amt = (float) ($request->input("amount.{$idx}", 0));
            if (!empty($accId) && $amt > 0) {
                $validRows[] = [
                    'account_id' => (int) $accId,
                    'amount' => round($amt, 2),
                    'narration' => $request->input("narration_text.{$idx}") ?: 'Receipt',
                ];
                $computedTotal += round($amt, 2);
            }
        }
        $computedTotal = round($computedTotal, 2);
        if (empty($validRows) || $computedTotal <= 0) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'amount' => 'Please select a valid Deposit Account and enter an amount greater than 0.',
            ]);
        }
        $request->merge(['total_amount' => $computedTotal]);

        DB::beginTransaction();
        try {
            $amount = (float) $request->amount;
            $date = $request->transfer_date;
            $remarks = $request->remarks;

            // Generate TVID
            $lastTv = \App\Models\VoucherMaster::where('voucher_no', 'like', 'TVID-%')
                ->orWhere('voucher_type', 'journal')
                ->latest('id')
                ->first();
            $nextNum = $lastTv ? ($lastTv->id + 1) : 1;
            $tvid = 'TVID-' . str_pad($nextNum, 3, '0', STR_PAD_LEFT);

            // Fetch Party Models & Names
            $srcPartyModel = null;
            $sourceName = '';
            if ($request->source_party_type === 'customer') {
                $srcPartyModel = Customer::find($request->source_party_id);
                $sourceName = $srcPartyModel ? $srcPartyModel->customer_name : 'Customer #' . $request->source_party_id;
            } else {
                $srcPartyModel = \App\Models\Vendor::find($request->source_party_id);
                $sourceName = $srcPartyModel ? $srcPartyModel->name : 'Vendor #' . $request->source_party_id;
            }

            $dstPartyModel = null;
            $destName = '';
            if ($request->destination_party_type === 'customer') {
                $dstPartyModel = Customer::find($request->destination_party_id);
                $destName = $dstPartyModel ? $dstPartyModel->customer_name : 'Customer #' . $request->destination_party_id;
            } else {
                $dstPartyModel = \App\Models\Vendor::find($request->destination_party_id);
                $destName = $dstPartyModel ? $dstPartyModel->name : 'Vendor #' . $request->destination_party_id;
            }

            $balanceService = app(\App\Services\BalanceService::class);
            $journalService = app(\App\Services\JournalEntryService::class);
            $arId = $balanceService->getAccountsReceivableId();
            $apId = $balanceService->getAccountsPayableId();

            // 1. Source Party Ledger (Deduct)
            if ($request->source_party_type === 'customer') {
                $latestLedger = CustomerLedger::where('customer_id', $request->source_party_id)->latest('id')->first();
                $prevBal = $latestLedger ? $latestLedger->closing_balance : (Customer::find($request->source_party_id)->opening_balance ?? 0);
                CustomerLedger::create([
                    'customer_id'      => $request->source_party_id,
                    'admin_or_user_id' => auth()->id() ?? 1,
                    'previous_balance' => $prevBal,
                    'opening_balance'  => 0,
                    'closing_balance'  => $prevBal - $amount,
                    'description'      => "Party Transfer to {$destName} (Ref: {$tvid})" . ($remarks ? " - {$remarks}" : ""),
                ]);
            } else {
                $latestLedger = VendorLedger::where('vendor_id', $request->source_party_id)->latest('id')->first();
                $prevBal = $latestLedger ? $latestLedger->closing_balance : (\App\Models\Vendor::find($request->source_party_id)->opening_balance ?? 0);
                VendorLedger::create([
                    'vendor_id'        => $request->source_party_id,
                    'admin_or_user_id' => auth()->id() ?? 1,
                    'previous_balance' => $prevBal,
                    'opening_balance'  => 0,
                    'closing_balance'  => $prevBal - $amount,
                ]);
            }

            // 2. Destination Party Ledger (Transfer To / Credit)
            if ($request->destination_party_type === 'customer') {
                $latestLedger = CustomerLedger::where('customer_id', $request->destination_party_id)->latest('id')->first();
                $prevBal = $latestLedger ? $latestLedger->closing_balance : (Customer::find($request->destination_party_id)->opening_balance ?? 0);
                CustomerLedger::create([
                    'customer_id'      => $request->destination_party_id,
                    'admin_or_user_id' => auth()->id() ?? 1,
                    'previous_balance' => $prevBal,
                    'opening_balance'  => 0,
                    'closing_balance'  => $prevBal + $amount,
                    'description'      => "Party Transfer from {$sourceName} (Ref: {$tvid})" . ($remarks ? " - {$remarks}" : ""),
                ]);
            } else {
                $latestLedger = VendorLedger::where('vendor_id', $request->destination_party_id)->latest('id')->first();
                $prevBal = $latestLedger ? $latestLedger->closing_balance : (\App\Models\Vendor::find($request->destination_party_id)->opening_balance ?? 0);
                VendorLedger::create([
                    'vendor_id'        => $request->destination_party_id,
                    'admin_or_user_id' => auth()->id() ?? 1,
                    'previous_balance' => $prevBal,
                    'opening_balance'  => 0,
                    'closing_balance'  => $prevBal + $amount,
                ]);
            }

            // 3. Control Accounts & VoucherMaster
            $srcAccountId = ($request->source_party_type === 'customer') ? $arId : $apId;
            $dstAccountId = ($request->destination_party_type === 'customer') ? $arId : $apId;

            $voucher = \App\Models\VoucherMaster::create([
                'voucher_type' => 'journal',
                'voucher_no'   => $tvid,
                'date'         => $date,
                'status'       => 'posted',
                'party_type'   => ($request->source_party_type === 'customer') ? Customer::class : \App\Models\Vendor::class,
                'party_id'     => $request->source_party_id,
                'remarks'      => "Party Transfer: {$sourceName} -> {$destName}" . ($remarks ? " | {$remarks}" : ""),
                'total_amount' => $amount,
                'created_by'   => auth()->id(),
            ]);

            if ($srcAccountId && $dstAccountId) {
                \App\Models\VoucherDetail::create([
                    'voucher_master_id' => $voucher->id,
                    'account_id'        => $dstAccountId,
                    'debit'             => $amount,
                    'credit'            => 0,
                    'narration'         => "Transfer to {$destName} from {$sourceName}",
                ]);
                \App\Models\VoucherDetail::create([
                    'voucher_master_id' => $voucher->id,
                    'account_id'        => $srcAccountId,
                    'debit'             => 0,
                    'credit'            => $amount,
                    'narration'         => "Transfer from {$sourceName} to {$destName}",
                ]);
            }

            // 4. Record Journal Entries for Ledgers & Real-time Balances
            // Source Party Journal Entry:
            if ($request->source_party_type === 'customer') {
                if ($arId && $srcPartyModel) {
                    $journalService->recordEntry(
                        $voucher,
                        $arId,
                        0,
                        $amount,
                        "Party Transfer to {$destName} (Ref: {$tvid})" . ($remarks ? " - {$remarks}" : ""),
                        $date,
                        $srcPartyModel
                    );
                }
            } else {
                if ($apId && $srcPartyModel) {
                    $journalService->recordEntry(
                        $voucher,
                        $apId,
                        $amount,
                        0,
                        "Party Transfer to {$destName} (Ref: {$tvid})" . ($remarks ? " - {$remarks}" : ""),
                        $date,
                        $srcPartyModel
                    );
                }
            }

            // Destination Party Journal Entry:
            if ($request->destination_party_type === 'customer') {
                if ($arId && $dstPartyModel) {
                    $journalService->recordEntry(
                        $voucher,
                        $arId,
                        $amount,
                        0,
                        "Party Transfer from {$sourceName} (Ref: {$tvid})" . ($remarks ? " - {$remarks}" : ""),
                        $date,
                        $dstPartyModel
                    );
                }
            } else {
                if ($apId && $dstPartyModel) {
                    // Increasing vendor payable in both VendorLedger (+amount) and JournalEntry (Credit AP)
                    $journalService->recordEntry(
                        $voucher,
                        $apId,
                        0,
                        $amount,
                        "Party Transfer from {$sourceName} (Ref: {$tvid})" . ($remarks ? " - {$remarks}" : ""),
                        $date,
                        $dstPartyModel
                    );
                }
            }

            DB::commit();

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => "Party Transfer of Rs. " . number_format($amount, 2) . " processed successfully!",
                    'voucher_id' => $voucher->id,
                    'print_url' => route('print', $voucher->id),
                    'all_vouchers_url' => route('voucher.history'),
                ]);
            }

            return redirect()->route('voucher.history')->with('success', 'Party Transfer processed successfully!');
        } catch (\Exception $e) {
            DB::rollBack();
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Delete Party-to-Party Transfer Voucher
     */
    public function destroyPartyTransferVoucher($id)
    {
        $request->validate([
            'vendor_type' => 'required',
            'vendor_id' => 'required',
            'row_account_id' => 'required|array|min:1',
            'amount' => 'required|array|min:1',
        ]);

        // Compute authoritative total from valid (account_id, amount > 0) rows
        $validRows = [];
        $computedTotal = 0.0;
        foreach ($request->input('row_account_id', []) as $idx => $accId) {
            $amt = (float) ($request->input("amount.{$idx}", 0));
            if (!empty($accId) && $amt > 0) {
                $validRows[] = [
                    'account_id' => (int) $accId,
                    'amount' => round($amt, 2),
                    'narration' => $request->input("narration_text.{$idx}") ?: 'Receipt',
                ];
                $computedTotal += round($amt, 2);
            }
        }
        $computedTotal = round($computedTotal, 2);
        if (empty($validRows) || $computedTotal <= 0) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'amount' => 'Please select a valid Deposit Account and enter an amount greater than 0.',
            ]);
        }
        $request->merge(['total_amount' => $computedTotal]);

        DB::beginTransaction();
        try {
            $voucherMaster = \App\Models\VoucherMaster::where('id', $id)
                ->where('voucher_type', 'journal')
                ->first();

            if (!$voucherMaster) {
                return back()->with('error', 'Party Transfer Voucher not found.');
            }

            $vNo = $voucherMaster->voucher_no;

            // Reverse Journal Entries and update Account Balances
            $journalService = app(\App\Services\JournalEntryService::class);
            $journalService->reverseEntriesForSource($voucherMaster);

            // Clean up customer ledger entries linked to this voucher
            CustomerLedger::where('description', 'like', "%{$vNo}%")->delete();

            $voucherMaster->details()->delete();
            $voucherMaster->delete();

            DB::commit();

            if (request()->ajax() || request()->wantsJson()) {
                return response()->json(['success' => true, 'message' => 'Party Transfer Voucher deleted successfully.']);
            }
            return back()->with('success', 'Party Transfer Voucher deleted successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Party Transfer Delete Error: ' . $e->getMessage());
            if (request()->ajax() || request()->wantsJson()) {
                return response()->json(['message' => 'Failed to delete Party Transfer Voucher: ' . $e->getMessage()], 500);
            }
            return back()->with('error', 'Failed to delete Party Transfer Voucher: ' . $e->getMessage());
        }
    }

    /**
     * Store Internal Transfer Voucher (Cash/Bank to Cash/Bank / Contra)
     */
    public function storeInternalTransfer(Request $request)
    {
        if ($request->has('transfer_date')) {
            $request->merge(['transfer_date' => $this->normalizeVoucherDate($request->transfer_date)]);
        }

        $request->validate([
            'transfer_date'   => 'required|date',
            'from_account_id' => 'required|exists:accounts,id',
            'to_account_id'   => 'required|exists:accounts,id',
            'amount'          => 'required|numeric|min:0.01',
            'remarks'         => 'nullable|string',
        ]);

        if ($request->from_account_id == $request->to_account_id) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Source Account and Destination Account cannot be the same.',
                ], 422);
            }
            return back()->with('error', 'Source Account and Destination Account cannot be the same.');
        }

        $request->validate([
            'vendor_type' => 'required',
            'vendor_id' => 'required',
            'row_account_id' => 'required|array|min:1',
            'amount' => 'required|array|min:1',
        ]);

        // Compute authoritative total from valid (account_id, amount > 0) rows
        $validRows = [];
        $computedTotal = 0.0;
        foreach ($request->input('row_account_id', []) as $idx => $accId) {
            $amt = (float) ($request->input("amount.{$idx}", 0));
            if (!empty($accId) && $amt > 0) {
                $validRows[] = [
                    'account_id' => (int) $accId,
                    'amount' => round($amt, 2),
                    'narration' => $request->input("narration_text.{$idx}") ?: 'Receipt',
                ];
                $computedTotal += round($amt, 2);
            }
        }
        $computedTotal = round($computedTotal, 2);
        if (empty($validRows) || $computedTotal <= 0) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'amount' => 'Please select a valid Deposit Account and enter an amount greater than 0.',
            ]);
        }
        $request->merge(['total_amount' => $computedTotal]);

        DB::beginTransaction();
        try {
            $amount = (float) $request->amount;
            $date = $request->transfer_date;
            $remarks = $request->remarks;

            $fromAccount = Account::find($request->from_account_id);
            $toAccount   = Account::find($request->to_account_id);

            $fromName = $fromAccount ? $fromAccount->title : 'Account #' . $request->from_account_id;
            $toName   = $toAccount ? $toAccount->title : 'Account #' . $request->to_account_id;

            // Generate ITV Voucher Number
            $lastItv = \App\Models\VoucherMaster::where('voucher_no', 'like', 'ITV-%')
                ->orWhere('voucher_type', \App\Models\VoucherMaster::TYPE_CONTRA)
                ->latest('id')
                ->first();
            $nextNum = $lastItv ? ($lastItv->id + 1) : 1;
            $itvid = 'ITV-' . str_pad($nextNum, 3, '0', STR_PAD_LEFT);

            // Create VoucherMaster of type 'contra'
            $voucher = \App\Models\VoucherMaster::create([
                'voucher_type' => \App\Models\VoucherMaster::TYPE_CONTRA,
                'voucher_no'   => $itvid,
                'date'         => $date,
                'status'       => \App\Models\VoucherMaster::STATUS_POSTED,
                'party_type'   => Account::class,
                'party_id'     => $request->from_account_id,
                'remarks'      => "Internal Transfer: {$fromName} -> {$toName}" . ($remarks ? " | {$remarks}" : ""),
                'total_amount' => $amount,
                'created_by'   => auth()->id(),
            ]);

            // Voucher Details:
            // Debit Destination Account (Money enters)
            \App\Models\VoucherDetail::create([
                'voucher_master_id' => $voucher->id,
                'account_id'        => $request->to_account_id,
                'debit'             => $amount,
                'credit'            => 0,
                'narration'         => "Transfer from {$fromName}" . ($remarks ? " - {$remarks}" : ""),
            ]);

            // Credit Source Account (Money leaves)
            \App\Models\VoucherDetail::create([
                'voucher_master_id' => $voucher->id,
                'account_id'        => $request->from_account_id,
                'debit'             => 0,
                'credit'            => $amount,
                'narration'         => "Transfer to {$toName}" . ($remarks ? " - {$remarks}" : ""),
            ]);

            // General Ledger / Journal Entries:
            $journalService = app(\App\Services\JournalEntryService::class);

            // Destination Journal Entry (Debit)
            $journalService->recordEntry(
                $voucher,
                $request->to_account_id,
                $amount,
                0,
                "Internal Transfer from {$fromName} (Ref: {$itvid})" . ($remarks ? " - {$remarks}" : ""),
                $date,
                $fromAccount
            );

            // Source Journal Entry (Credit)
            $journalService->recordEntry(
                $voucher,
                $request->from_account_id,
                0,
                $amount,
                "Internal Transfer to {$toName} (Ref: {$itvid})" . ($remarks ? " - {$remarks}" : ""),
                $date,
                $toAccount
            );

            DB::commit();

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => "Internal Transfer of Rs. " . number_format($amount, 2) . " processed successfully!",
                    'voucher_id' => $voucher->id,
                    'print_url' => route('print', $voucher->id),
                    'all_vouchers_url' => route('voucher.history'),
                ]);
            }

            return redirect()->route('voucher.history')->with('success', 'Internal Transfer processed successfully!');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Internal Transfer Error: ' . $e->getMessage());
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Delete Internal Transfer Voucher
     */
    public function destroyInternalTransferVoucher($id)
    {
        $request->validate([
            'vendor_type' => 'required',
            'vendor_id' => 'required',
            'row_account_id' => 'required|array|min:1',
            'amount' => 'required|array|min:1',
        ]);

        // Compute authoritative total from valid (account_id, amount > 0) rows
        $validRows = [];
        $computedTotal = 0.0;
        foreach ($request->input('row_account_id', []) as $idx => $accId) {
            $amt = (float) ($request->input("amount.{$idx}", 0));
            if (!empty($accId) && $amt > 0) {
                $validRows[] = [
                    'account_id' => (int) $accId,
                    'amount' => round($amt, 2),
                    'narration' => $request->input("narration_text.{$idx}") ?: 'Receipt',
                ];
                $computedTotal += round($amt, 2);
            }
        }
        $computedTotal = round($computedTotal, 2);
        if (empty($validRows) || $computedTotal <= 0) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'amount' => 'Please select a valid Deposit Account and enter an amount greater than 0.',
            ]);
        }
        $request->merge(['total_amount' => $computedTotal]);

        DB::beginTransaction();
        try {
            $voucherMaster = \App\Models\VoucherMaster::where('id', $id)
                ->where('voucher_type', \App\Models\VoucherMaster::TYPE_CONTRA)
                ->first();

            if (!$voucherMaster) {
                return back()->with('error', 'Internal Transfer Voucher not found.');
            }

            // Reverse Journal Entries and update Account Balances
            $journalService = app(\App\Services\JournalEntryService::class);
            $journalService->reverseEntriesForSource($voucherMaster);

            $voucherMaster->details()->delete();
            $voucherMaster->delete();

            DB::commit();

            if (request()->ajax() || request()->wantsJson()) {
                return response()->json(['success' => true, 'message' => 'Internal Transfer Voucher deleted successfully.']);
            }
            return back()->with('success', 'Internal Transfer Voucher deleted successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Internal Transfer Delete Error: ' . $e->getMessage());
            if (request()->ajax() || request()->wantsJson()) {
                return response()->json(['message' => 'Failed to delete Internal Transfer Voucher: ' . $e->getMessage()], 500);
            }
            return back()->with('error', 'Failed to delete Internal Transfer Voucher: ' . $e->getMessage());
        }
    }

    /**
     * Unified All Vouchers Creation View
     */
    public function createUnified()
    {
        $excludedCodes = ['AR', 'AP', 'SALES', 'PURCHASE', 'GEN-EXP'];
        $excludedTitles = ['Accounts Receivable', 'Accounts Payable', 'Sales Revenue', 'Purchase Expense'];

        $accounts = DB::table('accounts')
            ->where('status', 1)
            ->whereNotIn('account_code', $excludedCodes)
            ->whereNotIn('title', $excludedTitles)
            ->orderBy('title')
            ->get();

        $customers = DB::table('customers')
            ->select('id', 'customer_name', 'mobile', 'opening_balance')
            ->orderBy('customer_name')
            ->get();

        $vendors = DB::table('vendors')
            ->select('id', 'name', 'phone', 'opening_balance')
            ->orderBy('name')
            ->get();

        $expenseCategories = DB::table('expense_categories')
            ->orderBy('name')
            ->get();

        $lastExp = DB::table('expense_vouchers')->latest('id')->first();
        $nextEvid = 'EVID-' . str_pad($lastExp ? $lastExp->id + 1 : 1, 3, '0', STR_PAD_LEFT);

        $lastTv = DB::table('voucher_masters')
            ->where('voucher_no', 'like', 'TVID-%')
            ->orWhere('voucher_type', 'journal')
            ->latest('id')
            ->first();
        $nextTvid = 'TVID-' . str_pad($lastTv ? $lastTv->id + 1 : 1, 3, '0', STR_PAD_LEFT);

        $lastItv = DB::table('voucher_masters')
            ->where('voucher_no', 'like', 'ITV-%')
            ->orWhere('voucher_type', 'contra')
            ->latest('id')
            ->first();
        $nextItvid = 'ITV-' . str_pad($lastItv ? $lastItv->id + 1 : 1, 3, '0', STR_PAD_LEFT);

        return view('admin_panel.vochers.unified_create', compact(
            'accounts',
            'customers',
            'vendors',
            'expenseCategories',
            'nextEvid',
            'nextTvid',
            'nextItvid'
        ));
    }

    /**
     * Unified All Vouchers History View
     */
    public function voucherHistory()
    {
        $accounts = DB::table('accounts')
            ->where('status', 1)
            ->orderBy('title')
            ->get();

        return view('admin_panel.vochers.history', compact('accounts'));
    }

    /**
     * DataTables JSON for Unified All Vouchers History
     */
    public function voucherHistoryData(Request $request)
    {
        $type = $request->get('type', 'all');
        $fromDate = $request->get('from_date');
        $toDate = $request->get('to_date');
        $partyType = $request->get('party_type');
        $accountId = $request->get('account_id');
        $minAmount = $request->get('min_amount');
        $maxAmount = $request->get('max_amount');
        $searchValue = strtolower(trim($request->input('search.value') ?? ''));

        $user = auth()->user();
        $canDeleteExpense = $user ? ($user->can('expense.voucher.delete') || $user->can('all.vouchers.delete')) : false;
        $canDeleteReceipt = $user ? ($user->can('receipts.voucher.delete') || $user->can('all.vouchers.delete')) : false;
        $canDeletePayment = $user ? ($user->can('payment.voucher.delete') || $user->can('all.vouchers.delete')) : false;

        $records = collect();

        // 1. Expense Vouchers
        if ($type === 'all' || $type === 'expense') {
            $evQuery = DB::table('expense_vouchers');

            if ($fromDate) {
                $evQuery->whereDate('entry_date', '>=', $fromDate);
            }
            if ($toDate) {
                $evQuery->whereDate('entry_date', '<=', $toDate);
            }
            if ($partyType) {
                if ($partyType === 'customer') {
                    $evQuery->whereIn('type', ['customer', 'walkin']);
                } elseif ($partyType === 'vendor') {
                    $evQuery->where('type', 'vendor');
                }
            }
            if ($accountId) {
                $evQuery->where(function($q) use ($accountId) {
                    $q->where('row_account_id', 'like', '%"' . $accountId . '"%')
                      ->orWhere('row_account_id', 'like', '%[' . $accountId . ']%')
                      ->orWhere('row_account_id', 'like', '%,' . $accountId . ',%');
                });
            }
            if ($minAmount !== null && $minAmount !== '') {
                $evQuery->where('total_amount', '>=', (float)$minAmount);
            }
            if ($maxAmount !== null && $maxAmount !== '') {
                $evQuery->where('total_amount', '<=', (float)$maxAmount);
            }

            $expenseList = $evQuery->orderBy('id', 'desc')->get();

            $customerIds = $expenseList->whereIn('type', ['customer', 'walkin'])->pluck('party_id')->unique()->filter();
            $vendorIds = $expenseList->where('type', 'vendor')->pluck('party_id')->unique()->filter();
            $accountIds = $expenseList->whereNotIn('type', ['customer', 'walkin', 'vendor'])->pluck('party_id')->unique()->filter();

            $customers = DB::table('customers')->whereIn('id', $customerIds)->pluck('customer_name', 'id');
            $vendors = DB::table('vendors')->whereIn('id', $vendorIds)->pluck('name', 'id');
            $accountsMap = DB::table('accounts')->whereIn('id', $accountIds)->pluck('title', 'id');

            foreach ($expenseList as $ev) {
                $pName = '-';
                $pType = '-';
                if ($ev->type === 'vendor') {
                    $pName = $vendors[$ev->party_id] ?? 'Vendor #' . $ev->party_id;
                    $pType = 'Vendor';
                } elseif ($ev->type === 'customer' || $ev->type === 'walkin') {
                    $pName = $customers[$ev->party_id] ?? 'Customer #' . $ev->party_id;
                    $pType = 'Customer';
                } elseif (is_numeric($ev->type)) {
                    $pName = $accountsMap[$ev->party_id] ?? 'Account #' . $ev->party_id;
                    $pType = 'Account';
                }

                // Determine expense category or account name
                $accIds = json_decode($ev->row_account_id, true);
                $detailText = 'Expense Account';
                if (is_array($accIds) && !empty($accIds)) {
                    $firstId = $accIds[0];
                    $catName = DB::table('expense_categories')->where('id', $firstId)->value('name');
                    if (!$catName) {
                        $catName = DB::table('accounts')->where('id', $firstId)->value('title');
                    }
                    if ($catName) $detailText = $catName;
                }
                if ($detailText === 'Expense Account' && $ev->reference_no) {
                    $detailText = 'Ref: ' . $ev->reference_no;
                }

                $canDelete = $canDeleteExpense;

                $records->push([
                    'id' => $ev->id,
                    'voucher_no' => $ev->evid ?: 'EV-' . $ev->id,
                    'type_label' => 'Expense',
                    'source' => 'expense',
                    'date' => $ev->entry_date ? date('Y-m-d', strtotime($ev->entry_date)) : '-',
                    'party_name' => $pName,
                    'party_type_label' => $pType,
                    'detail' => $detailText,
                    'amount' => (float)$ev->total_amount,
                    'remarks' => $ev->remarks ?: '-',
                    'print_url' => route('expenseprint', $ev->id),
                    'delete_url' => $canDelete ? route('expense_vouchers.destroy', $ev->id) : null,
                    'delete_method' => 'DELETE',
                    'created_at' => $ev->created_at ?? $ev->entry_date,
                ]);
            }
        }

        // 2. Receipt Vouchers (Payment In)
        if ($type === 'all' || $type === 'payment_in') {
            $rvQuery = DB::table('voucher_masters')->where('voucher_type', 'receipt');

            if ($fromDate) {
                $rvQuery->whereDate('date', '>=', $fromDate);
            }
            if ($toDate) {
                $rvQuery->whereDate('date', '<=', $toDate);
            }
            if ($partyType) {
                if ($partyType === 'customer') {
                    $rvQuery->where('party_type', 'like', '%Customer%');
                } elseif ($partyType === 'vendor') {
                    $rvQuery->where('party_type', 'like', '%Vendor%');
                }
            }
            if ($accountId) {
                $matchingMasterIds = DB::table('voucher_details')->where('account_id', $accountId)->pluck('voucher_master_id');
                $rvQuery->whereIn('id', $matchingMasterIds);
            }
            if ($minAmount !== null && $minAmount !== '') {
                $rvQuery->where('total_amount', '>=', (float)$minAmount);
            }
            if ($maxAmount !== null && $maxAmount !== '') {
                $rvQuery->where('total_amount', '<=', (float)$maxAmount);
            }

            $receiptList = $rvQuery->orderBy('id', 'desc')->get();

            $custIds = $receiptList->filter(fn($v) => str_contains($v->party_type ?? '', 'Customer'))->pluck('party_id')->unique();
            $vendIds = $receiptList->filter(fn($v) => str_contains($v->party_type ?? '', 'Vendor'))->pluck('party_id')->unique();
            $accIds = $receiptList->filter(fn($v) => str_contains($v->party_type ?? '', 'Account'))->pluck('party_id')->unique();

            $customers = DB::table('customers')->whereIn('id', $custIds)->pluck('customer_name', 'id');
            $vendors = DB::table('vendors')->whereIn('id', $vendIds)->pluck('name', 'id');
            $accountsMap = DB::table('accounts')->whereIn('id', $accIds)->pluck('title', 'id');

            // Find Cash/Bank Accounts used in Receipt Voucher details (where debit > 0)
            $receiptAccounts = DB::table('voucher_details')
                ->join('accounts', 'accounts.id', '=', 'voucher_details.account_id')
                ->whereIn('voucher_details.voucher_master_id', $receiptList->pluck('id'))
                ->where('voucher_details.debit', '>', 0)
                ->select('voucher_details.voucher_master_id', 'accounts.title')
                ->get()
                ->keyBy('voucher_master_id');

            foreach ($receiptList as $rv) {
                $pName = '-';
                $pType = '-';
                if (str_contains($rv->party_type ?? '', 'Customer')) {
                    $pName = $customers[$rv->party_id] ?? 'Customer #' . $rv->party_id;
                    $pType = 'Customer';
                } elseif (str_contains($rv->party_type ?? '', 'Vendor')) {
                    $pName = $vendors[$rv->party_id] ?? 'Vendor #' . $rv->party_id;
                    $pType = 'Vendor';
                } elseif (str_contains($rv->party_type ?? '', 'Account')) {
                    $pName = $accountsMap[$rv->party_id] ?? 'Account #' . $rv->party_id;
                    $pType = 'Account';
                }

                $canDelete = $canDeleteReceipt;
                $detailName = isset($receiptAccounts[$rv->id]) ? $receiptAccounts[$rv->id]->title : 'Receipt';

                $records->push([
                    'id' => $rv->id,
                    'voucher_no' => $rv->voucher_no ?: 'RV-' . $rv->id,
                    'type_label' => 'Payment In',
                    'source' => 'payment_in',
                    'date' => $rv->date ? date('Y-m-d', strtotime($rv->date)) : '-',
                    'party_name' => $pName,
                    'party_type_label' => $pType,
                    'detail' => $detailName,
                    'amount' => (float)$rv->total_amount,
                    'remarks' => $rv->remarks ?: '-',
                    'print_url' => route('print', $rv->id),
                    'delete_url' => $canDelete ? route('receipt_vouchers.destroy', $rv->id) : null,
                    'delete_method' => 'DELETE',
                    'created_at' => $rv->created_at ?? $rv->date,
                ]);
            }
        }

        // 3. Payment Vouchers (Payment Out)
        if ($type === 'all' || $type === 'payment_out') {
            $pvQuery = DB::table('voucher_masters')->where('voucher_type', 'payment');

            if ($fromDate) {
                $pvQuery->whereDate('date', '>=', $fromDate);
            }
            if ($toDate) {
                $pvQuery->whereDate('date', '<=', $toDate);
            }
            if ($partyType) {
                if ($partyType === 'customer') {
                    $pvQuery->where('party_type', 'like', '%Customer%');
                } elseif ($partyType === 'vendor') {
                    $pvQuery->where('party_type', 'like', '%Vendor%');
                }
            }
            if ($accountId) {
                $matchingMasterIds = DB::table('voucher_details')->where('account_id', $accountId)->pluck('voucher_master_id');
                $pvQuery->whereIn('id', $matchingMasterIds);
            }
            if ($minAmount !== null && $minAmount !== '') {
                $pvQuery->where('total_amount', '>=', (float)$minAmount);
            }
            if ($maxAmount !== null && $maxAmount !== '') {
                $pvQuery->where('total_amount', '<=', (float)$maxAmount);
            }

            $paymentList = $pvQuery->orderBy('id', 'desc')->get();

            $custIds = $paymentList->filter(fn($v) => str_contains($v->party_type ?? '', 'Customer'))->pluck('party_id')->unique();
            $vendIds = $paymentList->filter(fn($v) => str_contains($v->party_type ?? '', 'Vendor'))->pluck('party_id')->unique();
            $accIds = $paymentList->filter(fn($v) => str_contains($v->party_type ?? '', 'Account'))->pluck('party_id')->unique();

            $customers = DB::table('customers')->whereIn('id', $custIds)->pluck('customer_name', 'id');
            $vendors = DB::table('vendors')->whereIn('id', $vendIds)->pluck('name', 'id');
            $accountsMap = DB::table('accounts')->whereIn('id', $accIds)->pluck('title', 'id');

            // Find Cash/Bank Accounts used in Payment Voucher details (where credit > 0)
            $paymentAccounts = DB::table('voucher_details')
                ->join('accounts', 'accounts.id', '=', 'voucher_details.account_id')
                ->whereIn('voucher_details.voucher_master_id', $paymentList->pluck('id'))
                ->where('voucher_details.credit', '>', 0)
                ->select('voucher_details.voucher_master_id', 'accounts.title')
                ->get()
                ->keyBy('voucher_master_id');

            foreach ($paymentList as $pv) {
                $pName = '-';
                $pType = '-';
                if (str_contains($pv->party_type ?? '', 'Vendor')) {
                    $pName = $vendors[$pv->party_id] ?? 'Vendor #' . $pv->party_id;
                    $pType = 'Vendor';
                } elseif (str_contains($pv->party_type ?? '', 'Customer')) {
                    $pName = $customers[$pv->party_id] ?? 'Customer #' . $pv->party_id;
                    $pType = 'Customer';
                } elseif (str_contains($pv->party_type ?? '', 'Account')) {
                    $pName = $accountsMap[$pv->party_id] ?? 'Account #' . $pv->party_id;
                    $pType = 'Account';
                }

                $canDelete = $canDeletePayment;
                $detailName = isset($paymentAccounts[$pv->id]) ? $paymentAccounts[$pv->id]->title : 'Payment';

                $records->push([
                    'id' => $pv->id,
                    'voucher_no' => $pv->voucher_no ?: 'PV-' . $pv->id,
                    'type_label' => 'Payment Out',
                    'source' => 'payment_out',
                    'date' => $pv->date ? date('Y-m-d', strtotime($pv->date)) : '-',
                    'party_name' => $pName,
                    'party_type_label' => $pType,
                    'detail' => $detailName,
                    'amount' => (float)$pv->total_amount,
                    'remarks' => $pv->remarks ?: '-',
                    'print_url' => route('Paymentprint', $pv->id),
                    'delete_url' => $canDelete ? route('payment_vouchers.destroy', $pv->id) : null,
                    'delete_method' => 'DELETE',
                    'created_at' => $pv->created_at ?? $pv->date,
                ]);
            }
        }

        // 4. Party Transfers (Party to Party)
        if ($type === 'all' || $type === 'party_transfer' || $type === 'transfer') {
            $tvQuery = DB::table('voucher_masters')->where('voucher_type', 'journal');

            if ($fromDate) {
                $tvQuery->whereDate('date', '>=', $fromDate);
            }
            if ($toDate) {
                $tvQuery->whereDate('date', '<=', $toDate);
            }
            if ($minAmount !== null && $minAmount !== '') {
                $tvQuery->where('total_amount', '>=', (float)$minAmount);
            }
            if ($maxAmount !== null && $maxAmount !== '') {
                $tvQuery->where('total_amount', '<=', (float)$maxAmount);
            }

            $transferList = $tvQuery->orderBy('id', 'desc')->get();

            foreach ($transferList as $tv) {
                $partyName = '-';
                if ($tv->remarks && str_contains($tv->remarks, 'Party Transfer:')) {
                    $parts = explode('|', $tv->remarks);
                    $partyName = trim(str_replace('Party Transfer:', '', $parts[0]));
                } else {
                    $partyName = $tv->remarks ?: 'Party Transfer';
                }

                $canDelete = $user && ($user->can('all.vouchers.delete') || $user->can('vouchers.create') || $user->can('payment.voucher.delete'));

                $records->push([
                    'id' => $tv->id,
                    'voucher_no' => $tv->voucher_no ?: 'TVID-' . $tv->id,
                    'type_label' => 'Party Transfer',
                    'source' => 'party_transfer',
                    'date' => $tv->date ? date('Y-m-d', strtotime($tv->date)) : '-',
                    'party_name' => $partyName,
                    'party_type_label' => 'Party Transfer',
                    'detail' => 'Transfer',
                    'amount' => (float)$tv->total_amount,
                    'remarks' => $tv->remarks ?: '-',
                    'print_url' => route('print', $tv->id),
                    'delete_url' => $canDelete ? route('party_transfer.destroy', $tv->id) : null,
                    'delete_method' => 'DELETE',
                    'created_at' => $tv->created_at ?? $tv->date,
                ]);
            }
        }

        // 5. Internal Transfers (Bank/Cash to Bank/Cash)
        if ($type === 'all' || $type === 'internal_transfer' || $type === 'contra') {
            $itQuery = DB::table('voucher_masters')->where('voucher_type', \App\Models\VoucherMaster::TYPE_CONTRA);

            if ($fromDate) {
                $itQuery->whereDate('date', '>=', $fromDate);
            }
            if ($toDate) {
                $itQuery->whereDate('date', '<=', $toDate);
            }
            if ($accountId) {
                $matchingMasterIds = DB::table('voucher_details')->where('account_id', $accountId)->pluck('voucher_master_id');
                $itQuery->whereIn('id', $matchingMasterIds);
            }
            if ($minAmount !== null && $minAmount !== '') {
                $itQuery->where('total_amount', '>=', (float)$minAmount);
            }
            if ($maxAmount !== null && $maxAmount !== '') {
                $itQuery->where('total_amount', '<=', (float)$maxAmount);
            }

            $itList = $itQuery->orderBy('id', 'desc')->get();

            foreach ($itList as $it) {
                $transferDesc = '-';
                if ($it->remarks && str_contains($it->remarks, 'Internal Transfer:')) {
                    $parts = explode('|', $it->remarks);
                    $transferDesc = trim(str_replace('Internal Transfer:', '', $parts[0]));
                } else {
                    $transferDesc = $it->remarks ?: 'Internal Transfer';
                }

                $canDelete = $user && ($user->can('all.vouchers.delete') || $user->can('vouchers.create') || $user->can('payment.voucher.delete'));

                $records->push([
                    'id' => $it->id,
                    'voucher_no' => $it->voucher_no ?: 'ITV-' . $it->id,
                    'type_label' => 'Internal Transfer',
                    'source' => 'internal_transfer',
                    'date' => $it->date ? date('Y-m-d', strtotime($it->date)) : '-',
                    'party_name' => $transferDesc,
                    'party_type_label' => 'Bank/Cash',
                    'detail' => 'Internal Transfer',
                    'amount' => (float)$it->total_amount,
                    'remarks' => $it->remarks ?: '-',
                    'print_url' => route('print', $it->id),
                    'delete_url' => $canDelete ? route('internal_transfer.destroy', $it->id) : null,
                    'delete_method' => 'DELETE',
                    'created_at' => $it->created_at ?? $it->date,
                ]);
            }
        }

        // Global search filtering
        if (!empty($searchValue)) {
            $records = $records->filter(function($item) use ($searchValue) {
                return str_contains(strtolower($item['voucher_no']), $searchValue)
                    || str_contains(strtolower($item['party_name']), $searchValue)
                    || str_contains(strtolower($item['party_type_label']), $searchValue)
                    || str_contains(strtolower($item['remarks']), $searchValue)
                    || str_contains(strtolower($item['detail']), $searchValue)
                    || str_contains((string)$item['amount'], $searchValue)
                    || str_contains(strtolower($item['date']), $searchValue);
            });
        }

        // Calculate summaries
        $totalAmount = $records->sum('amount');
        $totalExpense = $records->where('source', 'expense')->sum('amount');
        $totalPaymentIn = $records->where('source', 'payment_in')->sum('amount');
        $totalPaymentOut = $records->where('source', 'payment_out')->sum('amount');
        $totalPartyTransfer = $records->where('source', 'party_transfer')->sum('amount');
        $totalInternalTransfer = $records->where('source', 'internal_transfer')->sum('amount');

        // Sort records by date descending
        $sorted = $records->sortByDesc(function($item) {
            return $item['date'] . ' ' . ($item['created_at'] ?? '');
        })->values();

        $totalCount = $sorted->count();
        $start = (int)$request->input('start', 0);
        $length = (int)$request->input('length', 25);
        if ($length > 0) {
            $pagedData = $sorted->slice($start, $length)->values();
        } else {
            $pagedData = $sorted;
        }

        return response()->json([
            'draw' => (int)$request->input('draw', 1),
            'recordsTotal' => $totalCount,
            'recordsFiltered' => $totalCount,
            'data' => $pagedData,
            'summary' => [
                'total_amount' => $totalAmount,
                'total_expense' => $totalExpense,
                'total_income' => 0,
                'total_payment_in' => $totalPaymentIn,
                'total_payment_out' => $totalPaymentOut,
                'total_party_transfer' => $totalPartyTransfer,
                'total_internal_transfer' => $totalInternalTransfer,
            ]
        ]);
    }

    /**
     * Normalize date string (handling both d/m/Y and Y-m-d) to Y-m-d for database storage
     */
    private function normalizeVoucherDate($dateStr)
    {
        if (empty($dateStr)) return date('Y-m-d');
        $clean = trim($dateStr);
        if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})$/', $clean, $m)) {
            return sprintf('%04d-%02d-%02d', (int)$m[3], (int)$m[2], (int)$m[1]);
        }
        $ts = strtotime($clean);
        return $ts ? date('Y-m-d', $ts) : date('Y-m-d');
    }
}

