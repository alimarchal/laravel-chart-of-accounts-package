<?php

use Alimarchal\LaravelChartOfAccounts\Database\Seeders\AccountingDatabaseSeeder;
use Alimarchal\LaravelChartOfAccounts\Exceptions\AccountingException;
use Alimarchal\LaravelChartOfAccounts\Models\AccountingPeriod;
use Alimarchal\LaravelChartOfAccounts\Models\Currency;
use Alimarchal\LaravelChartOfAccounts\Models\PartyAllocation;
use Alimarchal\LaravelChartOfAccounts\Services\PartyDocumentService;
use Alimarchal\LaravelChartOfAccounts\Services\PartyLedgerService;
use Alimarchal\LaravelChartOfAccounts\Services\PartyPaymentService;
use Alimarchal\LaravelChartOfAccounts\Services\PartyService;
use Alimarchal\LaravelChartOfAccounts\Support\AccountRoles;
use Alimarchal\LaravelChartOfAccounts\Tests\Fixtures\User;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->seed(AccountingDatabaseSeeder::class);
    $this->actingAs(tap(User::factory()->create(), fn ($user) => $user->assignRole('super-admin')));
    account('1103')->forceFill(['control_type' => 'receivables'])->save();
    account('2101')->forceFill(['control_type' => 'payables'])->save();
    AccountRoles::set('fx_gain_loss', [account('5102')->id]);
    $this->usd = Currency::query()->where('code', 'USD')->firstOrFail();
    $this->day = AccountingPeriod::query()->orderBy('start_date')->firstOrFail()->start_date->copy()->startOfMonth()->addDays(2)->toDateString();
    $parties = app(PartyService::class);
    $this->customer = $parties->create($parties->validate(['type' => 'customer', 'code' => 'C001', 'name' => 'Export Customer', 'payment_terms_days' => 30]));
    $this->supplier = $parties->create($parties->validate(['type' => 'supplier', 'code' => 'S001', 'name' => 'Import Supplier', 'payment_terms_days' => 30]));
    $this->docs = app(PartyDocumentService::class);
    $this->pay = app(PartyPaymentService::class);
    $this->ledger = app(PartyLedgerService::class);
    $this->document = fn ($party, string $kind, int $amount, string $rate, ?string $account = null) => $this->docs->post($this->docs->create($this->docs->validate([
        'party_id' => $party->id, 'kind' => $kind, 'issue_date' => $this->day, 'currency_id' => $this->usd->id, 'fx_rate_to_base' => $rate,
        'lines' => [['chart_of_account_id' => account($account ?? ($kind === 'invoice' ? '4101' : '5102'))->id, 'quantity' => 1, 'unit_price' => $amount]],
    ])));
    $this->money = fn ($party, string $kind, int $amount, string $rate, array $extra = []) => $this->pay->create($this->pay->validate([
        'party_id' => $party->id, 'kind' => $kind, 'payment_date' => $this->day, 'amount' => $amount, 'account_id' => account('1101')->id, 'currency_id' => $this->usd->id, 'fx_rate_to_base' => $rate, ...$extra,
    ]));
    $this->control = fn (string $code) => (float) DB::table('accounting_journal_entry_lines as line')->join('accounting_journal_entries as entry', 'entry.id', '=', 'line.journal_entry_id')
        ->where('entry.status', 'posted')->where('line.chart_of_account_id', account($code)->id)->selectRaw('COALESCE(SUM(line.base_debit - line.base_credit), 0) as net')->value('net');
});

it('books a foreign-currency invoice at its rate, and the realised gain when the receipt comes in at a higher rate', function (): void {
    $invoice = ($this->document)($this->customer, 'invoice', 1000, '280');
    expect($invoice->currency_id)->toBe($this->usd->id)->and($invoice->base_total)->toBe('280000.00')->and(($this->control)('1103'))->toBe(280000.0);

    $receipt = ($this->money)($this->customer, 'receipt', 1000, '290', ['allocations' => [['document_id' => $invoice->id, 'amount' => 1000]]]);
    $allocation = PartyAllocation::query()->sole();

    // The invoice is settled, and the 10,000 more received in base currency is booked as a gain: the receivable is clear.
    expect($allocation->fx_gain_loss)->toBe('10000.00')->and($allocation->fx_entry_id)->not->toBeNull()
        ->and(($this->control)('1103'))->toBe(0.0)->and(($this->control)('5102'))->toBe(-10000.0)
        ->and($this->ledger->reconcile('receivable', $this->day)['difference'])->toBe('0.00')
        ->and($this->ledger->openItems($this->customer, 'receivable', $this->day)['balance'])->toBe('0.00');

    // Voiding the receipt takes the difference back out and reopens the invoice at its booked rate.
    $this->pay->void($receipt);
    expect(($this->control)('1103'))->toBe(280000.0)->and(($this->control)('5102'))->toBe(0.0)
        ->and($this->ledger->reconcile('receivable', now()->toDateString())['difference'])->toBe('0.00');
});

it('books a loss on a part payment at a lower rate and keeps the sub-ledger on the ledger', function (): void {
    $invoice = ($this->document)($this->customer, 'invoice', 1000, '280');
    ($this->money)($this->customer, 'receipt', 400, '270', ['allocations' => [['document_id' => $invoice->id, 'amount' => 400]]]);

    // 400 USD of the invoice was booked at 112,000 and brought 108,000: a loss of 4,000. 600 USD stay open at 280.
    expect(PartyAllocation::query()->sole()->fx_gain_loss)->toBe('-4000.00')
        ->and(($this->control)('1103'))->toBe(168000.0)->and(($this->control)('5102'))->toBe(4000.0)
        ->and($this->ledger->openItems($this->customer, 'receivable', $this->day)['balance'])->toBe('168000.00')
        ->and($this->ledger->reconcile('receivable', $this->day)['difference'])->toBe('0.00');

    // The rest, paid at 285: gain 3,000 on 600 USD.
    ($this->money)($this->customer, 'receipt', 600, '285', ['allocations' => [['document_id' => $invoice->id, 'amount' => 600]]]);
    expect(($this->control)('1103'))->toBe(0.0)->and($this->ledger->reconcile('receivable', $this->day)['difference'])->toBe('0.00')
        ->and($this->docs->openAmount($invoice->refresh()))->toBe('0.00');
});

it('settles a foreign bill the other way round, and keeps currencies apart', function (): void {
    $bill = ($this->document)($this->supplier, 'bill', 500, '280', '5102');
    $payment = ($this->money)($this->supplier, 'payment', 500, '275', ['allocations' => [['document_id' => $bill->id, 'amount' => 500]]]);

    // Paid at a lower rate than billed: 2,500 gained, and the payable is clear.
    expect(PartyAllocation::query()->sole()->fx_gain_loss)->toBe('2500.00')->and(($this->control)('2101'))->toBe(0.0)
        ->and($this->ledger->reconcile('payable', $this->day)['difference'])->toBe('0.00');

    // A base-currency payment cannot settle a foreign bill.
    $other = ($this->document)($this->supplier, 'bill', 100, '280', '5102');
    $base = $this->pay->create($this->pay->validate(['party_id' => $this->supplier->id, 'kind' => 'payment', 'payment_date' => $this->day, 'amount' => 28000, 'account_id' => account('1101')->id]));
    expect(fn () => $this->pay->allocate($base, [['document_id' => $other->id, 'amount' => 100]]))->toThrow(AccountingException::class, 'another currency');
});
