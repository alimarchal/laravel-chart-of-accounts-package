<?php

use Alimarchal\LaravelChartOfAccounts\Database\Seeders\AccountingDatabaseSeeder;
use Alimarchal\LaravelChartOfAccounts\Tests\Fixtures\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    $this->seed(AccountingDatabaseSeeder::class);
    $this->user = tap(User::factory()->create(), fn ($user) => $user->assignRole('super-admin'));
    $this->actingAs($this->user);
    $this->sql = function (callable $run): string {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $run();
        $log = collect(DB::getQueryLog())->pluck('query')->implode("\n");
        DB::disableQueryLog();

        return strtolower($log);
    };
});

it('has an index for the journal list of a company and of a branch, newest first', function (): void {
    $indexes = collect(Schema::getIndexes('accounting_journal_entries'))->pluck('columns');

    expect($indexes)->toContain(['company_id', 'entry_date'])->toContain(['company_id', 'branch_id', 'entry_date']);
});

it('compares the entry date itself in the list filters, so its index can be used', function (string $url): void {
    $inside = journal(['1101' => 10, '4101' => -10], now()->toDateString());
    journal(['1101' => 10, '4101' => -10], now()->startOfYear()->toDateString());
    Sanctum::actingAs($this->user);
    $day = now()->toDateString();
    $response = null;

    $sql = ($this->sql)(function () use (&$response, $url, $day): void {
        $response = $this->get("{$url}?filter[entry_date_from]={$day}&filter[entry_date_to]={$day}")->assertOk();
    });
    $list = collect(explode("\n", $sql))->first(fn (string $query) => str_contains($query, 'accounting_journal_entries') && str_contains($query, 'entry_date'));

    expect($list)->not->toMatch('/date\(|strftime|::date/')
        ->and($response->getContent())->toContain((string) $inside->voucher_number);
})->with(['/api/v1/accounting/journal-entries', '/accounting/journal-entries'])->skip(fn () => now()->dayOfYear === 1);
