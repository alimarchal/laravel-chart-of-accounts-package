<?php

namespace Alimarchal\LaravelChartOfAccounts\Reports;

use Alimarchal\LaravelChartOfAccounts\Support\CurrentBranch;
use Alimarchal\LaravelChartOfAccounts\Support\CurrentCompany;
use Alimarchal\LaravelChartOfAccounts\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The income statement by cost centre (departmental): revenue, expenses and net income of each cost centre for a date range (same
 * range rules as the income statement). Lines with no cost centre show as "Not allocated". Revenue and expenses are told apart by the
 * account type, so contra accounts (sales returns) reduce revenue.
 */
class CostCenterIncomeStatementReport
{
    /**
     * @param  array<string, mixed>  $filters  date_from, date_to
     * @return Collection<int, array{cost_center_id: int|null, code: string|null, name: string, revenue: string, expenses: string, net_income: string}>
     */
    public function rows(array $filters = []): Collection
    {
        [$from, $to] = app(IncomeStatementReport::class)->range($filters);

        return DB::table('accounting_journal_entry_lines as line')
            ->join('accounting_journal_entries as entry', 'entry.id', '=', 'line.journal_entry_id')
            ->join('accounting_chart_of_accounts as coa', 'coa.id', '=', 'line.chart_of_account_id')
            ->join('accounting_account_types as type', 'type.id', '=', 'coa.account_type_id')
            ->leftJoin('accounting_cost_centers as cc', 'cc.id', '=', 'line.cost_center_id')
            ->whereIn('entry.company_id', CurrentCompany::ids())
            ->when(CurrentBranch::reportIds() !== null, fn ($query) => $query->whereIn('entry.branch_id', CurrentBranch::reportIds()))
            ->where('type.report_group', 'IncomeStatement')
            ->where('entry.status', 'posted')
            ->where('entry.is_closing_entry', false)
            ->where('entry.entry_date', '>=', $from)
            ->where('entry.entry_date', '<', Carbon::parse($to)->addDay()->toDateString())
            ->groupBy('line.cost_center_id', 'cc.code', 'cc.name', 'type.code')
            ->selectRaw('line.cost_center_id, cc.code, cc.name, type.code as type_code, COALESCE(SUM(line.base_debit), 0) as debits, COALESCE(SUM(line.base_credit), 0) as credits')
            ->get()
            ->groupBy(fn ($row) => $row->cost_center_id === null ? 0 : (int) $row->cost_center_id)
            ->map(function (Collection $group, int $id): array {
                $revenue = 0;
                $expenses = 0;

                foreach ($group as $row) {
                    $debits = Money::toCents((string) $row->debits);
                    $credits = Money::toCents((string) $row->credits);

                    if ($row->type_code === 'INCOME') {
                        $revenue += $credits - $debits;
                    } else {
                        $expenses += $debits - $credits;
                    }
                }

                return [
                    'cost_center_id' => $id === 0 ? null : $id,
                    'code' => $id === 0 ? null : (string) $group->first()->code,
                    'name' => $id === 0 ? 'Not allocated' : (string) $group->first()->name,
                    'revenue' => Money::fromCents($revenue),
                    'expenses' => Money::fromCents($expenses),
                    'net_income' => Money::fromCents($revenue - $expenses),
                ];
            })
            ->sortBy(fn (array $row) => ($row['code'] === null ? '~' : '').$row['code'])
            ->values();
    }
}
