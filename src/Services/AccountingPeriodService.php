<?php

namespace Alimarchal\LaravelChartOfAccounts\Services;

use Alimarchal\LaravelChartOfAccounts\Actions\CloseAccountingPeriodAction;
use Alimarchal\LaravelChartOfAccounts\Actions\ReopenAccountingPeriodAction;
use Alimarchal\LaravelChartOfAccounts\Exceptions\AccountingException;
use Alimarchal\LaravelChartOfAccounts\Models\AccountingPeriod;
use Alimarchal\LaravelChartOfAccounts\Models\JournalEntry;
use Alimarchal\LaravelChartOfAccounts\Support\BranchScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Create / update / delete accounting periods with integrity rules:
 *  - periods may not overlap;
 *  - dates of a period that already contains journal entries cannot change;
 *  - status changes go through the close / reopen actions and need periods.close / periods.reopen;
 *  - periods that contain journal entries cannot be deleted.
 */
class AccountingPeriodService
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'status' => ['sometimes', Rule::in(['open', 'closed', 'archived'])],
            'reason' => ['nullable', 'string', 'max:500'],   // why a closed period is reopened (required then)
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): AccountingPeriod
    {
        return DB::transaction(function () use ($data): AccountingPeriod {
            $this->assertNoOverlap($data['start_date'], $data['end_date']);

            if (($data['status'] ?? 'open') !== 'open') {
                throw new AccountingException('New accounting periods must be created as open. Close them via the close action.');
            }

            $data['status'] = 'open';
            unset($data['reason']);

            return AccountingPeriod::query()->create($data);
        });
    }

    /**
     * Twelve monthly periods for the fiscal year starting at $start (month-end closing works per
     * month; year-end close runs on the last one). Refused if any month overlaps an existing period.
     *
     * @return Collection<int, AccountingPeriod>
     */
    public function generateMonthly(Carbon|string $start): Collection
    {
        $first = Carbon::parse($start)->startOfMonth();
        $last = $first->copy()->addYear()->subDay();

        return DB::transaction(function () use ($first, $last): Collection {
            $this->assertNoOverlap($first->toDateString(), $last->toDateString());

            return collect(range(0, 11))->map(function (int $offset) use ($first): AccountingPeriod {
                $month = $first->copy()->addMonthsNoOverflow($offset);

                return AccountingPeriod::query()->create([
                    'name' => $month->format('F Y'),
                    'start_date' => $month->toDateString(),
                    'end_date' => $month->copy()->endOfMonth()->toDateString(),
                    'status' => 'open',
                ]);
            });
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(AccountingPeriod $period, array $data): AccountingPeriod
    {
        return DB::transaction(function () use ($period, $data): AccountingPeriod {
            $period = AccountingPeriod::query()->lockForUpdate()->findOrFail($period->id);
            $status = $data['status'] ?? $period->status;
            $reason = $data['reason'] ?? null;
            unset($data['status'], $data['reason']);

            $datesChanged = ! Carbon::parse($data['start_date'])->isSameDay($period->start_date)
                || ! Carbon::parse($data['end_date'])->isSameDay($period->end_date);

            if ($datesChanged) {
                if ($this->hasJournalEntries($period)) {
                    throw new AccountingException('The dates of a period that contains journal entries cannot be changed.');
                }

                $this->assertNoOverlap($data['start_date'], $data['end_date'], $period->id);
            }

            $period->update($data);

            return $this->transition($period->refresh(), $status, $reason);
        });
    }

    public function delete(AccountingPeriod $period): void
    {
        if ($this->hasJournalEntries($period)) {
            throw new AccountingException('Accounting periods that contain journal entries cannot be deleted.');
        }

        if ($period->status !== 'open') {
            throw new AccountingException('Only open accounting periods can be deleted.');
        }

        $period->delete();
    }

    private function transition(AccountingPeriod $period, string $status, ?string $reason = null): AccountingPeriod
    {
        if ($status === $period->status) {
            return $period;
        }

        if ($period->status === 'open' && $status === 'closed') {
            $this->authorize('periods.close');

            return app(CloseAccountingPeriodAction::class)->execute($period);
        }

        if ($period->status === 'closed' && $status === 'open') {
            $this->authorize('periods.reopen');

            if (trim((string) $reason) === '') {
                throw new AccountingException('A reason is required to reopen a closed period.');
            }

            return app(ReopenAccountingPeriodAction::class)->execute($period, $reason);
        }

        if ($period->status === 'closed' && $status === 'archived') {
            $this->authorize('periods.close');
            $period->forceFill(['status' => 'archived'])->save();

            return $period->refresh();
        }

        throw new AccountingException("An accounting period cannot move from {$period->status} to {$status}.");
    }

    private function authorize(string $ability): void
    {
        $user = Auth::user();

        abort_if($user !== null && ! $user->can($ability), 403, "Changing the period status requires the {$ability} permission.");
    }

    private function assertNoOverlap(string $start, string $end, ?int $ignoreId = null): void
    {
        $overlap = AccountingPeriod::query()
            ->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId))
            ->whereDate('start_date', '<=', Carbon::parse($end)->toDateString())
            ->whereDate('end_date', '>=', Carbon::parse($start)->toDateString())
            ->first();

        if ($overlap) {
            throw new AccountingException("The period overlaps with \"{$overlap->name}\" ({$overlap->start_date->toDateString()} – {$overlap->end_date->toDateString()}).");
        }
    }

    private function hasJournalEntries(AccountingPeriod $period): bool
    {
        return JournalEntry::query()->withoutGlobalScope(BranchScope::class)
            ->where(function ($query) use ($period): void {
                $query->where('accounting_period_id', $period->id)
                    ->orWhere(fn ($q) => $q
                        ->whereDate('entry_date', '>=', $period->start_date)
                        ->whereDate('entry_date', '<=', $period->end_date));
            })
            ->exists();
    }
}
