<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\Sale;
use App\Models\VoucherDetail;
use App\Models\VoucherMaster;
use App\Services\BalanceService;
use App\Services\JournalEntryService;
use App\Services\TransactionService;
use App\Services\VoucherService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class FixSaleExcessChange extends Command
{
    protected $signature = 'ledger:fix-excess-change
                            {--invoice= : Specific invoice_no to convert (overrides prev-balance > 0 guard)}
                            {--dry-run : Preview affected sales without modifying the database}';

    protected $description = 'Convert accidental Change Returned on registered-customer sales into Previous Balance receipts while preserving original voucher dates';

    public function handle(
        BalanceService $balanceService,
        JournalEntryService $journalEntryService,
        VoucherService $voucherService
    ): int {
        $dryRun = (bool) $this->option('dry-run');
        $onlyInvoice = trim((string) ($this->option('invoice') ?? ''));
        $arId = $balanceService->getAccountsReceivableId();

        $query = Sale::where('sale_status', 'posted')
            ->whereNotNull('customer_id')
            ->where(function ($q) {
                $q->whereNull('walkin_name')->orWhere('walkin_name', '');
            })
            ->where('change', '>', 0)
            ->orderBy('id');

        if ($onlyInvoice !== '') {
            $query->where('invoice_no', $onlyInvoice);
        }

        $sales = $query->get();
        if ($sales->isEmpty()) {
            $this->info('No posted registered-customer sales with change > 0 found.');

            return self::SUCCESS;
        }

        $matchedCount = 0;
        $affectedCustomerIds = [];

        foreach ($sales as $sale) {
            $customer = Customer::find($sale->customer_id);
            if (! $customer || strcasecmp(trim((string) ($customer->customer_type ?? '')), 'Walking Customer') === 0) {
                continue;
            }

            $invoiceNo = trim((string) ($sale->invoice_no ?? ''));
            if ($invoiceNo === '') {
                continue;
            }

            $vouchers = VoucherMaster::with('details')
                ->whereIn('voucher_type', [VoucherMaster::TYPE_RECEIPT, VoucherMaster::TYPE_JOURNAL])
                ->where(function ($q) use ($invoiceNo) {
                    $q->where('remarks', 'like', "%#{$invoiceNo}%")
                        ->orWhereHas('details', function ($dq) use ($invoiceNo) {
                            $dq->where('narration', 'like', "%#{$invoiceNo}%");
                        });
                })
                ->get()
                ->filter(function ($v) use ($invoiceNo) {
                    return TransactionService::matchesInvoiceToken($v->remarks, $invoiceNo)
                        || $v->details->contains(fn ($d) => TransactionService::matchesInvoiceToken($d->narration, $invoiceNo));
                });

            $rv = $vouchers->where('voucher_type', VoucherMaster::TYPE_RECEIPT)->sortByDesc('id')->first();
            $jv = $vouchers->where('voucher_type', VoucherMaster::TYPE_JOURNAL)->sortByDesc('id')->first();

            if (! $rv) {
                $this->warn("Skipping #{$invoiceNo}: no Receipt VoucherMaster found.");
                continue;
            }

            $changeLines = $rv->details->filter(function ($d) {
                return (float) $d->credit > 0 && stripos((string) $d->narration, 'Change returned') !== false;
            });

            if ($changeLines->isEmpty()) {
                $this->warn("Skipping #{$invoiceNo}: receipt voucher {$rv->voucher_no} has no Change Returned credit line.");
                continue;
            }

            $totalReceived = round((float) $rv->details->sum('debit'), 2);
            if ($totalReceived <= 0) {
                $this->warn("Skipping #{$invoiceNo}: total received debit sum is 0.");
                continue;
            }

            $balanceService->ensureCustomerOpeningBalance($customer);

            // Compute customer AR balance immediately before this sale's vouchers
            $excludeVoucherIds = array_values(array_filter([$jv?->id, $rv->id]));
            $minJeId = JournalEntry::where('source_type', VoucherMaster::class)
                ->whereIn('source_id', $excludeVoucherIds)
                ->where('account_id', $arId)
                ->min('id');
            $refDate = ($jv?->date ?? $rv->date)?->format('Y-m-d') ?? date('Y-m-d');

            $prevQuery = JournalEntry::where('party_type', Customer::class)
                ->where('party_id', $customer->id)
                ->where('account_id', $arId);

            if ($minJeId) {
                $prevQuery->where(function ($q) use ($refDate, $minJeId) {
                    $q->where('description', 'like', 'Opening Balance%')
                        ->orWhere('entry_date', '<', $refDate)
                        ->orWhere(function ($q2) use ($refDate, $minJeId) {
                            $q2->where('entry_date', '=', $refDate)
                                ->where('id', '<', $minJeId);
                        });
                });
            }

            $prevBalBeforeSale = round((float) $prevQuery->selectRaw('COALESCE(SUM(debit - credit), 0) as bal')->value('bal'), 2);

            if ($onlyInvoice === '' && $prevBalBeforeSale <= 0.01) {
                continue;
            }

            $matchedCount++;
            $this->line(sprintf(
                'Invoice #%s | Customer: %s (#%d) | PrevBalBeforeSale: %.2f | Bill: %.2f | Received: %.2f | OldChange: %.2f -> NewChange: 0.00',
                $invoiceNo,
                $customer->customer_name,
                $customer->id,
                $prevBalBeforeSale,
                (float) $sale->total_net,
                $totalReceived,
                (float) $sale->change
            ));

            if ($dryRun) {
                continue;
            }

            DB::transaction(function () use ($sale, $rv, $arId, $totalReceived, $invoiceNo, $journalEntryService, $voucherService) {
                // 1. Reverse old Bank/Cash & AR journal entries on this receipt voucher
                $journalEntryService->reverseEntriesForSource($rv);

                // 2. Remove Change Returned detail line(s)
                VoucherDetail::where('voucher_master_id', $rv->id)
                    ->where('credit', '>', 0)
                    ->where('narration', 'like', 'Change returned%')
                    ->delete();

                // 3. Point full received credit to Accounts Receivable (creating line if netPaid was previously 0)
                $arDetails = VoucherDetail::where('voucher_master_id', $rv->id)
                    ->where('account_id', $arId)
                    ->orderBy('id')
                    ->get();

                if ($arDetails->isEmpty()) {
                    VoucherDetail::create([
                        'voucher_master_id' => $rv->id,
                        'account_id' => $arId,
                        'debit' => 0,
                        'credit' => $totalReceived,
                        'narration' => "Payment for Invoice #{$invoiceNo}",
                    ]);
                } else {
                    $primaryAr = $arDetails->first();
                    $primaryAr->debit = 0;
                    $primaryAr->credit = $totalReceived;
                    $primaryAr->narration = "Payment for Invoice #{$invoiceNo}";
                    $primaryAr->save();

                    foreach ($arDetails->slice(1) as $extra) {
                        $extra->delete();
                    }
                }

                // 4. Re-post VoucherMaster preserving its original date
                $rv->total_amount = $totalReceived;
                $rv->remarks = "Auto-Receipt for Sale Invoice #{$invoiceNo}. Received: {$totalReceived}";
                $rv->status = VoucherMaster::STATUS_DRAFT;
                $rv->save();
                $rv->unsetRelation('details');

                $voucherService->postVoucher($rv);

                // 5. Update Sale record without change deduction
                $netTotal = (float) $sale->total_net;
                $sale->cash = $totalReceived;
                $sale->change = 0;
                $sale->change_account_id = null;
                $sale->paid_amount = min($netTotal, $totalReceived);
                $sale->due_amount = max(0, $netTotal - $sale->paid_amount);
                $sale->payment_status = $sale->due_amount <= 0 ? 'paid' : ($sale->paid_amount > 0 ? 'partial' : 'unpaid');
                $sale->save();
            });

            $affectedCustomerIds[] = $customer->id;
        }

        if (! $dryRun && ! empty($affectedCustomerIds)) {
            foreach (array_unique($affectedCustomerIds) as $cid) {
                $this->call('ledger:reconcile-customers', [
                    '--customer' => $cid,
                    '--all' => true,
                ]);
            }
        }

        $actionLabel = $dryRun ? 'Matched (dry run)' : 'Fixed';
        $this->info("{$actionLabel} {$matchedCount} invoice(s).");

        return self::SUCCESS;
    }
}
