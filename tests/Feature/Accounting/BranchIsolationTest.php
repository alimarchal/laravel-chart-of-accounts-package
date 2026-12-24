<?php

use Alimarchal\LaravelChartOfAccounts\Actions\CloseAccountingPeriodAction;
use Alimarchal\LaravelChartOfAccounts\Actions\CloseFiscalYearAction;
use Alimarchal\LaravelChartOfAccounts\Actions\ReopenAccountingPeriodAction;
use Alimarchal\LaravelChartOfAccounts\Database\Seeders\AccountingDatabaseSeeder;
use Alimarchal\LaravelChartOfAccounts\Exceptions\AccountingException;
use Alimarchal\LaravelChartOfAccounts\Models\AccountBalanceSnapshot;
use Alimarchal\LaravelChartOfAccounts\Models\AccountingAuditLog;
use Alimarchal\LaravelChartOfAccounts\Models\AccountingPeriod;
use Alimarchal\LaravelChartOfAccounts\Models\BankAccount;
use Alimarchal\LaravelChartOfAccounts\Models\BankStatement;
use Alimarchal\LaravelChartOfAccounts\Models\Branch;
use Alimarchal\LaravelChartOfAccounts\Models\Reconciliation;
use Alimarchal\LaravelChartOfAccounts\Reports\TrialBalanceReport;
use Alimarchal\LaravelChartOfAccounts\Services\AccountingPeriodService;
use Alimarchal\LaravelChartOfAccounts\Services\BranchService;
use Alimarchal\LaravelChartOfAccounts\Services\ChartOfAccountService;
use Alimarchal\LaravelChartOfAccounts\Services\ChartRestructureService;
use Alimarchal\LaravelChartOfAccounts\Services\JournalEntryService;
use Alimarchal\LaravelChartOfAccounts\Services\PeriodCloseChecklist;
use Alimarchal\LaravelChartOfAccounts\Support\CurrentBranch;
use Alimarchal\LaravelChartOfAccounts\Tests\Fixtures\User;
use Laravel\Sanctum\Sanctum;

const ISO_API = '/api/v1/accounting';

beforeEach(function (): void {
    config(['accounting.branches.enabled' => true]);
    CurrentBranch::flush();
    $this->seed(AccountingDatabaseSeeder::class);

    $this->admin = tap(User::factory()->create(), fn ($user) => $user->assignRole('super-admin'));
    $this->actingAs($this->admin);

    $this->branches = app(BranchService::class);
    $this->lahore = $this->branches->create(['code' => 'LHR', 'name' => 'Lahore campus', 'is_active' => true]);
    $this->karachi = $this->branches->create(['code' => 'KHI', 'name' => 'Karachi campus', 'is_active' => true]);

    // An accountant of Karachi only, who may also close periods and read the audit trail.
    $this->clerk = tap(User::factory()->create(), fn ($user) => $user->assignRole('accountant'));
    $this->clerk->givePermissionTo(['periods.close', 'periods.reopen', 'periods.update', 'audit-logs.view', 'account-balance-snapshots.view', 'reconciliations.view', 'bank-statements.view', 'reports.trial-balance.view', 'journal-entries.view']);
    $this->branches->grant($this->karachi, $this->clerk);

    $this->book = fn (?Branch $branch, bool $post = true, int $amount = 100) => app(JournalEntryService::class)->create([
        'branch_id' => $branch?->id, 'entry_date' => now()->toDateString(), 'auto_post' => $post,
        'lines' => [['chart_of_account_id' => account('1101')->id, 'debit' => $amount], ['chart_of_account_id' => account('4101')->id, 'credit' => $amount]],
    ]);
    $this->period = AccountingPeriod::query()->where('status', 'open')->whereDate('start_date', '<=', now())->whereDate('end_date', '>=', now())->firstOrFail();
});

afterEach(fn () => CurrentBranch::flush());

it('counts the drafts of every branch when a user of one branch closes the period', function (): void {
    ($this->book)($this->lahore, post: false);
    $this->actingAs($this->clerk);

    expect(collect(app(PeriodCloseChecklist::class)->build($this->period)['checks'])->firstWhere('key', 'drafts')['status'])->toBe('fail')
        ->and(fn () => app(CloseAccountingPeriodAction::class)->execute($this->period))->toThrow(AccountingException::class, '1 draft journal entry');
});

it('does not let a user of one branch move the dates of a period that holds entries of another', function (): void {
    ($this->book)($this->lahore);
    $this->actingAs($this->clerk);

    expect(fn () => app(AccountingPeriodService::class)->update($this->period, [
        'name' => 'Shorter', 'start_date' => $this->period->start_date->toDateString(), 'end_date' => $this->period->end_date->copy()->subDay()->toDateString(),
    ]))->toThrow(AccountingException::class, 'contains journal entries');
});

it('does not reopen a closed year without reversing its closing entry', function (): void {
    ($this->book)($this->lahore);
    $closed = app(CloseFiscalYearAction::class)->execute($this->period);
    $this->actingAs($this->clerk);

    // The closing entry belongs to no branch, so this user cannot see (or reverse) it.
    expect(fn () => app(ReopenAccountingPeriodAction::class)->execute($closed, 'Correction'))->toThrow(AccountingException::class, 'every branch')
        ->and($closed->fresh()->status)->toBe('closed')
        ->and($closed->fresh()->closing_journal_entry_id)->not->toBeNull();

    $this->actingAs($this->admin);
    expect(app(ReopenAccountingPeriodAction::class)->execute($closed, 'Correction')->status)->toBe('open');
});

