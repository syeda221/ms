<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\JournalEntry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcileAccounts extends Command
{
    protected $signature = 'ledger:reconcile-accounts
                            {--dry-run : Preview account current_balance mismatches without modifying the database}';

    protected $description = 'Sync accounts.current_balance from opening_balance plus authoritative journal_entries';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $accounts = Account::orderBy('id')->get();
        $updatedCount = 0;

        foreach ($accounts as $account) {
            $jeNet = (float) JournalEntry::where('account_id', $account->id)
                ->selectRaw('COALESCE(SUM(debit - credit), 0) as bal')
                ->value('bal');
            $expected = round((float) ($account->opening_balance ?? 0) + $jeNet, 2);
            $current = round((float) ($account->current_balance ?? 0), 2);

            if (abs($expected - $current) <= 0.01) {
                continue;
            }

            $this->line(sprintf(
                'Account #%d (%s): current_balance=%.2f -> expected=%.2f (diff=%.2f)',
                $account->id,
                $account->title,
                $current,
                $expected,
                $expected - $current
            ));

            if (! $dryRun) {
                DB::transaction(function () use ($account, $expected) {
                    $account->current_balance = $expected;
                    $account->save();
                });
            }

            $updatedCount++;
        }

        $label = $dryRun ? 'Mismatched (dry run)' : 'Reconciled';
        $this->info("{$label} {$updatedCount} account(s).");

        return self::SUCCESS;
    }
}
