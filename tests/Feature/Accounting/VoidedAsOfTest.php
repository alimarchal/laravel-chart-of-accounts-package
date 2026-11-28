<?php

use Alimarchal\LaravelChartOfAccounts\Database\Seeders\AccountingDatabaseSeeder;
use Alimarchal\LaravelChartOfAccounts\Models\AccountingPeriod;
use Alimarchal\LaravelChartOfAccounts\Services\PartyDocumentService;
use Alimarchal\LaravelChartOfAccounts\Services\PartyLedgerService;
use Alimarchal\LaravelChartOfAccounts\Services\PartyPaymentService;
use Alimarchal\LaravelChartOfAccounts\Services\PartyService;
use Alimarchal\LaravelChartOfAccounts\Tests\Fixtures\User;

beforeEach(function (): void {
    $this->seed(AccountingDatabaseSeeder::class);
    $this->actingAs(tap(User::factory()->create(), fn ($user) => $user->assignRole('super-admin')));
    account('1103')->forceFill(['control_type' => 'receivables'])->save();
});

it('keeps a voided invoice and receipt in the sub-ledger for dates before they were voided, so it still agrees with the general ledger', function (): void {
    $start = AccountingPeriod::query()->orderBy('start_date')->firstOrFail()->start_date->copy()->startOfMonth()->toDateString();
    $parties = app(PartyService::class);
    $customer = $parties->create($parties->validate(['type' => 'customer', 'code' => 'C001', 'name' => 'Parent', 'payment_terms_days' => 30]));
    $docs = app(PartyDocumentService::class);
    $invoice = $docs->post($docs->create($docs->validate(['party_id' => $customer->id, 'kind' => 'invoice', 'issue_date' => $start, 'lines' => [['chart_of_account_id' => account('4101')->id, 'quantity' => 1, 'unit_price' => 500]]])));
    $pay = app(PartyPaymentService::class);
    $receipt = $pay->create($pay->validate(['party_id' => $customer->id, 'kind' => 'receipt', 'payment_date' => $start, 'amount' => 200, 'account_id' => account('1101')->id]));

    $ledger = app(PartyLedgerService::class);
    $yesterday = now()->subDay()->toDateString();
    $today = now()->toDateString();
    expect($ledger->reconcile('receivable', $yesterday)['difference'])->toBe('0.00');

    $pay->void($receipt);
    $docs->void($invoice->refresh());

    // The general ledger still held both entries yesterday, so the sub-ledger must too; today they are both reversed.
    expect($ledger->reconcile('receivable', $yesterday)['difference'])->toBe('0.00')
        ->and($ledger->reconcile('receivable', $yesterday)['subledger'])->toBe('300.00')
        ->and($ledger->reconcile('receivable', $today)['subledger'])->toBe('0.00')
        ->and($ledger->reconcile('receivable', $today)['difference'])->toBe('0.00')
        ->and($ledger->openItems($customer, 'receivable', $yesterday)['balance'])->toBe('300.00')
        ->and($ledger->openItems($customer, 'receivable', $today)['balance'])->toBe('0.00')
        ->and($invoice->refresh()->voided_on->toDateString())->toBe($today);
});
