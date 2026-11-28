<?php

use Alimarchal\LaravelChartOfAccounts\Actions\CloseFiscalYearAction;
use Alimarchal\LaravelChartOfAccounts\Database\Seeders\AccountingDatabaseSeeder;
use Alimarchal\LaravelChartOfAccounts\Models\AccountingPeriod;
use Alimarchal\LaravelChartOfAccounts\Models\BankAccount;
use Alimarchal\LaravelChartOfAccounts\Reports\AccountStatementReport;
use Alimarchal\LaravelChartOfAccounts\Reports\AgedReceivablesReport;
use Alimarchal\LaravelChartOfAccounts\Reports\BalanceSheetReport;
use Alimarchal\LaravelChartOfAccounts\Reports\BankBookReport;
use Alimarchal\LaravelChartOfAccounts\Reports\CashBookReport;
use Alimarchal\LaravelChartOfAccounts\Reports\CashFlowReport;
use Alimarchal\LaravelChartOfAccounts\Reports\GeneralLedgerReport;
use Alimarchal\LaravelChartOfAccounts\Reports\IncomeStatementReport;
use Alimarchal\LaravelChartOfAccounts\Reports\TrialBalanceReport;

beforeEach(function (): void {
    $this->seed(AccountingDatabaseSeeder::class);
    $this->period = AccountingPeriod::query()->where('status', 'open')->firstOrFail();
});

it('includes child bank accounts in the bank book and scopes its totals', function (): void {
    journal(['1108' => 1000, '4101' => -1000]);   // operating bank (child of the 1102 group)
    journal(['1109' => 250, '4101' => -250]);     // payroll bank
    journal(['1101' => 75, '4101' => -75]);       // cash — must not appear

    $report = app(BankBookReport::class);

    expect($report->query()->count())->toBe(2)
        ->and($report->totals()['total_debit'])->toBe(1250.0)
        ->and($report->totals()['total_credit'])->toBe(0.0);
});

it('filters the bank book by a BankAccount record', function (): void {
    $bank = BankAccount::factory()->create(['chart_of_account_id' => account('1109')->id]);
    journal(['1108' => 1000, '4101' => -1000]);
    journal(['1109' => 250, '4101' => -250]);

    expect(app(BankBookReport::class)->totals(['bank_account_id' => $bank->id])['total_debit'])->toBe(250.0);
});

it('excludes draft and void entries from ledgers, statements and cash flow', function (): void {
    journal(['1101' => 100, '4101' => -100]);
    journal(['1101' => 999, '4101' => -999], post: false);

    expect(app(CashBookReport::class)->totals()['total_debit'])->toBe(100.0)
        ->and(app(GeneralLedgerReport::class)->query(['account_id' => account('1101')->id])->count())->toBe(1)
        ->and(app(GeneralLedgerReport::class)->query(['account_id' => account('1101')->id, 'status' => 'all'])->count())->toBe(2)
        ->and(app(AccountStatementReport::class)->rows(['account_code' => '1101']))->toHaveCount(1)
        ->and(app(CashFlowReport::class)->rows()->sum('cash_in'))->toEqual(100);
});

it('nets opposing cash and bank lines within each cash flow journal', function (): void {
    journal(['1108' => 150, '1101' => -150], reference: 'TRANSFER');
    journal(['1108' => 100, '5104' => 2.37, '1101' => -102.37], reference: 'TRANSFER-FEE');
    journal(['1108' => 75, '1109' => 50, '1101' => -100, '4101' => -25], reference: 'TRANSFER-RECEIPT');
    journal(['1101' => 40, '4101' => -40], reference: 'RECEIPT');
    journal(['5104' => 40, '1101' => -40], reference: 'PAYMENT');

    $report = app(CashFlowReport::class);
    $rows = $report->rows();
    $byReference = $rows->keyBy('reference');

    expect($rows)->toHaveCount(4)
        ->and($byReference->has('TRANSFER'))->toBeFalse()
        ->and($byReference['TRANSFER-FEE']->cash_out)->toEqual(2.37)
        ->and($byReference['TRANSFER-RECEIPT']->cash_in)->toEqual(25)
        ->and($byReference['RECEIPT']->cash_in)->toEqual(40)
        ->and($byReference['PAYMENT']->cash_out)->toEqual(40)
        ->and($report->totals())->toBe(['cash_in' => '65.00', 'cash_out' => '42.37', 'net_cash_flow' => '22.63']);
});

it('ages receivables into non-overlapping buckets that sum to the balance', function (): void {
    $asOf = now()->toDateString();
    foreach ([0, 10, 45, 75, 120, 200] as $days) {
        $date = now()->subDays($days);
        if ($date->lt($this->period->start_date)) {
            AccountingPeriod::query()->firstOrCreate(
                ['start_date' => $date->copy()->startOfYear()->toDateString(), 'end_date' => $date->copy()->endOfYear()->toDateString()],
                ['name' => 'FY '.$date->year, 'status' => 'open'],
            );
        }
        journal(['1103' => 100, '4101' => -100], $date->toDateString());
    }

    $row = app(AgedReceivablesReport::class)->rows($asOf)->firstWhere('account_code', '1103');
    $buckets = [(float) $row->current_balance, (float) $row->days_1_30, (float) $row->days_31_60, (float) $row->days_61_90, (float) $row->days_over_90];

    expect($buckets)->toBe([100.0, 100.0, 100.0, 100.0, 200.0])
        ->and(array_sum($buckets))->toBe((float) $row->balance);
});

