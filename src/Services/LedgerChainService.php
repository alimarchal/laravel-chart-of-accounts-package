<?php

namespace Alimarchal\LaravelChartOfAccounts\Services;

use Alimarchal\LaravelChartOfAccounts\Models\JournalEntry;
use Alimarchal\LaravelChartOfAccounts\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A tamper-evident hash chain over the posted entries of a company. Every entry is sealed when it is posted: its hash covers the
 * hash of the entry before it and everything about the entry that can never change afterwards (header and lines, as the immutability
 * triggers define it; the reversal bookkeeping is left out). Someone who edits a row behind the application's back, drops a trigger or
 * removes an entry breaks the chain from that entry on, and `accounting:verify-ledger` names it. The chain proves nothing about the
 * tail on its own: note the head hash somewhere outside the database to detect the removal of the newest entries.
 * Entries posted before the chain was introduced are not in it.
 */
class LedgerChainService
{
    public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    private static ?bool $available = null;

    public function available(): bool
    {
        return self::$available ??= Schema::hasColumn('accounting_journal_entries', 'chain_seq');
    }

    public static function flush(): void
    {
        self::$available = null;
    }

    /**
     * Chain a just-posted entry behind the company's newest one. Call inside the posting transaction: the company row is locked so
     * two postings cannot take the same place.
     */
    public function seal(JournalEntry $entry): void
    {
        if (! $this->available()) {
            return;
        }

        DB::table('accounting_companies')->where('id', $entry->company_id)->lockForUpdate()->value('id');
        $tip = DB::table('accounting_journal_entries')->where('company_id', $entry->company_id)->whereNotNull('chain_seq')->orderByDesc('chain_seq')->first(['chain_seq', 'entry_hash']);
        $previous = $tip->entry_hash ?? self::GENESIS;

        DB::table('accounting_journal_entries')->where('id', $entry->id)->update([
            'chain_seq' => ($tip->chain_seq ?? 0) + 1,
            'previous_hash' => $previous,
            'entry_hash' => $this->hash((int) $entry->id, $previous),
        ]);
    }

    /**
     * Check the whole chain of a company.
     *
     * @return array{checked: int, head: string|null, unchained: int, problems: list<string>}
     */
    public function verify(int $companyId): array
    {
        $problems = [];
        $checked = 0;
        $previousHash = self::GENESIS;
        $expectedSeq = null;
        $firstId = null;

        $entries = DB::table('accounting_journal_entries')->where('company_id', $companyId)->whereNotNull('chain_seq')->orderBy('chain_seq')
            ->get(['id', 'voucher_number', 'chain_seq', 'previous_hash', 'entry_hash']);

        foreach ($entries as $row) {
            $label = ($row->voucher_number ?? '#'.$row->id).' (chain '.$row->chain_seq.')';
            $firstId ??= (int) $row->id;

            if ($expectedSeq !== null && (int) $row->chain_seq !== $expectedSeq) {
                $problems[] = 'Missing entries between chain '.($expectedSeq - 1).' and '.$label.'.';
            }

            if ($row->previous_hash !== $previousHash) {
                $problems[] = $label.' is not linked to the entry before it.';
            }

            if (! hash_equals((string) $row->entry_hash, $this->hash((int) $row->id, (string) $row->previous_hash))) {
                $problems[] = $label.' has been changed since it was posted.';
            }

            $previousHash = (string) $row->entry_hash;
            $expectedSeq = (int) $row->chain_seq + 1;
            $checked++;
        }

        $unchained = 0;

        if ($firstId !== null) {
            $loose = DB::table('accounting_journal_entries')->where('company_id', $companyId)->where('status', 'posted')->whereNull('chain_seq')->where('id', '>', $firstId)->pluck('id');
            $unchained = $loose->count();

            foreach ($loose as $id) {
                $problems[] = 'Posted entry #'.$id.' was posted after the chain started but is not in it.';
            }
        }

        $earlier = DB::table('accounting_journal_entries')->where('company_id', $companyId)->where('status', 'posted')->whereNull('chain_seq')->count() - $unchained;

        return ['checked' => $checked, 'head' => $checked > 0 ? $previousHash : null, 'unchained' => max(0, $earlier), 'problems' => $problems];
    }

    /**
     * The hash of an entry as it stands in the database now, chained to the hash before it.
     */
    private function hash(int $entryId, string $previous): string
    {
        $entry = DB::table('accounting_journal_entries')->where('id', $entryId)->first();
        $lines = DB::table('accounting_journal_entry_lines')->where('journal_entry_id', $entryId)->orderBy('line_no')->orderBy('id')->get();
        $text = fn (mixed $value): string => $value === null ? '' : (string) $value;
        $day = fn (mixed $value): string => $value === null ? '' : substr((string) $value, 0, 10);
        $cents = fn (mixed $value): string => (string) Money::toCents($text($value) === '' ? '0' : $text($value));
        $rate = function (mixed $value) use ($text): string {
            $value = $text($value);

            return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
        };

        $payload = [
            $entry->company_id, $text($entry->voucher_type_id), $text($entry->voucher_number), $text($entry->branch_id), $day($entry->entry_date),
            $text($entry->currency_id), $rate($entry->fx_rate_to_base), $text($entry->reference), $text($entry->description),
            $text($entry->source_document_type ?? null), $text($entry->source_document_number ?? null), $day($entry->source_document_date ?? null),
            $text($entry->origin_module ?? null), $text($entry->accounting_period_id),
            $lines->map(fn ($line) => [
                $line->line_no, $line->chart_of_account_id, $text($line->cost_center_id), $text($line->description),
                $cents($line->debit), $cents($line->credit), $cents($line->base_debit), $cents($line->base_credit),
                $text($line->tax_code_id ?? null), $text($line->tax_role ?? null), $rate($line->tax_rate ?? null),
            ])->all(),
        ];

        return hash('sha256', $previous.'|'.json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
