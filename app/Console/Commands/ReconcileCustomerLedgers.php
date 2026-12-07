<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\JournalEntry;
use App\Models\VoucherMaster;
use App\Services\BalanceService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcileCustomerLedgers extends Command
{
    protected $signature = 'ledger:reconcile-customers
                            {--customer= : Reconcile only a specific customer ID}
                            {--all : Rebuild customer_ledgers for all customers (default: only mismatched customers)}
                            {--dry-run : Preview mismatched customers without modifying the database}';

    protected $description = 'Reconcile customer_ledgers and customers.previous_balance from authoritative AR journal_entries';

    public function handle(BalanceService $balanceService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $rebuildAll = (bool) $this->option('all');
        $onlyCustomerId = $this->option('customer');
        $arId = $balanceService->getAccountsReceivableId();

        // 1. Ensure no Change Returned Cash/Bank entries remain linked to Customer
        $changeQuery = JournalEntry::where('party_type', Customer::class)
            ->where('account_id', '!=', $arId)
            ->where('description', 'like', 'Change returned to customer%');
        $changeCount = $changeQuery->count();
        if ($changeCount > 0) {
            $this->warn("Found {$changeCount} 'Change returned' entries linked to Customer on non-AR accounts.");
            if (! $dryRun) {
                $changeQuery->update(['party_type' => null, 'party_id' => null]);
                $this->info("Detached Customer party from {$changeCount} 'Change returned' entries.");
            }
        }

        $customersQuery = Customer::query()->orderBy('id');
        if ($onlyCustomerId) {
            $customersQuery->where('id', (int) $onlyCustomerId);
        }
        $customers = $customersQuery->get();

        $reconciledCount = 0;

        foreach ($customers as $customer) {
            $jeBalance = round($balanceService->getCustomerBalance($customer->id), 2);
            $latestCl = CustomerLedger::where('customer_id', $customer->id)->orderByDesc('id')->first();
            $clBalance = $latestCl ? round((float) $latestCl->closing_balance, 2) : round((float) ($customer->opening_balance ?? 0), 2);
            $masterBal = round((float) ($customer->previous_balance ?? 0), 2);

            $needsSync = $rebuildAll
                || abs($jeBalance - $clBalance) > 0.01
                || abs($jeBalance - $masterBal) > 0.01;

            if (! $needsSync) {
                continue;
            }

            $this->line(sprintf(
                'Customer #%d (%s): JE=%.2f | CustomerLedger=%.2f | previous_balance=%.2f',
                $customer->id,
                $customer->customer_name,
                $jeBalance,
                $clBalance,
                $masterBal
            ));

            if ($dryRun) {
                $reconciledCount++;
                continue;
            }

            DB::transaction(function () use ($customer, $arId, $jeBalance) {
                $entries = JournalEntry::where('party_type', Customer::class)
                    ->where('party_id', $customer->id)
                    ->where('account_id', $arId)
                    ->orderBy('entry_date', 'asc')
                    ->orderBy('id', 'asc')
                    ->get();

                $voucherIds = $entries->where('source_type', VoucherMaster::class)
                    ->pluck('source_id')
                    ->filter()
                    ->unique()
                    ->all();
                $vouchersById = empty($voucherIds)
                    ? collect()
                    : VoucherMaster::whereIn('id', $voucherIds)->get()->keyBy('id');

                CustomerLedger::where('customer_id', $customer->id)->delete();

                $running = 0.0;
                foreach ($entries as $entry) {
                    $prev = $running;
                    $delta = (float) $entry->debit - (float) $entry->credit;
                    $running = round($running + $delta, 2);

                    $desc = (string) ($entry->description ?? '');
                    if ($entry->source_type === VoucherMaster::class && $entry->source_id) {
                        $vm = $vouchersById->get($entry->source_id);
                        if ($vm && $vm->remarks && preg_match('/(?:Ref:\s*|#)(RVID-[0-9]+|PVID-[0-9]+)/i', $vm->remarks, $m)) {
                            if (stripos($desc, $m[1]) === false) {
                                $desc = trim($desc . ' (' . strtoupper($m[1]) . ')');
                            }
                        } elseif ($vm && $vm->voucher_no && stripos($desc, $vm->voucher_no) === false) {
                            $desc = trim($desc . ' (' . $vm->voucher_no . ')');
                        }
                    }

                    $isOpening = stripos($desc, 'Opening Balance') !== false;
                    CustomerLedger::create([
                        'customer_id'      => $customer->id,
                        'admin_or_user_id' => 1,
                        'description'      => $desc,
                        'previous_balance' => $prev,
                        'opening_balance'  => $isOpening ? (float) $entry->debit : 0,
                        'closing_balance'  => $running,
                        'created_at'       => $entry->created_at ?? ($entry->entry_date ?: now()),
                        'updated_at'       => $entry->updated_at ?? now(),
                    ]);
                }

                $customer->previous_balance = $jeBalance;
                $customer->save();
            });

            $reconciledCount++;
        }

        $verb = $dryRun ? 'Would reconcile' : 'Reconciled';
        $this->info("{$verb} {$reconciledCount} customer(s).");

        return self::SUCCESS;
    }
}
