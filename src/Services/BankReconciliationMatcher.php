<?php

namespace Alimarchal\LaravelChartOfAccounts\Services;

use Alimarchal\LaravelChartOfAccounts\Exceptions\AccountingException;
use Alimarchal\LaravelChartOfAccounts\Models\BankAccount;
use Alimarchal\LaravelChartOfAccounts\Models\BankStatement;
use Alimarchal\LaravelChartOfAccounts\Models\JournalEntryLine;
use Alimarchal\LaravelChartOfAccounts\Models\Reconciliation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class BankReconciliationMatcher
{
    /**
     * @return Collection<int, JournalEntryLine>
     */
    public function candidates(Reconciliation $reconciliation, float|int|string $tolerance = 0.01): Collection
    {
        /** @var BankAccount $bankAccount */
        $bankAccount = $reconciliation->bankAccount()->with('chartOfAccount')->firstOrFail();
        $statementBalance = (float) $reconciliation->statement_balance;
        $bookBalance = (float) $reconciliation->book_balance;
        $targetDifference = abs($statementBalance - $bookBalance);
        $tolerance = max((float) $tolerance, 0.01);

        return JournalEntryLine::query()
            ->with(['journalEntry', 'account'])
            ->where('chart_of_account_id', $bankAccount->chart_of_account_id)
            ->where('reconciliation_status', '!=', 'reconciled')
            ->whereHas('journalEntry', function ($query) use ($reconciliation): void {
                $query->where('status', 'posted')
                    ->whereDate('entry_date', '<=', $reconciliation->statement_date);
            })
            ->when($targetDifference > 0, function ($query) use ($targetDifference, $tolerance): void {
                $query->whereRaw('ABS((debit + credit) - ?) <= ?', [$targetDifference, $tolerance]);
            })
            ->orderByDesc('id')
            ->limit(100)
            ->get();
    }

    /**
     * @param  array<int, int>  $lineIds
     */
    public function reconcile(Reconciliation $reconciliation, array $lineIds): Reconciliation
    {
        return DB::transaction(function () use ($reconciliation, $lineIds): Reconciliation {
            if ($reconciliation->status === 'completed') {
                throw new AccountingException('A completed reconciliation cannot take more lines.');
            }

            $lineIds = array_values(array_unique(array_map('intval', $lineIds)));
            $accountId = BankAccount::query()->whereKey($reconciliation->bank_account_id)->value('chart_of_account_id');

            $eligible = JournalEntryLine::query()
                ->whereIn('id', $lineIds)
                ->where('chart_of_account_id', $accountId)
                ->whereHas('journalEntry', fn ($query) => $query->where('status', 'posted')->whereDate('entry_date', '<=', $reconciliation->statement_date))
                ->count();

            if ($accountId === null || $eligible !== count($lineIds)) {
                throw new AccountingException('Only posted lines of the bank account, dated on or before the statement date, can be reconciled.');
            }

            JournalEntryLine::query()
                ->whereIn('id', $lineIds)
                ->where('reconciliation_status', '!=', 'reconciled')
                ->update([
                    'reconciliation_id' => $reconciliation->id,
                    'reconciliation_status' => 'reconciled',
                    'reconciled_at' => now(),
                    'reconciled_by' => Auth::id(),
                    'updated_at' => now(),
                ]);

            // The statement closing balance is cumulative, so the book side is too: everything reconciled so far for this bank
            // account up to the statement date (earlier statements' lines and this one's), not only this statement's lines.
            $bookBalance = (float) JournalEntryLine::query()
                ->whereIn('reconciliation_id', Reconciliation::query()
                    ->where('bank_account_id', $reconciliation->bank_account_id)
                    ->whereDate('statement_date', '<=', $reconciliation->statement_date)
                    ->select('id'))
                ->selectRaw('COALESCE(SUM(debit - credit), 0) as balance')
                ->value('balance') + $this->openingBalance($reconciliation);

            $reconciliation->forceFill([
                'book_balance' => $bookBalance,
                'status' => round((float) $bookBalance, 2) === round((float) $reconciliation->statement_balance, 2) ? 'completed' : 'draft',
                'completed_at' => round((float) $bookBalance, 2) === round((float) $reconciliation->statement_balance, 2) ? now() : null,
                'completed_by' => round((float) $bookBalance, 2) === round((float) $reconciliation->statement_balance, 2) ? Auth::id() : null,
            ])->save();

            return $reconciliation->refresh()->load('lines');
        });
    }

    /**
     * What the account already held before its first imported statement starts: the posted ledger lines dated before that statement,
     * taken as cleared (opening balances and earlier transactions the statements do not cover). Without it a bank account that
     * already has a balance could never agree with its first statement.
     */
    private function openingBalance(Reconciliation $reconciliation): float
    {
        $firstStart = BankStatement::query()
            ->where('bank_account_id', $reconciliation->bank_account_id)
            ->whereDate('to_date', '<=', $reconciliation->statement_date)
            ->min('from_date');
        $accountId = BankAccount::query()->whereKey($reconciliation->bank_account_id)->value('chart_of_account_id');

        if ($firstStart === null || $accountId === null) {
            return 0.0;
        }

        return (float) JournalEntryLine::query()
            ->where('chart_of_account_id', $accountId)
            ->whereNull('reconciliation_id')
            ->whereHas('journalEntry', fn ($query) => $query->where('status', 'posted')->whereDate('entry_date', '<', $firstStart))
            ->selectRaw('COALESCE(SUM(debit - credit), 0) as balance')
            ->value('balance');
    }
}
