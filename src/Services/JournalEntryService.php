<?php

namespace Alimarchal\LaravelChartOfAccounts\Services;

use Alimarchal\LaravelChartOfAccounts\Actions\PostJournalEntryAction;
use Alimarchal\LaravelChartOfAccounts\Actions\ReverseJournalEntryAction;
use Alimarchal\LaravelChartOfAccounts\Exceptions\AccountingException;
use Alimarchal\LaravelChartOfAccounts\Exceptions\JournalEntryNotEditableException;
use Alimarchal\LaravelChartOfAccounts\Models\ChartOfAccount;
use Alimarchal\LaravelChartOfAccounts\Models\Currency;
use Alimarchal\LaravelChartOfAccounts\Models\JournalEntry;
use Alimarchal\LaravelChartOfAccounts\Support\CurrentBranch;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class JournalEntryService
{
    /**
     * @param  array{branch_id?: int|string|null, voucher_type_id?: int|null, origin_module?: string|null, is_closing_entry?: bool, closes_period_id?: int|null, auto_reverse_on?: string|null, entry_date: string, currency_id?: int|null, fx_rate_to_base?: int|float|string|null, reference?: string|null, source_document_type?: string|null, source_document_number?: string|null, source_document_date?: string|null, source?: Model|null, description?: string|null, lines: array<int, array<string, mixed>>, auto_post?: bool, system_generated?: bool, idempotency_key?: string|null, idempotency_hash?: string|null}  $data
     */
    public function create(array $data): JournalEntry
    {
        $data['lines'] = app(TaxService::class)->expand($data['lines'], (string) $data['entry_date']);
        $this->assertAccountsInCompany($data['lines']);

        // Three attempts, as posting: only the outermost transaction can be retried, so posting's own retry does not help here.
        return DB::transaction(function () use ($data): JournalEntry {
            [$currencyId, $rate] = $this->currencyAndRate($data);

            $journalEntry = JournalEntry::query()->create([
                'branch_id' => CurrentBranch::resolve(array_key_exists('branch_id', $data) ? $data['branch_id'] : CurrentBranch::defaultId()),
                'voucher_type_id' => $data['voucher_type_id'] ?? null,
                'origin_module' => $data['origin_module'] ?? null,
                'is_closing_entry' => (bool) ($data['is_closing_entry'] ?? false),
                'closes_period_id' => $data['closes_period_id'] ?? null,
                'auto_reverse_on' => $this->autoReverseOn($data),
                'entry_date' => $data['entry_date'],
                'currency_id' => $currencyId,
                'fx_rate_to_base' => $rate,
                'reference' => $data['reference'] ?? null,
                ...$this->sourceDocument($data),
                'description' => $data['description'] ?? null,
                'status' => 'draft',
                'idempotency_key' => $data['idempotency_key'] ?? null,
                'idempotency_hash' => $data['idempotency_hash'] ?? null,
            ]);

            $this->linkSource($journalEntry, $data['source'] ?? null);

            foreach (array_values($data['lines']) as $index => $line) {
                $journalEntry->lines()->create([
                    'line_no' => $index + 1,
                    'chart_of_account_id' => $line['chart_of_account_id'],
                    'cost_center_id' => $line['cost_center_id'] ?? null,
                    'debit' => $line['debit'] ?? 0,
                    'credit' => $line['credit'] ?? 0,
                    'description' => $line['description'] ?? null,
                    'tax_code_id' => $line['tax_code_id'] ?? null,
                    'tax_role' => $line['tax_role'] ?? null,
                    'tax_rate' => $line['tax_rate'] ?? null,
                ]);
            }

            if (($data['auto_post'] ?? false) === true) {
                app(PostJournalEntryAction::class)->execute($journalEntry, (bool) ($data['system_generated'] ?? false));
            }

            return $journalEntry->refresh()->load(['lines.account', 'currency', 'accountingPeriod', 'voucherType']);
        }, 3);
    }

    /**
     * @param  array{branch_id?: int|string|null, voucher_type_id?: int|null, auto_reverse_on?: string|null, entry_date: string, currency_id?: int|null, fx_rate_to_base?: int|float|string|null, reference?: string|null, source_document_type?: string|null, source_document_number?: string|null, source_document_date?: string|null, source?: Model|null, description?: string|null, lines: array<int, array<string, mixed>>, auto_post?: bool}  $data
     */
    public function updateDraft(JournalEntry $journalEntry, array $data): JournalEntry
    {
        if ($journalEntry->status !== 'draft') {
            throw new JournalEntryNotEditableException('Only draft journal entries can be edited.');
        }

        $data['lines'] = app(TaxService::class)->expand($data['lines'], (string) $data['entry_date']);
        $this->assertAccountsInCompany($data['lines']);

        return DB::transaction(function () use ($journalEntry, $data): JournalEntry {
            $journalEntry = JournalEntry::query()->lockForUpdate()->findOrFail($journalEntry->id);

            if ($journalEntry->status !== 'draft') {
                throw new JournalEntryNotEditableException('Only draft journal entries can be edited.');
            }

            [$currencyId, $rate] = $this->currencyAndRate($data, $journalEntry);

            // Changing a submitted or approved draft invalidates that approval.
            app(JournalApprovalService::class)->resetForEdit($journalEntry);

            $journalEntry->update([
                'branch_id' => array_key_exists('branch_id', $data) ? CurrentBranch::resolve($data['branch_id']) : $journalEntry->branch_id,
                'voucher_type_id' => array_key_exists('voucher_type_id', $data) ? $data['voucher_type_id'] : $journalEntry->voucher_type_id,
                'entry_date' => $data['entry_date'],
                'auto_reverse_on' => array_key_exists('auto_reverse_on', $data) ? $this->autoReverseOn($data) : $journalEntry->auto_reverse_on,
                'currency_id' => $currencyId,
                'fx_rate_to_base' => $rate,
                'reference' => $data['reference'] ?? null,
                ...$this->sourceDocument($data, $journalEntry),
                'description' => $data['description'] ?? null,
            ]);
            $journalEntry->forceFill(['edited_by' => Auth::id()])->save();

            $this->linkSource($journalEntry, $data['source'] ?? null);

            $incomingLines = array_values($data['lines']);
            $incomingIds = array_values(array_filter(array_column($incomingLines, 'id')));
            $existingIds = $journalEntry->lines()->pluck('id')->all();
            $foreignIds = array_diff($incomingIds, $existingIds);

            if ($foreignIds !== []) {
                throw new AccountingException('Line IDs '.implode(', ', $foreignIds).' do not belong to this journal entry.');
            }

            // Delete lines that are no longer in the payload
            $journalEntry->lines()->when(
                count($incomingIds) > 0,
                fn ($query) => $query->whereNotIn('id', $incomingIds),
            )->delete();

            foreach ($incomingLines as $index => $line) {
                $attributes = [
                    'line_no' => $index + 1,
                    'chart_of_account_id' => $line['chart_of_account_id'],
                    'cost_center_id' => $line['cost_center_id'] ?? null,
                    'debit' => $line['debit'] ?? 0,
                    'credit' => $line['credit'] ?? 0,
                    'description' => $line['description'] ?? null,
                    'tax_code_id' => $line['tax_code_id'] ?? null,
                    'tax_role' => $line['tax_role'] ?? null,
                    'tax_rate' => $line['tax_rate'] ?? null,
                ];

                if (! empty($line['id'])) {
                    $journalEntry->lines()->where('id', $line['id'])->update($attributes);
                } else {
                    $journalEntry->lines()->create($attributes);
                }
            }

            if (($data['auto_post'] ?? false) === true) {
                app(PostJournalEntryAction::class)->execute($journalEntry->refresh());
            }

            return $journalEntry->refresh()->load(['lines.account', 'lines.costCenter', 'currency', 'accountingPeriod', 'voucherType']);
        }, 3);
    }

    /**
     * Source document fields of the data; on update, fields the data leaves out stay as they are.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function sourceDocument(array $data, ?JournalEntry $existing = null): array
    {
        $fields = [];

        foreach (['source_document_type', 'source_document_number', 'source_document_date'] as $field) {
            if (array_key_exists($field, $data) || ! $existing) {
                $value = $data[$field] ?? null;
                $fields[$field] = is_string($value) && trim($value) === '' ? null : (is_string($value) ? trim($value) : $value);
            }
        }

        return $fields;
    }

    /**
     * Link the entry to the application model it records (an invoice, a bill, …).
     */
    private function linkSource(JournalEntry $entry, mixed $source): void
    {
        if ($source instanceof Model) {
            $entry->forceFill(['sourceable_type' => $source->getMorphClass(), 'sourceable_id' => $source->getKey()])->save();
        }
    }

    /**
     * Every line must use an account of the current company (the database rejects it too, with a
     * less helpful error).
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function assertAccountsInCompany(array $lines): void
    {
        $ids = array_values(array_unique(array_map('intval', array_column($lines, 'chart_of_account_id'))));
        $found = ChartOfAccount::query()->whereIn('id', $ids)->pluck('id')->all();
        $missing = array_diff($ids, $found);

        if ($missing !== []) {
            throw new AccountingException('Accounts '.implode(', ', $missing).' do not belong to the current company.');
        }
    }

    public function post(JournalEntry $journalEntry): JournalEntry
    {
        return app(PostJournalEntryAction::class)->execute($journalEntry);
    }

    /**
     * Reverse an entry on a user's request (the reverse actions of the screens and the API). Year-end closing entries and entries a
     * module owns (invoices, payments, stock, assets, payroll, tax, revaluation) are refused: reversing them here would leave the
     * document or the year open while the ledger shows zero. Those are undone from their owner (void, reopen the year), which uses reverse().
     */
    public function reverseManually(JournalEntry $journalEntry, ?string $description = null, DateTimeInterface|string|null $reversalDate = null): JournalEntry
    {
        if ($journalEntry->is_closing_entry) {
            throw new AccountingException('A year-end closing entry cannot be reversed here: reopen the fiscal year instead.');
        }

        if ($journalEntry->origin_module !== null) {
            throw new AccountingException("This entry belongs to the {$journalEntry->origin_module} module and cannot be reversed here: void or undo the document it came from.");
        }

        return $this->reverse($journalEntry, $description, $reversalDate);
    }

    /**
     * The day an accrual reverses by itself (the scheduler posts the reversal, like a recurring entry): after the entry's own date.
     *
     * @param  array<string, mixed>  $data
     */
    private function autoReverseOn(array $data): ?string
    {
        if (empty($data['auto_reverse_on'])) {
            return null;
        }

        $on = Carbon::parse($data['auto_reverse_on'])->toDateString();

        if ($on <= Carbon::parse($data['entry_date'])->toDateString()) {
            throw new AccountingException('The auto-reverse date must be after the entry date.');
        }

        if (! empty($data['is_closing_entry']) || ! empty($data['origin_module'])) {
            throw new AccountingException('Only a manual journal entry can reverse itself automatically.');
        }

        return $on;
    }

    /**
     * Post the reversal of every accrual whose auto-reverse date has come (dated on that day, so it falls in the period it was meant
     * for). One that cannot be reversed (closed period …) is reported and left for the next run; the others go on.
     *
     * @return list<array{entry: JournalEntry, status: string, error: string|null}>
     */
    public function runDueAutoReversals(?DateTimeInterface $asOf = null): array
    {
        $results = [];
        $due = JournalEntry::query()
            ->where('status', 'posted')
            ->whereNotNull('auto_reverse_on')
            ->whereDate('auto_reverse_on', '<=', Carbon::parse($asOf ?? now())->toDateString())
            ->whereNull('reversed_by_entry_id')
            ->whereNull('reverses_entry_id')
            ->orderBy('auto_reverse_on')->orderBy('id')
            ->get();

        foreach ($due as $entry) {
            try {
                $this->reverse($entry, 'Auto-reversal of '.($entry->voucher_number ?? 'journal entry #'.$entry->id), $entry->auto_reverse_on->toDateString());
                $results[] = ['entry' => $entry, 'status' => 'reversed', 'error' => null];
            } catch (AccountingException $exception) {
                $results[] = ['entry' => $entry, 'status' => 'failed', 'error' => $exception->getMessage()];
            }
        }

        return $results;
    }

    public function reverse(JournalEntry $journalEntry, ?string $description = null, DateTimeInterface|string|null $reversalDate = null): JournalEntry
    {
        return app(ReverseJournalEntryAction::class)->execute($journalEntry, $description, $reversalDate);
    }

    /**
     * The currency of an entry and the rate that converts it to the base currency. A rate that was sent is used as given; without one a
     * foreign-currency entry takes the rate recorded for its date (a draft being edited keeps its own rate while its currency is unchanged).
     * A foreign-currency entry is never silently booked at rate 1.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: int, 1: int|float|string}
     */
    private function currencyAndRate(array $data, ?JournalEntry $existing = null): array
    {
        $baseId = (int) Currency::query()->where('is_base', true)->value('id');
        $currencyId = (int) ($data['currency_id'] ?? $baseId);
        $given = $data['fx_rate_to_base'] ?? null;
        $given = $given === '' ? null : $given;

        if ($given !== null && (! is_numeric($given) || (float) $given <= 0)) {
            throw new AccountingException('The exchange rate must be greater than zero.');
        }

        if ($currencyId === $baseId) {
            if ($given !== null && (float) $given !== 1.0) {
                throw new AccountingException('An entry in the base currency always has an exchange rate of 1.');
            }

            return [$currencyId, 1];
        }

        if ($given !== null) {
            return [$currencyId, $given];
        }

        if ($existing !== null && (int) $existing->currency_id === $currencyId) {
            return [$currencyId, $existing->fx_rate_to_base];
        }

        $currency = Currency::query()->findOrFail($currencyId);

        return [$currencyId, app(FxRevaluationService::class)->rateOn($currency, (string) $data['entry_date'])];
    }
}
