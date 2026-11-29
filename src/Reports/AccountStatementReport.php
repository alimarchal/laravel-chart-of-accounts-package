<?php

namespace Alimarchal\LaravelChartOfAccounts\Reports;

use Alimarchal\LaravelChartOfAccounts\Models\ChartOfAccount;
use Alimarchal\LaravelChartOfAccounts\Support\CurrentBranch;
use Alimarchal\LaravelChartOfAccounts\Support\CurrentCompany;
use Alimarchal\LaravelChartOfAccounts\Support\Money;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

class AccountStatementReport
{
    /**
     * @param  array<string, mixed>  $filters
     */
    public function rows(array $filters = []): Collection
    {
        return $this->query($filters)->get();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function query(array $filters = []): Builder
    {
        return DB::table('vw_accounting_general_ledger')
            ->whereIn('company_id', CurrentCompany::ids())
            ->when(CurrentBranch::reportIds() !== null, fn ($query) => $query->whereIn('branch_id', CurrentBranch::reportIds()))
            ->where('status', 'posted')
            ->when($filters['account_id'] ?? null, fn ($query, int|string $accountId) => $query->where('account_id', $accountId))
            ->when($filters['account_code'] ?? null, fn ($query, string $accountCode) => $query->where('account_code', $accountCode))
            ->when($filters['date_from'] ?? null, fn ($query, string $date) => $query->where('entry_date', '>=', $date))
            ->when($filters['date_to'] ?? null, fn ($query, string $date) => $query->where('entry_date', '<', Carbon::parse($date)->addDay()->toDateString()))
            ->orderBy('entry_date')
            ->orderBy('journal_entry_id')
            ->orderBy('line_no');
    }

    /**
     * The statement as export rows: an opening balance row, every posted line with its running balance, a closing balance row (the
     * balances follow the account's normal side, as on the screen). Without a known account it is the plain ledger lines.
     *
     * @param  array<string, mixed>  $filters  account_id | account_code, date_from, date_to
     * @return Builder|LazyCollection<int, array<string, mixed>>
     */
    public function exportRows(array $filters = []): Builder|LazyCollection
    {
        $account = ChartOfAccount::query()
            ->when($filters['account_id'] ?? null, fn ($query, $id) => $query->whereKey($id), fn ($query) => $query->when($filters['account_code'] ?? null, fn ($inner, $code) => $inner->where('account_code', $code), fn ($inner) => $inner->whereRaw('1 = 0')))
            ->first();

        if ($account === null) {
            return $this->query($filters);
        }

        $from = $filters['date_from'] ?? null;
        $to = $filters['date_to'] ?? null;
        $sign = $account->normal_balance === 'credit' ? -1 : 1;

        return LazyCollection::make(function () use ($filters, $account, $from, $to, $sign) {
            $lines = $this->query([...$filters, 'account_id' => $account->id, 'account_code' => null]);
            $balance = $from ? Money::toCents($this->query(['account_id' => $account->id])->where('entry_date', '<', $from)->selectRaw('COALESCE(SUM(base_debit) - SUM(base_credit), 0) as net')->reorder()->value('net')) : 0;
            $row = fn (?string $date, string $description, ?string $debit, ?string $credit, int $running, array $more = []) => [
                'entry_date' => $date, 'reference' => $more['reference'] ?? null, 'description' => $description, 'cost_center' => $more['cost_center'] ?? null,
                'debit' => $debit, 'credit' => $credit, 'balance' => Money::fromCents($sign * $running),
            ];

            yield $row($from, 'Opening balance', null, null, $balance);

            foreach ($lines->cursor() as $line) {
                $balance += Money::toCents((string) $line->base_debit) - Money::toCents((string) $line->base_credit);

                yield $row(substr((string) $line->entry_date, 0, 10), (string) ($line->line_description ?: $line->journal_description), Money::fromCents(Money::toCents((string) $line->base_debit)), Money::fromCents(Money::toCents((string) $line->base_credit)), $balance, ['reference' => $line->reference, 'cost_center' => $line->cost_center_code]);
            }

            yield $row($to, 'Closing balance', null, null, $balance);
        });
    }

    /**
     * A paginated statement in the base currency: opening balance, every posted line with its running
     * balance, and closing balance. Balances follow the account's normal side (credit-normal accounts
     * show credits as positive).
     *
     * @return array{account: ChartOfAccount, opening_balance: string, entries: LengthAwarePaginator, totals: array{debit: string, credit: string, closing_balance: string}}
     */
    public function statement(ChartOfAccount $account, ?string $dateFrom = null, ?string $dateTo = null, int $perPage = 100): array
    {
        $sign = $account->normal_balance === 'credit' ? -1 : 1;
        $posted = fn () => DB::table('vw_accounting_general_ledger')->whereIn('company_id', CurrentCompany::ids())
            ->when(CurrentBranch::reportIds() !== null, fn ($query) => $query->whereIn('branch_id', CurrentBranch::reportIds()))->where('status', 'posted')->where('account_id', $account->id);

        $openingNet = $dateFrom
            ? Money::toCents($posted()->where('entry_date', '<', $dateFrom)->selectRaw('COALESCE(SUM(base_debit) - SUM(base_credit), 0) as net')->value('net'))
            : 0;

        $inRange = fn () => $posted()
            ->when($dateFrom, fn ($query, string $date) => $query->where('entry_date', '>=', $date))
            ->when($dateTo, fn ($query, string $date) => $query->where('entry_date', '<', Carbon::parse($date)->addDay()->toDateString()));

        $totals = $inRange()->selectRaw('COALESCE(SUM(base_debit), 0) as debit, COALESCE(SUM(base_credit), 0) as credit')->first();
        $debit = Money::toCents($totals->debit);
        $credit = Money::toCents($totals->credit);

        // The running total is a window function, so any page can be served without reading the earlier ones.
        $lines = $inRange()
            ->select('*')
            ->selectRaw('SUM(base_debit - base_credit) OVER (ORDER BY entry_date, journal_entry_id, line_no ROWS UNBOUNDED PRECEDING) as cumulative_net');

        $entries = DB::query()
            ->fromSub($lines, 'statement_lines')
            ->orderBy('entry_date')
            ->orderBy('journal_entry_id')
            ->orderBy('line_no')
            ->paginate($perPage)
            ->withQueryString()
            ->through(function (object $line) use ($sign, $openingNet): object {
                $line->running_balance = Money::fromCents($sign * ($openingNet + Money::toCents($line->cumulative_net)));
                unset($line->cumulative_net);

                return $line;
            });

        return [
            'account' => $account,
            'opening_balance' => Money::fromCents($sign * $openingNet),
            'entries' => $entries,
            'totals' => [
                'debit' => Money::fromCents($debit),
                'credit' => Money::fromCents($credit),
                'closing_balance' => Money::fromCents($sign * ($openingNet + $debit - $credit)),
            ],
        ];
    }
}
