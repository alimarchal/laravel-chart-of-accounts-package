<?php

use Alimarchal\LaravelChartOfAccounts\Database\Seeders\AccountingDatabaseSeeder;
use Alimarchal\LaravelChartOfAccounts\Models\JournalEntry;
use Alimarchal\LaravelChartOfAccounts\Services\JournalEntryService;
use Alimarchal\LaravelChartOfAccounts\Services\LedgerChainService;
use Alimarchal\LaravelChartOfAccounts\Tests\Fixtures\User;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->seed(AccountingDatabaseSeeder::class);
    $this->actingAs(tap(User::factory()->create(), fn ($user) => $user->assignRole('super-admin')));
});

it('chains every posted entry, reversals included, and the chain verifies', function (): void {
    $first = journal(['1101' => 100, '4101' => -100]);
    $second = journal(['5104' => 30, '1101' => -30]);
    $draft = journal(['1101' => 5, '4101' => -5], post: false);
    app(JournalEntryService::class)->reverse($second);

    $entries = JournalEntry::query()->whereNotNull('chain_seq')->orderBy('chain_seq')->get();
    expect($entries->pluck('chain_seq')->all())->toBe([1, 2, 3])
        ->and($entries[0]->previous_hash)->toBe(LedgerChainService::GENESIS)
        ->and($entries[1]->previous_hash)->toBe($entries[0]->entry_hash)
        ->and($entries[2]->previous_hash)->toBe($entries[1]->entry_hash)
        ->and($entries[2]->reverses_entry_id)->toBe($second->id)
        ->and($draft->refresh()->chain_seq)->toBeNull()
        ->and($entries->pluck('entry_hash')->unique())->toHaveCount(3);

    // Reversing marks the original, which is not part of what the hash covers.
    $this->artisan('accounting:verify-ledger')->expectsOutputToContain('3 entries chained')->assertSuccessful();
    expect($first->refresh()->entry_hash)->toBe($entries[0]->entry_hash);
});

it('reports an entry changed or removed behind the application\'s back', function (): void {
    $first = journal(['1101' => 100, '4101' => -100]);
    $second = journal(['5104' => 30, '1101' => -30]);
    journal(['1101' => 7, '4101' => -7]);

    // Someone with database access drops the guards, changes a line and puts the guards back.
    DB::statement('DROP TRIGGER acct_lines_posted_guard_update');
    DB::table('accounting_journal_entry_lines')->where('journal_entry_id', $second->id)->where('debit', '>', 0)->update(['debit' => 3, 'base_debit' => 3]);

    $this->artisan('accounting:verify-ledger')->expectsOutputToContain('has been changed since it was posted')->assertFailed();

    DB::table('accounting_journal_entry_lines')->where('journal_entry_id', $second->id)->where('base_debit', 3)->update(['debit' => 30, 'base_debit' => 30]);
    $this->artisan('accounting:verify-ledger')->assertSuccessful();

    // An entry removed from the middle leaves a gap.
    DB::statement('DROP TRIGGER acct_lines_posted_guard_delete');
    DB::statement('DROP TRIGGER acct_journals_posted_guard_delete');
    DB::table('accounting_journal_entry_lines')->where('journal_entry_id', $second->id)->delete();
    DB::table('accounting_journal_entries')->where('id', $second->id)->delete();

    $this->artisan('accounting:verify-ledger')->expectsOutputToContain('Missing entries')->assertFailed();
    expect($first->refresh()->chain_seq)->toBe(1);
})->skip(fn () => DB::connection()->getDriverName() !== 'sqlite', 'drops SQLite triggers');

it('locks the chain row of the company, never the company row every inserted entry refers to', function (): void {
    $entry = journal(['1101' => 100, '4101' => -100], post: false);
    $companyReads = [];
    DB::listen(function ($query) use (&$companyReads): void {
        if (preg_match('/from .?accounting_companies.? where .?id.? = .*for update/i', $query->sql)) {
            $companyReads[] = $query->sql;
        }
    });

    app(JournalEntryService::class)->post($entry);
    $second = journal(['1101' => 5, '4101' => -5]);

    // Two postings that each hold the foreign key lock on the company and then ask for it exclusively deadlock.
    $chain = DB::table('accounting_document_sequences')->where('key', 'ledger')->get();
    expect($companyReads)->toBe([])
        ->and($chain)->toHaveCount(1)
        ->and((int) $chain[0]->last_number)->toBe(2)
        ->and($chain[0]->head_hash)->toBe($second->refresh()->entry_hash);
});

it('continues a chain that started before the chain row existed', function (): void {
    $first = journal(['1101' => 100, '4101' => -100]);
    DB::table('accounting_document_sequences')->where('key', 'ledger')->delete();

    $second = journal(['1101' => 5, '4101' => -5]);

    expect($second->refresh()->previous_hash)->toBe($first->refresh()->entry_hash)->and((int) $second->chain_seq)->toBe(2);
    $this->artisan('accounting:verify-ledger')->assertSuccessful();
});