it('shows a user of one branch only the audit trail of that branch and of the shared setup', function (): void {
    $theirs = ($this->book)($this->lahore, amount: 777);
    $own = ($this->book)($this->karachi);
    $companyWide = ($this->book)(null, amount: 888);

    $entries = fn () => AccountingAuditLog::query()->where('table_name', 'accounting_journal_entries')->distinct()->pluck('record_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    $lines = fn () => AccountingAuditLog::query()->where('table_name', 'accounting_journal_entry_lines')->distinct()->count('record_id');

    expect($entries())->toBe([$theirs->id, $own->id, $companyWide->id])->and($lines())->toBe(6);

    $this->actingAs($this->clerk);
    expect($entries())->toBe([$own->id])->and($lines())->toBe(2)
        ->and(AccountingAuditLog::query()->where('table_name', 'accounting_chart_of_accounts')->exists())->toBeTrue()
        ->and(AccountingAuditLog::query()->where('table_name', 'accounting_periods')->exists())->toBeFalse();
});

it('keeps the company-wide balance snapshots from a user of one branch', function (): void {
    ($this->book)($this->lahore);
    app(CloseAccountingPeriodAction::class)->execute($this->period);
    $snapshot = AccountBalanceSnapshot::query()->where('chart_of_account_id', account('1101')->id)->firstOrFail();

    Sanctum::actingAs($this->clerk);
    $this->getJson(ISO_API.'/account-balance-snapshots')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson(ISO_API.'/account-balance-snapshots/'.$snapshot->id)->assertNotFound();

    // Closing a period again still updates the rows this user cannot list.
    app(ReopenAccountingPeriodAction::class)->execute($this->period->fresh(), 'Correction');
    app(CloseAccountingPeriodAction::class)->execute($this->period->fresh());

    Sanctum::actingAs($this->admin);
    $this->getJson(ISO_API.'/account-balance-snapshots/'.$snapshot->id)->assertOk();
});

it('hides the reconciliations and statements of a bank account of another branch', function (): void {
    $bank = fn (Branch $branch, string $number) => BankAccount::query()->create(['branch_id' => $branch->id, 'account_name' => $number, 'account_number' => $number, 'chart_of_account_id' => account('1108')->id]);
    $made = [];

    foreach (['theirs' => $bank($this->lahore, 'LHR-1'), 'own' => $bank($this->karachi, 'KHI-1')] as $key => $account) {
        $made[$key] = Reconciliation::query()->create(['bank_account_id' => $account->id, 'statement_date' => now()->toDateString(), 'statement_balance' => 5000, 'book_balance' => 0, 'status' => 'draft']);
        BankStatement::query()->create(['bank_account_id' => $account->id, 'file_name' => $key.'.csv', 'lines_count' => 0]);
    }

    $this->actingAs($this->clerk);
    expect(Reconciliation::query()->pluck('id')->all())->toBe([$made['own']->id])
        ->and(BankStatement::query()->pluck('file_name')->all())->toBe(['own.csv']);

    $this->get('/accounting/reconciliations/'.$made['theirs']->id)->assertNotFound();
    $this->get('/accounting/reconciliations/'.$made['own']->id)->assertOk();
});

it('can require a branch assignment: a user without one then sees nothing instead of everything', function (): void {
    ($this->book)($this->lahore);
    $this->branches->revoke($this->karachi, $this->clerk);
    Sanctum::actingAs($this->clerk);

    // Default, as documented: no assignment means every branch.
    $this->getJson(ISO_API.'/journal-entries')->assertOk()->assertJsonCount(1, 'data');

    config(['accounting.branches.require_assignment' => true]);
    CurrentBranch::flush();

    $this->getJson(ISO_API.'/journal-entries')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson(ISO_API.'/reports/trial-balance')->assertOk()->assertJsonPath('totals.total_debit', 0);
    $this->getJson(ISO_API.'/journal-entries', ['X-Branch' => 'LHR'])->assertForbidden();
    expect(CurrentBranch::options())->toBe([])->and(fn () => ($this->book)(null))->toThrow(AccountingException::class);

    // Head office roles keep the whole company.
    Sanctum::actingAs($this->admin);
    $this->getJson(ISO_API.'/journal-entries')->assertOk()->assertJsonCount(1, 'data');
});

it('moves the balance of a merged account inside each branch, and only for a user who works in all of them', function (): void {
    $source = app(ChartOfAccountService::class)->create([
        'parent_id' => account('4101')->parent_id, 'account_type_id' => account('4101')->account_type_id, 'currency_id' => account('4101')->currency_id,
        'account_code' => '4198', 'account_name' => 'Tuition (old)', 'normal_balance' => 'credit', 'is_group' => false, 'is_active' => true,
    ]);

    foreach ([[$this->lahore, 100], [$this->karachi, 40]] as [$branch, $amount]) {
        app(JournalEntryService::class)->create([
            'branch_id' => $branch->id, 'entry_date' => now()->toDateString(), 'auto_post' => true,
            'lines' => [['chart_of_account_id' => account('1101')->id, 'debit' => $amount], ['chart_of_account_id' => $source->id, 'credit' => $amount]],
        ]);
    }

    $this->actingAs($this->clerk);
    expect(fn () => app(ChartRestructureService::class)->merge($source, account('4101')))->toThrow(AccountingException::class, 'access to this branch')
        ->and($source->fresh()->is_active)->toBeTrue();

    $this->actingAs($this->admin);
    app(ChartRestructureService::class)->merge($source, account('4101'));

    foreach ([[$this->lahore, 100.0], [$this->karachi, 40.0]] as [$branch, $amount]) {
        CurrentBranch::set($branch);
        $rows = (new TrialBalanceReport)->rows();
        CurrentBranch::flush();

        expect((float) ($rows->firstWhere('account_code', '4198')->balance ?? 0))->toBe(0.0)
            ->and((float) $rows->firstWhere('account_code', '4101')->balance)->toBe($amount);
    }
});
