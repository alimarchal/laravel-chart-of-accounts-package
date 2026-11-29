<?php

use Alimarchal\LaravelChartOfAccounts\Database\Seeders\AccountingDatabaseSeeder;
use Alimarchal\LaravelChartOfAccounts\Exceptions\AccountingException;
use Alimarchal\LaravelChartOfAccounts\Models\AccountingPeriod;
use Alimarchal\LaravelChartOfAccounts\Models\JournalEntry;
use Alimarchal\LaravelChartOfAccounts\Services\JournalEntryService;
use Alimarchal\LaravelChartOfAccounts\Tests\Fixtures\User;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    $this->seed(AccountingDatabaseSeeder::class);
    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');
    $this->actingAs($this->admin);
    $this->start = AccountingPeriod::query()->orderBy('start_date')->firstOrFail()->start_date->copy()->startOfMonth();
    $this->accrue = fn (array $extra = []) => app(JournalEntryService::class)->create([
        'entry_date' => $this->start->copy()->endOfMonth()->toDateString(),
        'auto_post' => true,
        'lines' => [['chart_of_account_id' => account('5104')->id, 'debit' => 250, 'credit' => 0], ['chart_of_account_id' => account('2101')->id, 'debit' => 0, 'credit' => 250]],
        ...$extra,
    ]);
});

it('reverses an accrual on its auto-reverse date, dated that day, and not before', function (): void {
    $next = $this->start->copy()->addMonth()->startOfMonth()->toDateString();
    $accrual = ($this->accrue)(['auto_reverse_on' => $next]);
    $plain = ($this->accrue)();

    expect($accrual->auto_reverse_on->toDateString())->toBe($next);

    // Not due yet: the day before, nothing happens.
    $this->artisan('accounting:run-auto-reversals', ['--date' => $this->start->copy()->endOfMonth()->toDateString()])->expectsOutput('No accruals are due to reverse.')->assertSuccessful();
    expect($accrual->refresh()->reversed_by_entry_id)->toBeNull();

    $this->artisan('accounting:run-auto-reversals', ['--date' => $next])->assertSuccessful();
    $reversal = JournalEntry::query()->findOrFail($accrual->refresh()->reversed_by_entry_id);
    expect($reversal->reverses_entry_id)->toBe($accrual->id)->and($reversal->entry_date->toDateString())->toBe($next)->and($reversal->status)->toBe('posted')
        ->and($plain->refresh()->reversed_by_entry_id)->toBeNull();

    // A second run finds nothing more.
    $this->artisan('accounting:run-auto-reversals', ['--date' => $next])->expectsOutput('No accruals are due to reverse.')->assertSuccessful();
});

it('refuses an auto-reverse date that is not after the entry, and for entries a module owns, and takes it over the API', function (): void {
    $date = $this->start->copy()->endOfMonth()->toDateString();

    expect(fn () => ($this->accrue)(['auto_reverse_on' => $date]))->toThrow(AccountingException::class, 'after the entry date')
        ->and(fn () => ($this->accrue)(['auto_reverse_on' => $this->start->copy()->addMonth()->toDateString(), 'origin_module' => 'receivables']))->toThrow(AccountingException::class, 'manual journal entry');

    Sanctum::actingAs($this->admin);
    $payload = ['entry_date' => $date, 'lines' => [['chart_of_account_id' => account('5104')->id, 'debit' => 10, 'credit' => 0], ['chart_of_account_id' => account('2101')->id, 'debit' => 0, 'credit' => 10]]];
    $this->postJson('/api/v1/accounting/journal-entries', [...$payload, 'auto_reverse_on' => $date])->assertUnprocessable()->assertJsonValidationErrors('auto_reverse_on');
    $this->postJson('/api/v1/accounting/journal-entries', [...$payload, 'auto_reverse_on' => $this->start->copy()->addMonth()->toDateString()])
        ->assertCreated()->assertJsonPath('data.auto_reverse_on', $this->start->copy()->addMonth()->toDateString());
});
