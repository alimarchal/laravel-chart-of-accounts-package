<?php

namespace Alimarchal\LaravelChartOfAccounts\Console\Commands;

use Alimarchal\LaravelChartOfAccounts\Models\Company;
use Alimarchal\LaravelChartOfAccounts\Services\LedgerChainService;
use Illuminate\Console\Command;

class AccountingVerifyLedgerCommand extends Command
{
    protected $signature = 'accounting:verify-ledger {--company= : Company code (default: every company)}';

    protected $description = 'Check the hash chain of the posted entries: an entry changed, removed or inserted behind the application\'s back is reported.';

    public function handle(LedgerChainService $chain): int
    {
        if (! $chain->available()) {
            $this->error('The hash chain columns are missing: run the migrations first.');

            return self::FAILURE;
        }

        $query = Company::query()->orderBy('id');

        if ($this->option('company')) {
            $query->where('code', strtoupper((string) $this->option('company')));
        }

        $failed = false;

        foreach ($query->get() as $company) {
            $result = $chain->verify((int) $company->id);

            $this->line("{$company->code}: {$result['checked']} entries chained".($result['head'] ? ", head {$result['head']}" : '').($result['unchained'] > 0 ? ", {$result['unchained']} posted before the chain started" : '').'.');

            foreach ($result['problems'] as $problem) {
                $this->error('  '.$problem);
                $failed = true;
            }
        }

        $failed ? $this->error('The ledger does not match its hash chain.') : $this->info('The hash chain is intact. Keep the head hash outside the database to detect the removal of the newest entries.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
