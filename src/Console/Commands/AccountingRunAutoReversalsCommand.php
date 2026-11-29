<?php

namespace Alimarchal\LaravelChartOfAccounts\Console\Commands;

use Alimarchal\LaravelChartOfAccounts\Models\Company;
use Alimarchal\LaravelChartOfAccounts\Services\JournalEntryService;
use Alimarchal\LaravelChartOfAccounts\Support\CurrentCompany;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class AccountingRunAutoReversalsCommand extends Command
{
    protected $signature = 'accounting:run-auto-reversals
        {--date= : Reverse what is due on or before this date (default: today)}
        {--company= : Company code (default: every company)}';

    protected $description = 'Post the reversal of every accrual whose auto-reverse date has come (scheduled daily).';

    public function handle(JournalEntryService $journals, CurrentCompany $companies): int
    {
        $asOf = $this->option('date') ? Carbon::parse((string) $this->option('date')) : now();
        $query = Company::query()->orderBy('id');

        if ($this->option('company')) {
            $query->where('code', strtoupper((string) $this->option('company')));
        }

        $rows = [];
        $failed = 0;

        foreach ($query->get() as $company) {
            $companies->runAs($company, function () use ($journals, $asOf, $company, &$rows, &$failed): void {
                foreach ($journals->runDueAutoReversals($asOf) as $result) {
                    $failed += $result['status'] === 'failed' ? 1 : 0;
                    $rows[] = [$company->code, $result['entry']->voucher_number ?? '#'.$result['entry']->id, $result['entry']->auto_reverse_on?->toDateString(), $result['status'], (string) $result['error']];
                }
            });
        }

        if ($rows === []) {
            $this->info('No accruals are due to reverse.');

            return self::SUCCESS;
        }

        $this->table(['Company', 'Entry', 'Reverse on', 'Result', 'Note'], $rows);

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
