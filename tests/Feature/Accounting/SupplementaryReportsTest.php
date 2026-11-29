<?php

use Alimarchal\LaravelChartOfAccounts\Actions\CloseFiscalYearAction;
use Alimarchal\LaravelChartOfAccounts\Database\Seeders\AccountingDatabaseSeeder;
use Alimarchal\LaravelChartOfAccounts\Models\AccountingPeriod;
use Alimarchal\LaravelChartOfAccounts\Models\CostCenter;
use Alimarchal\LaravelChartOfAccounts\Reports\AccountStatementReport;
use Alimarchal\LaravelChartOfAccounts\Reports\EquityChangesReport;
use Alimarchal\LaravelChartOfAccounts\Services\JournalEntryService;
use Alimarchal\LaravelChartOfAccounts\Tests\Fixtures\User;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    $this->seed(AccountingDatabaseSeeder::class);
    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');
    Sanctum::actingAs($this->admin);
    $this->period = AccountingPeriod::query()->where('status', 'open')->orderBy('start_date')->firstOrFail();
    $this->day = fn (int $n) => $this->period->start_date->copy()->addDays($n)->toDateString();
});

it('shows the changes in equity: opening, profit, contributions and the year-end transfer, ending at the balance-sheet equity', function (): void {
    journal(['1101' => 1000, '3103' => -1000], ($this->day)(1));          // owner capital
    journal(['1101' => 500, '4101' => -500], ($this->day)(5));            // profit of 500
    journal(['3104' => 100, '1101' => -100], ($this->day)(6));            // drawings

    $report = $this->getJson('/api/v1/accounting/reports/equity-changes?date_from='.($this->day)(0).'&date_to='.($this->day)(20))->assertOk()->json();
    $rows = collect($report['data'])->keyBy('account_code');

    expect($rows['3103']['other'])->toBe('1000.00')->and($rows['3104']['other'])->toBe('-100.00')
        ->and($rows['']['profit'])->toBe('500.00')
        ->and($report['totals'])->toBe(['opening' => '0.00', 'profit' => '500.00', 'other' => '900.00', 'closing' => '1400.00']);

    // After the year-end close the result sits in retained earnings: the total stays, the profit row hands it over.
    app(CloseFiscalYearAction::class)->execute($this->period);
    $closed = app(EquityChangesReport::class)->build(['date_from' => ($this->day)(0), 'date_to' => $this->period->end_date->toDateString()]);
    $closedRows = collect($closed['rows'])->keyBy('account_code');

    expect($closed['totals']['closing'])->toBe('1400.00')->and($closedRows['3101']['other'])->toBe('500.00')
        ->and($closedRows['']['closing'])->toBe('0.00');
});

it('gives the income statement by cost centre, contra income reducing revenue', function (): void {
    $sales = CostCenter::query()->create(['code' => 'SAL', 'name' => 'Sales dept', 'is_active' => true]);
    $admin = CostCenter::query()->create(['code' => 'ADM', 'name' => 'Admin dept', 'is_active' => true]);
    $line = fn ($code, $debit, $credit, $center = null) => ['chart_of_account_id' => account($code)->id, 'debit' => $debit, 'credit' => $credit, 'cost_center_id' => $center];
    $entry = fn (array $lines) => app(JournalEntryService::class)->create(['entry_date' => ($this->day)(3), 'auto_post' => true, 'lines' => $lines]);

    $entry([$line('1101', 1000, 0), $line('4101', 0, 1000, $sales->id)]);
    $entry([$line('5104', 300, 0, $sales->id), $line('1101', 0, 300)]);
    $entry([$line('5104', 120, 0, $admin->id), $line('1101', 0, 120)]);
    $entry([$line('5104', 50, 0), $line('1101', 0, 50)]);

    $report = $this->getJson('/api/v1/accounting/reports/cost-center-income-statement?date_from='.($this->day)(0).'&date_to='.($this->day)(20))->assertOk()->json();
    $byCode = collect($report['data'])->keyBy(fn ($row) => $row['code'] ?? 'none');

    expect($byCode['SAL']['revenue'])->toBe('1000.00')->and($byCode['SAL']['expenses'])->toBe('300.00')->and($byCode['SAL']['net_income'])->toBe('700.00')
        ->and($byCode['ADM']['net_income'])->toBe('-120.00')->and($byCode['none']['name'])->toBe('Not allocated')->and($byCode['none']['expenses'])->toBe('50.00')
        ->and($report['totals'])->toBe(['revenue' => '1000.00', 'expenses' => '470.00', 'net_income' => '530.00']);
});

it('exports an account statement with its opening balance and running balance', function (): void {
    journal(['1101' => 400, '4101' => -400], ($this->day)(1));       // before the range
    journal(['1101' => 100, '4101' => -100], ($this->day)(5));
    journal(['5104' => 30, '1101' => -30], ($this->day)(6));

    $rows = AccountStatementReport::class;
    $export = fn (array $filters) => app($rows)->exportRows($filters)->values()->all();
    $lines = $export(['account_code' => '1101', 'date_from' => ($this->day)(3), 'date_to' => ($this->day)(10)]);

    expect(array_column($lines, 'description')[0])->toBe('Opening balance')
        ->and(array_column($lines, 'balance'))->toBe(['400.00', '500.00', '470.00', '470.00'])
        ->and(end($lines)['description'])->toBe('Closing balance');

    // Credit-normal accounts read positive on their own side, and the export route serves it.
    expect(array_column($export(['account_code' => '4101']), 'balance'))->toBe(['0.00', '400.00', '500.00', '500.00']);
    $this->get('/api/v1/accounting/reports/account-statement/export/csv?account_code=1101')->assertOk();
});
