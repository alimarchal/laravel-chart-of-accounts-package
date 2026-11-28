<?php

use Alimarchal\LaravelChartOfAccounts\Database\Seeders\AccountingDatabaseSeeder;
use Alimarchal\LaravelChartOfAccounts\Exceptions\AccountingException;
use Alimarchal\LaravelChartOfAccounts\Models\AccountingPeriod;
use Alimarchal\LaravelChartOfAccounts\Models\Currency;
use Alimarchal\LaravelChartOfAccounts\Services\ChartOfAccountService;
use Alimarchal\LaravelChartOfAccounts\Services\PartyDocumentService;
use Alimarchal\LaravelChartOfAccounts\Services\PartyService;
use Alimarchal\LaravelChartOfAccounts\Tests\Fixtures\User;

beforeEach(function (): void {
    $this->seed(AccountingDatabaseSeeder::class);
    $this->actingAs(tap(User::factory()->create(), fn ($user) => $user->assignRole('super-admin')));
});

it('locks the receivable account of a party once it has documents', function (): void {
    account('1103')->forceFill(['control_type' => 'receivables'])->save();
    $start = AccountingPeriod::query()->orderBy('start_date')->firstOrFail()->start_date->copy()->startOfMonth();
    $parties = app(PartyService::class);
    $base = ['type' => 'customer', 'code' => 'C001', 'name' => 'Parent', 'payment_terms_days' => 30, 'receivable_account_id' => account('1103')->id];
    $customer = $parties->create($parties->validate($base));

    // Free to change while the party has no history.
    $moved = $parties->update($customer, [...$base, 'receivable_account_id' => account('1104')->id]);
    expect($moved->receivable_account_id)->toBe(account('1104')->id);

    account('1104')->forceFill(['control_type' => 'receivables'])->save();
    $docs = app(PartyDocumentService::class);
    $docs->post($docs->create($docs->validate(['party_id' => $customer->id, 'kind' => 'invoice', 'issue_date' => $start->toDateString(), 'lines' => [['chart_of_account_id' => account('4101')->id, 'quantity' => 1, 'unit_price' => 500]]])));

    expect(fn () => $parties->update($customer->refresh(), [...$base, 'receivable_account_id' => account('1103')->id]))->toThrow(AccountingException::class, 'cannot change');

    // Other fields still change, and so does re-sending the same account.
    expect($parties->update($customer->refresh(), [...$base, 'receivable_account_id' => account('1104')->id, 'name' => 'Renamed'])->name)->toBe('Renamed');
});

it('locks the currency of an account once it has journal lines', function (): void {
    $usd = Currency::query()->where('code', 'USD')->firstOrFail();
    $cash = account('1101');
    $payload = ['parent_id' => $cash->parent_id, 'account_type_id' => $cash->account_type_id, 'currency_id' => $cash->currency_id, 'account_code' => $cash->account_code, 'account_name' => $cash->account_name, 'normal_balance' => $cash->normal_balance];

    // Free while unused.
    $unused = account('1102');
    $changed = app(ChartOfAccountService::class)->update($unused, [...$payload, 'parent_id' => $unused->parent_id, 'account_code' => $unused->account_code, 'account_name' => $unused->account_name, 'currency_id' => $usd->id]);
    expect($changed->currency_id)->toBe($usd->id);

    journal(['1101' => 100, '4101' => -100]);
    expect(fn () => app(ChartOfAccountService::class)->update($cash, [...$payload, 'currency_id' => $usd->id]))->toThrow(AccountingException::class, 'currency');
});
