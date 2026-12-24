<?php

namespace Alimarchal\LaravelChartOfAccounts\Models;

use Alimarchal\LaravelChartOfAccounts\Concerns\BelongsToCompany;
use Alimarchal\LaravelChartOfAccounts\Support\CurrentBranch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountBalanceSnapshot extends Model
{
    use BelongsToCompany;

    protected $table = 'accounting_account_balance_snapshots';

    protected $fillable = [
        'chart_of_account_id',
        'accounting_period_id',
        'snapshot_date',
        'opening_balance',
        'period_debits',
        'period_credits',
        'closing_balance',
        'created_by',
    ];

    /**
     * A snapshot holds the balance of the whole company, so a user who works in some branches only does not see it.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('whole-company', function (Builder $query): void {
            if (CurrentBranch::restricted()) {
                $query->whereRaw('1 = 0');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'snapshot_date' => 'date',
            'opening_balance' => 'decimal:2',
            'period_debits' => 'decimal:2',
            'period_credits' => 'decimal:2',
            'closing_balance' => 'decimal:2',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'chart_of_account_id');
    }

    public function accountingPeriod(): BelongsTo
    {
        return $this->belongsTo(AccountingPeriod::class, 'accounting_period_id');
    }
}
