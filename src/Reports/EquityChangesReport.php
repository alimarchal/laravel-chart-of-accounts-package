<?php

namespace Alimarchal\LaravelChartOfAccounts\Reports;

use Alimarchal\LaravelChartOfAccounts\Support\CurrentBranch;
use Alimarchal\LaravelChartOfAccounts\Support\CurrentCompany;
use Alimarchal\LaravelChartOfAccounts\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Statement of changes in equity for a date range (same range rules as the income statement): for each equity account its opening
 * balance, the movements of the period and its closing balance, plus one row for the profit that is not in any equity account yet.
 *
 * - `profit` is the period's result (year-end closing entries excluded, as in the income statement);
 * - `other` is every other movement of the period: contributions, drawings, and the year-end transfer of the result to retained earnings
 *   (on the profit row it is the transfer out, so the two cancel in the total);
 * - the total closing equals the equity of the balance sheet at the end of the period, profit not yet closed included.
 * Balances are credit-positive.
 */
class EquityChangesReport
{
    public const PROFIT_ROW = 'Profit / (loss) not yet closed to equity';

    /**
     * @param  array<string, mixed>  $filters  date_from, date_to
     * @return array{rows: list<array<string, mixed>>, totals: array<string, string>, date_from: string, date_to: string}
     */
    public function build(array $filters = []): array
    {
        [$from, $to] = app(IncomeStatementReport::class)->range($filters);
        $end = Carbon::parse($to)->addDay()->toDateString();

        $base = fn () => DB::table('accounting_journal_entry_lines as line')
            ->join('accounting_journal_entries as entry', 'entry.id', '=', 'line.journal_entry_id')
            ->join('accounting_chart_of_accounts as coa', 'coa.id', '=', 'line.chart_of_account_id')
            ->join('accounting_account_types as type', 'type.id', '=', 'coa.account_type_id')
            ->whereIn('entry.company_id', CurrentCompany::ids())
            ->when(CurrentBranch::reportIds() !== null, fn ($query) => $query->whereIn('entry.branch_id', CurrentBranch::reportIds()))
            ->where('entry.status', 'posted')
            ->where('entry.entry_date', '<', $end);
        $net = 'line.base_credit - line.base_debit';

        $rows = [];

        $equity = $base()->where('type.code', 'EQUITY')
            ->groupBy('coa.id', 'coa.account_code', 'coa.account_name')->orderBy('coa.account_code')
            ->selectRaw("coa.id as account_id, coa.account_code, coa.account_name,
                COALESCE(SUM(CASE WHEN entry.entry_date < ? THEN {$net} ELSE 0 END), 0) as opening,
                COALESCE(SUM(CASE WHEN entry.entry_date >= ? THEN {$net} ELSE 0 END), 0) as movement", [$from, $from])
            ->get();

        foreach ($equity as $row) {
            $opening = Money::toCents((string) $row->opening);
            $movement = Money::toCents((string) $row->movement);

            if ($opening !== 0 || $movement !== 0) {
                $rows[] = $this->row((int) $row->account_id, (string) $row->account_code, (string) $row->account_name, $opening, 0, $movement);
            }
        }

        $result = $base()->where('type.report_group', 'IncomeStatement')
            ->selectRaw("COALESCE(SUM(CASE WHEN entry.entry_date < ? THEN {$net} ELSE 0 END), 0) as opening,
                COALESCE(SUM(CASE WHEN entry.entry_date >= ? AND entry.is_closing_entry = ? THEN {$net} ELSE 0 END), 0) as profit,
                COALESCE(SUM(CASE WHEN entry.entry_date >= ? AND entry.is_closing_entry = ? THEN {$net} ELSE 0 END), 0) as transfer", [$from, $from, false, $from, true])
            ->first();
        $opening = Money::toCents((string) $result->opening);
        $profit = Money::toCents((string) $result->profit);
        $transfer = Money::toCents((string) $result->transfer);

        if ($opening !== 0 || $profit !== 0 || $transfer !== 0) {
            $rows[] = $this->row(null, '', self::PROFIT_ROW, $opening, $profit, $transfer);
        }

        $sum = fn (string $key) => array_sum(array_map(fn (array $row) => Money::toCents($row[$key]), $rows));

        return [
            'rows' => $rows,
            'totals' => array_combine(['opening', 'profit', 'other', 'closing'], array_map(fn (string $key) => Money::fromCents($sum($key)), ['opening', 'profit', 'other', 'closing'])),
            'date_from' => $from,
            'date_to' => $to,
        ];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(array $filters = []): Collection
    {
        return collect($this->build($filters)['rows']);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(?int $accountId, string $code, string $name, int $opening, int $profit, int $other): array
    {
        return [
            'account_id' => $accountId,
            'account_code' => $code,
            'account_name' => $name,
            'opening' => Money::fromCents($opening),
            'profit' => Money::fromCents($profit),
            'other' => Money::fromCents($other),
            'closing' => Money::fromCents($opening + $profit + $other),
        ];
    }
}
