<?php

namespace Alimarchal\LaravelChartOfAccounts\Reports;

use Alimarchal\LaravelChartOfAccounts\Models\ChartOfAccount;
use Alimarchal\LaravelChartOfAccounts\Models\Company;
use Alimarchal\LaravelChartOfAccounts\Support\CurrentCompany;
use Alimarchal\LaravelChartOfAccounts\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Group reports: each company's report is produced exactly as it would be for that company, then
 * the rows are combined by account code with one column per company and a group total. All
 * companies share the base currency, so amounts add up directly. Accounts flagged as intercompany
 * (due to / due from another company of the group, intercompany sales and purchases) are left out of the
 * group figures and listed under `eliminations`, with the difference that remains when the two sides do
 * not agree. The cash flow shows each company's cash accounts as they are (a transfer between two
 * companies counts as cash out of one and cash in of the other).
 */
class ConsolidatedReport
{
    public const REPORTS = ['trial-balance', 'balance-sheet', 'income-statement', 'cash-flow'];

    public function __construct(private readonly CurrentCompany $companies) {}

    /**
     * @param  Collection<int, Company>  $companies
     * @param  array<string, mixed>  $filters
     * @return array{report: string, companies: array<int, array{id: int, code: string, name: string}>, data: array<int, array<string, mixed>>, totals: array<string, mixed>, filters: array<string, mixed>}
     */
    public function build(string $report, Collection $companies, array $filters = []): array
    {
        abort_unless(in_array($report, self::REPORTS, true), 404);

        $includeZero = (bool) ($filters['include_zero'] ?? false);

        if (in_array($report, ['income-statement', 'cash-flow'], true)) {
            // One date range for every company (the default range is the current company's fiscal year).
            [$from, $to] = app(IncomeStatementReport::class)->range($filters);
            $filters = ['date_from' => $from, 'date_to' => $to];
        } elseif ($report === 'balance-sheet') {
            $filters = ['as_of_date' => $filters['as_of_date'] ?? now()->toDateString()];
        } elseif (! empty($filters['as_of_date'])) {
            // The trial balance as of a date (all time without one).
            $filters = ['as_of_date' => Carbon::parse($filters['as_of_date'])->toDateString()];
        } else {
            $filters = [];
        }

        $filters['include_zero'] = $includeZero;

        $perCompany = $companies->mapWithKeys(fn (Company $company) => [
            $company->code => $this->companies->runAs($company, fn () => $this->companyReport($report, $filters)),
        ]);

        $eliminated = [];

        foreach ($perCompany as $code => $result) {
            foreach ($result['eliminated'] as $row) {
                $key = $row->account_code.'|'.mb_strtolower(trim((string) $row->account_name));
                $eliminated[$key] ??= ['account_code' => $row->account_code, 'account_name' => $row->account_name, 'companies' => [], 'balance_cents' => 0];
                $cents = $this->signed($row);
                $eliminated[$key]['companies'][$code] = ($eliminated[$key]['companies'][$code] ?? 0) + $cents;
                $eliminated[$key]['balance_cents'] += $cents;
            }
        }

        ksort($eliminated, SORT_NATURAL);
        $difference = array_sum(array_column($eliminated, 'balance_cents'));

        $rows = [];

        foreach ($perCompany as $code => $result) {
            foreach ($result['rows'] as $row) {
                // Accounts only merge when they are the same account: the same code in another company's chart can mean something else, so the name and type count too.
                $key = $row->account_code.'|'.mb_strtolower(trim((string) $row->account_name)).'|'.mb_strtolower((string) ($row->account_type ?? ''));
                $rows[$key] ??= [
                    'account_code' => $row->account_code,
                    'account_name' => $row->account_name,
                    'account_type' => $row->account_type ?? null,
                    'normal_balance' => $row->normal_balance ?? null,
                    'companies' => [],
                    'balance_cents' => 0,
                ];
                $cents = Money::toCents((string) $row->balance);
                $rows[$key]['companies'][$code] = ($rows[$key]['companies'][$code] ?? 0) + $cents;
                $rows[$key]['balance_cents'] += $cents;
            }
        }

        if (! $includeZero) {
            $rows = array_filter($rows, fn (array $row) => $row['balance_cents'] !== 0 || array_filter($row['companies']) !== []);
        }

        ksort($rows, SORT_NATURAL);

        /** @var array<string, array<string, mixed>> $rows */
        $data = array_values(array_map(function (array $row) use ($perCompany): array {
            $row['companies'] = $perCompany->keys()
                ->mapWithKeys(fn (string $code) => [$code => Money::fromCents($row['companies'][$code] ?? 0)])
                ->all();

            $row['balance'] = Money::fromCents($row['balance_cents']);
            unset($row['balance_cents']);

            return $row;
        }, $rows));

        return [
            'report' => $report,
            'companies' => $companies->map(fn (Company $company) => ['id' => (int) $company->getKey(), 'code' => $company->code, 'name' => $company->name])->values()->all(),
            'data' => $data,
            'totals' => [
                'companies' => $perCompany->map(fn (array $result) => $result['totals'])->all(),
                'group' => $this->sumTotals($perCompany->pluck('totals')),
            ],
            // Intercompany accounts left out of the group figures (debit-positive per company); a difference means the two sides do not agree.
            'eliminations' => [
                'rows' => array_values(array_map(fn (array $row): array => [
                    'account_code' => $row['account_code'],
                    'account_name' => $row['account_name'],
                    'companies' => $perCompany->keys()->mapWithKeys(fn (string $code) => [$code => Money::fromCents($row['companies'][$code] ?? 0)])->all(),
                    'balance' => Money::fromCents($row['balance_cents']),
                ], $eliminated)),
                'difference' => Money::fromCents($difference),
            ],
            'filters' => $filters,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{rows: Collection<int, \stdClass>, eliminated: Collection<int, \stdClass>, totals: array<string, string>}
     */
    private function companyReport(string $report, array $filters): array
    {
        // Intercompany accounts of this company: their balances are eliminated, not added to the group.
        $flagged = ChartOfAccount::query()->where('is_intercompany', true)->pluck('account_code')->all();
        $split = fn (Collection $rows): array => [$rows->reject(fn ($row) => in_array($row->account_code, $flagged, true))->values(), $rows->filter(fn ($row) => in_array($row->account_code, $flagged, true))->values()];
        $money = fn (array $totals): array => array_map(fn ($value) => Money::fromCents(Money::toCents($value)), $totals);

        if ($report === 'trial-balance') {
            $tb = app(TrialBalanceReport::class);
            [$rows, $eliminated] = $split($tb->rows($filters));

            return ['rows' => $rows, 'eliminated' => $eliminated, 'totals' => $money($tb->totals($rows))];
        }

        if ($report === 'balance-sheet') {
            $bs = app(BalanceSheetReport::class);
            [$rows, $eliminated] = $split($bs->rows($filters));

            return ['rows' => $rows, 'eliminated' => $eliminated, 'totals' => $money($bs->totals($filters, $rows))];
        }

        if ($report === 'cash-flow') {
            $cash = app(CashFlowReport::class);
            $rows = $cash->rows($filters)->groupBy(fn ($row) => $row->account_code.'|'.$row->account_name)->map(function (Collection $group): \stdClass {
                $row = new \stdClass;
                $row->account_code = $group->first()->account_code;
                $row->account_name = $group->first()->account_name;
                $row->account_type = 'Cash and bank';
                $row->normal_balance = 'debit';
                $row->balance = Money::fromCents($group->sum(fn ($line) => Money::toCents((string) $line->cash_in) - Money::toCents((string) $line->cash_out)));

                return $row;
            })->values();

            return ['rows' => $rows, 'eliminated' => collect(), 'totals' => $money($cash->totals($filters))];
        }

        [$rows, $eliminated] = $split(app(IncomeStatementReport::class)->rows($filters));
        $revenue = $rows->where('type_code', 'INCOME')->sum(fn ($row) => Money::toCents((string) $row->total_credits) - Money::toCents((string) $row->total_debits));
        $expenses = $rows->where('type_code', '!=', 'INCOME')->sum(fn ($row) => Money::toCents((string) $row->total_debits) - Money::toCents((string) $row->total_credits));

        return ['rows' => $rows, 'eliminated' => $eliminated, 'totals' => [
            'revenue' => Money::fromCents($revenue),
            'expenses' => Money::fromCents($expenses),
            'net_income' => Money::fromCents($revenue - $expenses),
        ]];
    }

    /** The balance of a row as debit minus credit, in cents. */
    private function signed(\stdClass $row): int
    {
        if (isset($row->total_debits, $row->total_credits)) {
            return Money::toCents((string) $row->total_debits) - Money::toCents((string) $row->total_credits);
        }

        return Money::toCents((string) $row->balance) * ($row->normal_balance === 'credit' ? -1 : 1);
    }

    /**
     * @param  Collection<int, array<string, string>>  $totals
     * @return array<string, string>
     */
    private function sumTotals(Collection $totals): array
    {
        $sum = [];

        foreach ($totals as $companyTotals) {
            foreach ($companyTotals as $key => $value) {
                $sum[$key] = ($sum[$key] ?? 0) + Money::toCents($value);
            }
        }

        return array_map(fn (int $cents) => Money::fromCents($cents), $sum);
    }
}
