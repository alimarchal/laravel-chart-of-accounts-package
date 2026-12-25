<?php

namespace Alimarchal\LaravelChartOfAccounts\Concerns;

use Alimarchal\LaravelChartOfAccounts\Support\CurrentBranch;
use Illuminate\Database\Eloquent\Builder;

/**
 * A record of a bank account (reconciliation, statement, statement line) is read by the users who may see that bank account: one
 * assigned to branches gets the records of the bank accounts of those branches only.
 */
trait BelongsToBankAccount
{
    public static function bootBelongsToBankAccount(): void
    {
        static::addGlobalScope('bank-account-branch', function (Builder $query): void {
            $branches = CurrentBranch::accessibleIds();

            if ($branches !== null) {
                $query->whereIn($query->qualifyColumn('bank_account_id'), fn ($accounts) => $accounts->select('id')->from('accounting_bank_accounts')->whereIn('branch_id', $branches));
            }
        });
    }
}