it('balances the balance sheet before year-end close via unclosed earnings', function (): void {
    journal(['1101' => 5000, '3103' => -5000]);
    journal(['1101' => 1200, '4101' => -1200]);
    journal(['5104' => 300, '1101' => -300]);
    journal(['1201' => 1000, '1206' => -100, '2101' => -900]); // contra asset (accumulated depreciation)

    $report = app(BalanceSheetReport::class);
    $rows = $report->rows();
    $totals = $report->totals([], $rows);

    expect($rows->firstWhere('account_name', 'Current Earnings (unclosed)')->balance)->toBe('900.00')
        ->and($totals['assets'])->toBe(6800.0)
        ->and($totals['liabilities_and_equity'])->toBe(6800.0)
        ->and($totals['difference'])->toBe(0.0);
});

it('keeps the income statement of a closed year intact', function (): void {
    $date = $this->period->start_date->copy()->addDays(3)->toDateString();
    journal(['1101' => 800, '4101' => -800], $date);
    journal(['5104' => 300, '1101' => -300], $date);

    app(CloseFiscalYearAction::class)->execute($this->period);

    $rows = app(IncomeStatementReport::class)->rows([
        'date_from' => $this->period->start_date->toDateString(),
        'date_to' => $this->period->end_date->toDateString(),
    ]);

    expect((float) $rows->firstWhere('account_code', '4101')->balance)->toBe(800.0)
        ->and((float) $rows->firstWhere('account_code', '5104')->balance)->toBe(300.0)
        ->and(app(BalanceSheetReport::class)->totals(['as_of_date' => $this->period->end_date->toDateString()])['difference'])->toBe(0.0);
});

it('filters the general ledger by plain date comparisons and still includes both boundary days', function (): void {
    $start = AccountingPeriod::query()->orderBy('start_date')->firstOrFail()->start_date->copy();
    journal(['5104' => 10, '1101' => -10], $start->copy()->addDays(1)->toDateString());
    journal(['5104' => 20, '1101' => -20], $start->copy()->addDays(5)->toDateString());
    journal(['5104' => 40, '1101' => -40], $start->copy()->addDays(9)->toDateString());

    $rows = app(GeneralLedgerReport::class)->query([
        'account_id' => account('5104')->id, 'date_from' => $start->copy()->addDays(5)->toDateString(), 'date_to' => $start->copy()->addDays(9)->toDateString(),
    ])->get();

    expect($rows)->toHaveCount(2)->and($rows->sum(fn ($row) => (float) $row->debit))->toBe(60.0);
});

it('ages the general ledger by open items: a partial payment shrinks the old invoice', function (): void {
    $report = app(AgedReceivablesReport::class);
    account('1103')->forceFill(['control_type' => null])->save();
    journal(['1103' => 1000, '4101' => -1000], now()->subDays(130)->toDateString());
    journal(['1101' => 600, '1103' => -600], now()->toDateString());

    $row = $report->rows()->firstWhere('account_code', '1103');

    expect($row->balance)->toBe('400.00')->and($row->days_over_90)->toBe('400.00')->and($row->current_balance)->toBe('0.00');

    // A credit with nothing to settle stays a negative current amount; oldest invoices are settled first.
    journal(['1101' => 1000, '1103' => -1000], now()->toDateString());
    $row = $report->rows()->firstWhere('account_code', '1103');
    expect($row->balance)->toBe('-600.00')->and($row->current_balance)->toBe('-600.00')->and($row->days_over_90)->toBe('0.00');
});

it('lists the trial balance by closing balance on the debit or credit side', function (): void {
    journal(['1108' => 100000, '3102' => -100000]);
    journal(['5104' => 20000, '1108' => -20000]);
    journal(['1108' => 50000, '4101' => -50000]);

    $report = app(TrialBalanceReport::class);
    $rows = $report->rows()->keyBy('account_code');

    expect($rows['1108']->debit_balance)->toBe('130000.00')->and($rows['1108']->credit_balance)->toBe('0.00')
        ->and((float) $rows['1108']->total_debits)->toBe(150000.0)->and((float) $rows['1108']->total_credits)->toBe(20000.0)
        ->and($rows['5104']->debit_balance)->toBe('20000.00')
        ->and($rows['3102']->credit_balance)->toBe('100000.00')->and($rows['4101']->credit_balance)->toBe('50000.00');

    foreach ([$report->totals(), $report->totals($report->rows())] as $totals) {
        expect($totals['total_debit_balance'])->toEqual(150000.0)->and($totals['total_credit_balance'])->toEqual(150000.0)
            ->and($totals['balance_difference'])->toEqual(0.0)->and($totals['total_debit'])->toEqual(170000.0);
    }
});

it('carries the balance before the start date into the cash book closing balance', function (): void {
    $start = $this->period->start_date->copy();
    journal(['1101' => 10000, '4101' => -10000], $start->toDateString());
    journal(['1101' => 2000, '4101' => -2000], $start->copy()->addDays(2)->toDateString());
    journal(['5101' => 500, '1101' => -500], $start->copy()->addDays(2)->toDateString());

    $totals = app(CashBookReport::class)->totals(['date_from' => $start->copy()->addDays(1)->toDateString()]);

    expect($totals['opening_balance'])->toBe(10000.0)
        ->and($totals['total_debit'])->toBe(2000.0)
        ->and($totals['total_credit'])->toBe(500.0)
        ->and($totals['closing_balance'])->toBe(11500.0);
});
