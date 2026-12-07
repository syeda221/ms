<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\JournalEntry;
use App\Services\BalanceService;
use Illuminate\Console\Command;

class FixCustomerChangeJournalEntries extends Command
{
    protected $signature = 'ledger:fix-change-entries {--dry-run : Show what would be updated without modifying data}';

    protected $description = 'Detach Customer party from Cash/Bank Change Returned journal entries and resync customer previous_balance from AR';

    public function handle(BalanceService $balanceService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $arId = $balanceService->getAccountsReceivableId();

        $query = JournalEntry::where('party_type', Customer::class)
            ->where('account_id', '!=', $arId)
            ->where('description', 'like', 'Change returned to customer%');

        $count = $query->count();
        $this->info("Found {$count} historical 'Change returned' journal entries linked to Customer on non-AR accounts.");

        if ($count > 0 && ! $dryRun) {
            $affectedCustomerIds = (clone $query)->distinct()->pluck('party_id')->filter()->all();

            $updated = $query->update([
                'party_type' => null,
                'party_id' => null,
            ]);

            $this->info("Detached Customer party from {$updated} journal entries.");

            foreach ($affectedCustomerIds as $customerId) {
                $customer = Customer::find($customerId);
                if ($customer) {
                    $customer->previous_balance = $balanceService->getCustomerBalance($customer->id);
                    $customer->save();
                }
            }

            $this->info('Synced previous_balance for ' . count($affectedCustomerIds) . ' affected customer(s).');
        }

        return self::SUCCESS;
    }
}
