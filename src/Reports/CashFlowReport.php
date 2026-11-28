<?php

namespace Alimarchal\LaravelChartOfAccounts\Reports;

use Alimarchal\LaravelChartOfAccounts\Support\CurrentBranch;
use Alimarchal\LaravelChartOfAccounts\Support\CurrentCompany;
use Alimarchal\LaravelChartOfAccounts\Support\Money;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Direct-method cash movements on posted cash and bank lines, net of internal transfers.
 */
class CashFlowReport
{
    /**
     * @param  array<string, mixed>  $filters
     */
    public function rows(array $filters = []): Collection
    {
        return $this->query($filters)->get();
    }

    /**
     * Cash in, cash out and net for the period, aggregated in the database (base currency).
     *
     * @param  array<string, mixed>  $filters
     * @return array{cash_in: string, cash_out: string, net_cash_flow: string}
     */
    public function totals(array $filters = []): array
    {
        $row = DB::query()
            ->fromSub($this->query($filters)->reorder(), 'cash_lines')
            ->selectRaw('COALESCE(SUM(cash_in), 0) as cash_in, COALESCE(SUM(cash_out), 0) as cash_out')
            ->first();

        $in = Money::toCents($row->cash_in);
        $out = Money::toCents($row->cash_out);

        return ['cash_in' => Money::fromCents($in), 'cash_out' => Money::fromCents($out), 'net_cash_flow' => Money::fromCents($in - $out)];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function query(array $filters = []): Builder
    {
        $accountIds = array_values(array_unique(array_merge(
            app(CashBookReport::class)->accountIds(),
            app(BankBookReport::class)->accountIds(),
        )));

        $journal = 'PARTITION BY journal_entry_id';
        $throughLine = "$journal ORDER BY line_no ROWS UNBOUNDED PRECEDING";

        // Offset opposing cash movements in line order so any remainder stays on its account row.
        $cashLines = DB::table('vw_accounting_general_ledger')
            ->whereIn('company_id', CurrentCompany::ids())
            ->when(CurrentBranch::reportIds() !== null, fn ($query) => $query->whereIn('branch_id', CurrentBranch::reportIds()))
            ->whereIn('account_id', $accountIds)
            ->where('status', 'posted')
            ->when($filters['date_from'] ?? null, fn ($query, string $date) => $query->where('entry_date', '>=', $date))
            ->when($filters['date_to'] ?? null, fn ($query, string $date) => $query->where('entry_date', '<', Carbon::parse($date)->addDay()->toDateString()))
            ->select('entry_date', 'reference', 'account_code', 'account_name', 'journal_description', 'journal_entry_id', 'line_no', 'base_debit', 'base_credit')
            ->selectRaw("ROUND(SUM(base_debit) OVER ($throughLine) - SUM(base_credit) OVER ($journal), 2) as remaining_debit")
            ->selectRaw("ROUND(SUM(base_credit) OVER ($throughLine) - SUM(base_debit) OVER ($journal), 2) as remaining_credit");

        $movements = DB::query()->fromSub($cashLines, 'cash_lines')
            ->select('entry_date', 'reference', 'account_code', 'account_name', 'journal_description', 'journal_entry_id', 'line_no')
            ->selectRaw('CASE WHEN remaining_debit <= 0 THEN 0 WHEN remaining_debit < base_debit THEN remaining_debit ELSE base_debit END as cash_in')
            ->selectRaw('CASE WHEN remaining_credit <= 0 THEN 0 WHEN remaining_credit < base_credit THEN remaining_credit ELSE base_credit END as cash_out');

        return DB::query()->fromSub($movements, 'cash_movements')
            ->select('entry_date', 'reference', 'account_code', 'account_name', 'journal_description', 'cash_in', 'cash_out')
            ->selectRaw('ROUND(cash_in - cash_out, 2) as net_cash_flow')
            ->where(fn (Builder $query) => $query->where('cash_in', '>', 0)->orWhere('cash_out', '>', 0))
            ->orderBy('entry_date')
            ->orderBy('journal_entry_id')
            ->orderBy('line_no');
    }
}
