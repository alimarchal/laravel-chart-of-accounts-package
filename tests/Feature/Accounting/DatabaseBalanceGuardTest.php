<?php

use Alimarchal\LaravelChartOfAccounts\Database\Seeders\AccountingDatabaseSeeder;
use Alimarchal\LaravelChartOfAccounts\Models\JournalEntry;
use Alimarchal\LaravelChartOfAccounts\Services\JournalEntryService;
use Alimarchal\LaravelChartOfAccounts\Tests\Fixtures\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->seed(AccountingDatabaseSeeder::class);
    $this->actingAs(tap(User::factory()->create(), fn ($user) => $user->assignRole('super-admin')));
    $this->draft = fn (array $lines) => app(JournalEntryService::class)->create([
        'entry_date' => now()->toDateString(),
        'lines' => collect($lines)->map(fn (array $line, int $i) => ['chart_of_account_id' => account($line[0])->id, 'debit' => $line[1], 'credit' => $line[2]])->all(),
    ]);
    // The write of someone who bypasses the application: the entry's status straight to "posted".
    $this->forcePost = fn (JournalEntry $entry) => savepoint(fn () => DB::table('accounting_journal_entries')->where('id', $entry->id)->update(['status' => 'posted']));
});

it('refuses, in the database, to post an entry whose debits and credits differ, or that has fewer than two lines', function (): void {
    $unbalanced = ($this->draft)([['1101', 100, 0], ['4101', 0, 90]]);
    $single = ($this->draft)([['1101', 100, 0]]);

    expect(fn () => ($this->forcePost)($unbalanced))->toThrow(QueryException::class, 'debits equal its credits')
        ->and(fn () => ($this->forcePost)($single))->toThrow(QueryException::class, 'debits equal its credits')
        ->and($unbalanced->refresh()->status)->toBe('draft')->and($single->refresh()->status)->toBe('draft');
});

it('refuses, in the database, an entry that balances in its currency but not in the base currency', function (): void {
    $entry = ($this->draft)([['1101', 100, 0], ['4101', 0, 100]]);
    // The base amounts are written when the entry is posted; a stale or hand-edited pair that does not balance is caught too.
    DB::table('accounting_journal_entry_lines')->where('journal_entry_id', $entry->id)->where('debit', '>', 0)->update(['base_debit' => 100]);
    DB::table('accounting_journal_entry_lines')->where('journal_entry_id', $entry->id)->where('credit', '>', 0)->update(['base_credit' => 99]);

    expect(fn () => ($this->forcePost)($entry))->toThrow(QueryException::class, 'debits equal its credits');

    // Balanced in both: the same write goes through.
    DB::table('accounting_journal_entry_lines')->where('journal_entry_id', $entry->id)->where('credit', '>', 0)->update(['base_credit' => 100]);
    ($this->forcePost)($entry);
    expect($entry->refresh()->status)->toBe('posted');
});

it('refuses, in the database, a line that is not exactly one side greater than zero', function (): void {
    $entry = ($this->draft)([['1101', 100, 0], ['4101', 0, 100]]);
    $line = fn (string $debit, string $credit) => fn () => savepoint(fn () => $entry->lines()->create([
        'line_no' => 9, 'chart_of_account_id' => account('1101')->id, 'debit' => $debit, 'credit' => $credit,
    ]));

    // PostgreSQL words it as its CHECK constraint, the other engines with the trigger's message.
    $refused = function (callable $write): bool {
        try {
            $write();
        } catch (QueryException $exception) {
            return str_contains($exception->getMessage(), 'either a debit or a credit') || str_contains($exception->getMessage(), 'acct_lines_debit_credit_chk');
        }

        return false;
    };

    foreach ([['10', '10'], ['0', '0'], ['-5', '0'], ['0', '-5']] as [$debit, $credit]) {
        expect($refused($line($debit, $credit)))->toBeTrue("a line of {$debit} / {$credit} was accepted");
    }

    // An update to a bad shape is refused too, a good one is not.
    $existing = $entry->lines()->where('debit', '>', 0)->firstOrFail();
    expect($refused(fn () => savepoint(fn () => DB::table('accounting_journal_entry_lines')->where('id', $existing->id)->update(['credit' => 5]))))->toBeTrue();
    DB::table('accounting_journal_entry_lines')->where('id', $existing->id)->update(['debit' => 120]);
    expect((float) $existing->refresh()->debit)->toBe(120.0);
});

it('still posts balanced entries through the application, with rounding between currencies', function (): void {
    expect(journal(['1101' => 100.10, '4101' => -100.10])->status)->toBe('posted')
        ->and(journal(['1101' => 0.1, '1103' => 0.2, '4101' => -0.3])->status)->toBe('posted');
});
