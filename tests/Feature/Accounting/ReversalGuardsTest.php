<?php

use Alimarchal\LaravelChartOfAccounts\Actions\CloseFiscalYearAction;
use Alimarchal\LaravelChartOfAccounts\Actions\ReopenAccountingPeriodAction;
use Alimarchal\LaravelChartOfAccounts\Actions\ReverseJournalEntryAction;
use Alimarchal\LaravelChartOfAccounts\Database\Seeders\AccountingDatabaseSeeder;
use Alimarchal\LaravelChartOfAccounts\Models\AccountingPeriod;
use Alimarchal\LaravelChartOfAccounts\Models\ChartOfAccount;
use Alimarchal\LaravelChartOfAccounts\Models\Currency;
use Alimarchal\LaravelChartOfAccounts\Models\VoucherType;
use Alimarchal\LaravelChartOfAccounts\Services\JournalEntryService;
use Alimarchal\LaravelChartOfAccounts\Tests\Fixtures\User;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    $this->seed(AccountingDatabaseSeeder::class);

    $user = User::factory()->create();
    $user->assignRole('super-admin');
    Sanctum::actingAs($user);
});

it('refuses to reverse a closing entry or an entry a module owns from the generic reverse endpoint', function (): void {
    $period = AccountingPeriod::query()->where('status', 'open')->firstOrFail();
    $date = $period->start_date->toDateString();

    journal(['1101' => 500, '4101' => -500], $date);
    $owned = app(JournalEntryService::class)->create([
        'entry_date' => $date,
        'origin_module' => 'receivables',
        'auto_post' => true,
        'lines' => [
            ['chart_of_account_id' => account('1101')->id, 'debit' => 10, 'credit' => 0],
            ['chart_of_account_id' => account('4101')->id, 'debit' => 0, 'credit' => 10],
        ],
    ]);

    // A plain manual entry can still be reversed.
    $manual = journal(['1101' => 5, '4101' => -5], $date);
    $this->postJson("/api/v1/accounting/journal-entries/{$manual->id}/reverse")->assertSuccessful();

    $closing = app(CloseFiscalYearAction::class)->execute($period)->closingJournalEntry;

    foreach ([[$closing, 'year-end closing entry'], [$owned, 'receivables module']] as [$entry, $reason]) {
        expect($this->postJson("/api/v1/accounting/journal-entries/{$entry->id}/reverse")->assertUnprocessable()->json('message'))->toContain($reason);
        expect($entry->refresh()->reversed_by_entry_id)->toBeNull();
    }
});

it('reopens a year whose closing entry touched a foreign-currency income account', function (): void {
    $period = AccountingPeriod::query()->where('status', 'open')->firstOrFail();
    $usd = Currency::query()->where('code', 'USD')->firstOrFail();
    ChartOfAccount::query()->where('account_code', '4101')->update(['currency_id' => $usd->id]);

    app(JournalEntryService::class)->create([
        'entry_date' => $period->start_date->toDateString(),
        'currency_id' => $usd->id,
        'fx_rate_to_base' => '280',
        'auto_post' => true,
        'lines' => [
            ['chart_of_account_id' => account('1103')->id, 'debit' => '100.00', 'credit' => 0],
            ['chart_of_account_id' => account('4101')->id, 'debit' => 0, 'credit' => '100.00'],
        ],
    ]);

    app(CloseFiscalYearAction::class)->execute($period);
    $reopened = app(ReopenAccountingPeriodAction::class)->execute($period->refresh(), 'Late invoice');

    expect($reopened->status)->toBe('open');
});

it('reverses an entry whose voucher type has been deactivated since', function (): void {
    $entry = journal(['1101' => 100, '4101' => -100]);
    VoucherType::query()->update(['is_active' => false]);

    $reversal = app(ReverseJournalEntryAction::class)->execute($entry->refresh());

    expect($reversal->status)->toBe('posted')->and($reversal->reverses_entry_id)->toBe($entry->id);
});
