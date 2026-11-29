<?php

use Alimarchal\LaravelChartOfAccounts\Database\Seeders\AccountingDatabaseSeeder;
use Alimarchal\LaravelChartOfAccounts\Exceptions\AccountingException;
use Alimarchal\LaravelChartOfAccounts\Models\AccountingPeriod;
use Alimarchal\LaravelChartOfAccounts\Models\JournalEntry;
use Alimarchal\LaravelChartOfAccounts\Services\PartyDocumentService;
use Alimarchal\LaravelChartOfAccounts\Services\PartyLedgerService;
use Alimarchal\LaravelChartOfAccounts\Services\PartyPaymentService;
use Alimarchal\LaravelChartOfAccounts\Services\PartyService;
use Alimarchal\LaravelChartOfAccounts\Tests\Fixtures\User;

beforeEach(function (): void {
    $this->seed(AccountingDatabaseSeeder::class);
    $this->actingAs(tap(User::factory()->create(), fn ($user) => $user->assignRole('super-admin')));
    account('1103')->forceFill(['control_type' => 'receivables'])->save();
    account('2101')->forceFill(['control_type' => 'payables'])->save();
    $this->day = AccountingPeriod::query()->orderBy('start_date')->firstOrFail()->start_date->copy()->startOfMonth()->addDays(2)->toDateString();
    $parties = app(PartyService::class);
    $this->customer = $parties->create($parties->validate(['type' => 'customer', 'code' => 'C001', 'name' => 'Parent', 'payment_terms_days' => 30]));
    $this->supplier = $parties->create($parties->validate(['type' => 'supplier', 'code' => 'S001', 'name' => 'Paper Mart', 'payment_terms_days' => 30]));
    $this->pay = app(PartyPaymentService::class);
    $this->ledger = app(PartyLedgerService::class);
    $this->money = fn ($party, string $kind, int $amount, array $extra = []) => $this->pay->create($this->pay->validate(['party_id' => $party->id, 'kind' => $kind, 'payment_date' => $this->day, 'amount' => $amount, 'account_id' => account('1101')->id, ...$extra]));
});

it('refunds an unapplied credit note and customer overpayment, and keeps the sub-ledger on the general ledger', function (): void {
    $docs = app(PartyDocumentService::class);
    $docs->post($docs->create($docs->validate(['party_id' => $this->customer->id, 'kind' => 'credit_note', 'issue_date' => $this->day, 'lines' => [['chart_of_account_id' => account('4101')->id, 'quantity' => 1, 'unit_price' => 200]]])));
    ($this->money)($this->customer, 'receipt', 1000);   // unapplied overpayment

    expect($this->ledger->openItems($this->customer, 'receivable', $this->day)['balance'])->toBe('-1200.00');

    $refund = ($this->money)($this->customer, 'receipt', 300, ['is_refund' => true]);
    expect($refund->is_refund)->toBeTrue()->and($refund->number)->toStartWith('RRF-')->and($this->pay->unapplied($refund))->toBe('0.00');

    // Money went out of the bank against the receivable.
    $lines = JournalEntry::query()->findOrFail($refund->journal_entry_id)->lines;
    expect((float) $lines->firstWhere('chart_of_account_id', account('1103')->id)->debit)->toBe(300.0)
        ->and((float) $lines->firstWhere('chart_of_account_id', account('1101')->id)->credit)->toBe(300.0);

    $open = $this->ledger->openItems($this->customer, 'receivable', $this->day);
    expect($open['balance'])->toBe('-900.00')->and(collect($open['credits'])->sum(fn ($credit) => (float) $credit['open']))->toBe(900.0)
        ->and($this->ledger->reconcile('receivable', $this->day)['difference'])->toBe('0.00')
        ->and(collect($this->ledger->statement($this->customer, 'receivable', $this->day, $this->day)['rows'])->pluck('type')->all())->toContain('refund');

    // No more than what is unapplied.
    expect(fn () => ($this->money)($this->customer, 'receipt', 901, ['is_refund' => true]))->toThrow(AccountingException::class, 'more than');
    expect(fn () => ($this->money)($this->customer, 'receipt', 10, ['is_refund' => true, 'auto_allocate' => true]))->toThrow(AccountingException::class, 'not allocated');

    // Voiding the refund restores the credit.
    $this->pay->void($refund);
    expect($this->ledger->openItems($this->customer, 'receivable', now()->toDateString())['balance'])->toBe('-1200.00')
        ->and($this->ledger->reconcile('receivable', now()->toDateString())['difference'])->toBe('0.00');
});

it('takes a refund from a supplier for an unapplied payment', function (): void {
    ($this->money)($this->supplier, 'payment', 500);   // paid in advance, unapplied

    expect(fn () => ($this->money)($this->supplier, 'payment', 600, ['is_refund' => true]))->toThrow(AccountingException::class, 'more than');

    $refund = ($this->money)($this->supplier, 'payment', 200, ['is_refund' => true]);
    $lines = JournalEntry::query()->findOrFail($refund->journal_entry_id)->lines;

    expect($refund->number)->toStartWith('PRF-')
        ->and((float) $lines->firstWhere('chart_of_account_id', account('1101')->id)->debit)->toBe(200.0)
        ->and((float) $lines->firstWhere('chart_of_account_id', account('2101')->id)->credit)->toBe(200.0)
        ->and($this->ledger->openItems($this->supplier, 'payable', $this->day)['balance'])->toBe('-300.00')
        ->and($this->ledger->reconcile('payable', $this->day)['difference'])->toBe('0.00');
});
