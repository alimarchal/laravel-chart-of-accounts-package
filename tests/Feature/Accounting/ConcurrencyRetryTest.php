<?php

use Alimarchal\LaravelChartOfAccounts\Database\Seeders\AccountingDatabaseSeeder;
use Alimarchal\LaravelChartOfAccounts\Models\AccountingAuditLog;
use Alimarchal\LaravelChartOfAccounts\Models\JournalEntry;
use Alimarchal\LaravelChartOfAccounts\Services\JournalEntryService;
use Alimarchal\LaravelChartOfAccounts\Tests\Fixtures\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->seed(AccountingDatabaseSeeder::class);
    $this->actingAs(tap(User::factory()->create(), fn ($user) => $user->assignRole('super-admin')));

    // Fails the next audit record of the action once, as a deadlock victim would.
    $this->deadlockOnce = function (string $action): void {
        $pending = true;
        AccountingAuditLog::creating(function (AccountingAuditLog $log) use ($action, &$pending): void {
            if ($pending && $log->action === $action) {
                $pending = false;

                throw new QueryException('testing', 'insert', [], new PDOException('Deadlock found when trying to get lock; try restarting transaction'));
            }
        });
    };

    // Laravel retries only the outermost transaction, so the one of RefreshDatabase has to be out of the way.
    if (DB::connection()->getDriverName() === 'sqlite') {
        DB::commit();
    }
});

afterEach(function (): void {
    if (DB::transactionLevel() === 0) {
        DB::beginTransaction();
    }
});

it('retries creating and posting an entry in one call after a deadlock', function (): void {
    ($this->deadlockOnce)('JOURNAL_POSTED');

    $entry = journal(['1101' => 100, '4101' => -100]);

    expect($entry->status)->toBe('posted')->and(JournalEntry::query()->count())->toBe(1);
})->skip(fn () => DB::connection()->getDriverName() !== 'sqlite', 'commits, so it needs a database of its own');

it('retries a reversal after a deadlock', function (): void {
    $entry = journal(['1101' => 100, '4101' => -100]);
    ($this->deadlockOnce)('JOURNAL_REVERSED');

    $reversal = app(JournalEntryService::class)->reverse($entry);

    expect($entry->refresh()->reversed_by_entry_id)->toBe($reversal->id)->and(JournalEntry::query()->count())->toBe(2);
})->skip(fn () => DB::connection()->getDriverName() !== 'sqlite', 'commits, so it needs a database of its own');
