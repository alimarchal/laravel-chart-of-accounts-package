<?php

namespace Alimarchal\LaravelChartOfAccounts\Reports;

use Alimarchal\LaravelChartOfAccounts\Support\CurrentBranch;
use Alimarchal\LaravelChartOfAccounts\Support\CurrentCompany;
use Alimarchal\LaravelChartOfAccounts\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TrialBalanceReport
{
    /**
     * One row per account with its movements (total debits and credits), its signed balance and its closing balance by side
     * (debit_balance / credit_balance: the net of the two, on the side of its sign), in the base currency, posted entries only.
     *
     * Filters: as_of_date (entries dated up to and including it), date_from (with as_of_date: the movement of that period only),
     * search (account code or name), account_type (name, comma separated), report_group, hide_zero.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, \stdClass>
     */
    public function rows(array $filters = []): Collection
    {
        $asOf = $filters['as_of_date'] ?? null;
        $from = $filters['date_from'] ?? null;

        $rows = $asOf || $from || CurrentBranch::reportIds() !== null ? $this->rowsBetween($from, $asOf) : DB::table('vw_accounting_trial_balance')
            ->whereIn('company_id', CurrentCompany::ids())
            ->orderBy('account_code')
            ->get();

        $term = mb_strtolower(trim((string) ($filters['search'] ?? '')));
        $types = array_filter(array_map(fn (string $type) => mb_strtolower(trim($type)), explode(',', (string) ($filters['account_type'] ?? ''))));
        $groups = array_filter(array_map(fn (string $group) => mb_strtolower(trim($group)), explode(',', (string) ($filters['report_group'] ?? ''))));
        $hideZero = filter_var($filters['hide_zero'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return $rows->map(function (object $row): object {
            // The closing balance by side: the net of debits and credits, placed on the side of its sign (what a conventional trial balance lists).
            $net = Money::toCents((string) $row->total_debits) - Money::toCents((string) $row->total_credits);
            $row->debit_balance = Money::fromCents(max($net, 0));
            $row->credit_balance = Money::fromCents(max(-$net, 0));

            return $row;
        })->filter(function (object $row) use ($term, $types, $groups, $hideZero): bool {
            return ($term === '' || str_contains(mb_strtolower($row->account_code.' '.$row->account_name), $term))
                && ($types === [] || in_array(mb_strtolower((string) $row->account_type), $types, true))
                && ($groups === [] || in_array(mb_strtolower((string) $row->report_group), $groups, true))
                && (! $hideZero || Money::toCents($row->total_debits) !== 0 || Money::toCents($row->total_credits) !== 0);
        })->values();
    }

    /**
     * @return Collection<int, \stdClass>
     */
    private function rowsBetween(?string $from, ?string $to): Collection
    {
        // The movements first, from the entries in range: joining the chart to every line ever posted reads the whole ledger for one month.
        $movements = DB::table('accounting_journal_entries as je')
            ->join('accounting_journal_entry_lines as jed', 'jed.journal_entry_id', '=', 'je.id')
            ->whereIn('je.company_id', CurrentCompany::ids())
            ->where('je.status', 'posted')
            ->when($from, fn ($query, string $date) => $query->where('je.entry_date', '>=', $date))
            ->when($to, fn ($query, string $date) => $query->where('je.entry_date', '<', Carbon::parse($date)->addDay()->toDateString()))
            ->when(CurrentBranch::reportIds() !== null, fn ($query) => $query->whereIn('je.branch_id', CurrentBranch::reportIds()))
            ->groupBy('jed.chart_of_account_id')
            ->selectRaw('jed.chart_of_account_id, SUM(jed.base_debit) as debits, SUM(jed.base_credit) as credits');

        return DB::table('accounting_chart_of_accounts as coa')
            ->join('accounting_account_types as at', 'at.id', '=', 'coa.account_type_id')
            ->leftJoinSub($movements, 'movement', 'movement.chart_of_account_id', '=', 'coa.id')
            ->whereIn('coa.company_id', CurrentCompany::ids())
            ->where(fn ($query) => $query->where('coa.is_active', true)->orWhereNotNull('movement.chart_of_account_id'))
            ->orderBy('coa.account_code')
            ->selectRaw("coa.company_id, coa.id as account_id, coa.account_code, coa.account_name, at.name as account_type, at.report_group, coa.normal_balance,
                COALESCE(movement.debits, 0) as total_debits,
                COALESCE(movement.credits, 0) as total_credits,
                CASE WHEN coa.normal_balance = 'debit'
                    THEN COALESCE(movement.debits, 0) - COALESCE(movement.credits, 0)
                    ELSE COALESCE(movement.credits, 0) - COALESCE(movement.debits, 0) END as balance")
            ->get();
    }

    /**
     * Pass the rows you already loaded to avoid aggregating the ledger a second time.
     *
     * @param  Collection<int, \stdClass>|null  $rows
     * @return array<string, float>
     */
    public function totals(?Collection $rows = null): array
    {
        if ($rows !== null) {
            $debit = $rows->sum(fn (\stdClass $row): int => Money::toCents($row->total_debits));
            $credit = $rows->sum(fn (\stdClass $row): int => Money::toCents($row->total_credits));
            $closingDebit = $rows->sum(fn (\stdClass $row): int => max(Money::toCents($row->total_debits) - Money::toCents($row->total_credits), 0));
            $closingCredit = $rows->sum(fn (\stdClass $row): int => max(Money::toCents($row->total_credits) - Money::toCents($row->total_debits), 0));

            return [
                'total_debit' => $debit / 100,
                'total_credit' => $credit / 100,
                'difference' => ($debit - $credit) / 100,
                'total_debit_balance' => $closingDebit / 100,
                'total_credit_balance' => $closingCredit / 100,
                'balance_difference' => ($closingDebit - $closingCredit) / 100,
            ];
        }

        if (CurrentBranch::reportIds() !== null) {
            return $this->totals($this->rowsBetween(null, null));         // the stored view is for the whole company
        }

        $row = DB::table('vw_accounting_trial_balance')
            ->whereIn('company_id', CurrentCompany::ids())
            ->selectRaw('COALESCE(SUM(total_debits), 0) as debit, COALESCE(SUM(total_credits), 0) as credit,
                COALESCE(SUM(CASE WHEN total_debits > total_credits THEN total_debits - total_credits ELSE 0 END), 0) as closing_debit,
                COALESCE(SUM(CASE WHEN total_credits > total_debits THEN total_credits - total_debits ELSE 0 END), 0) as closing_credit')
            ->first();

        return [
            'total_debit' => (float) $row->debit,
            'total_credit' => (float) $row->credit,
            'difference' => (float) $row->debit - (float) $row->credit,
            'total_debit_balance' => (float) $row->closing_debit,
            'total_credit_balance' => (float) $row->closing_credit,
            'balance_difference' => (float) $row->closing_debit - (float) $row->closing_credit,
        ];
    }
}
