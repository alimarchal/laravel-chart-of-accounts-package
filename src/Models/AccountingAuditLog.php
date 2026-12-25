<?php

namespace Alimarchal\LaravelChartOfAccounts\Models;

use Alimarchal\LaravelChartOfAccounts\Support\CurrentBranch;
use Alimarchal\LaravelChartOfAccounts\Support\CurrentCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

class AccountingAuditLog extends Model
{
    public $timestamps = false;

    /** Setup every branch works with. */
    private const SHARED_TABLES = ['accounting_account_types', 'accounting_chart_of_accounts', 'accounting_cost_centers', 'accounting_currencies', 'accounting_tax_codes', 'accounting_tax_rates', 'accounting_voucher_types'];

    /** Tables with a branch_id (the models that use HasBranch). */
    private const BRANCH_TABLES = ['accounting_bank_accounts', 'accounting_employees', 'accounting_fixed_assets', 'accounting_journal_entries', 'accounting_parties', 'accounting_party_documents', 'accounting_party_payments', 'accounting_warehouses'];

    protected $table = 'accounting_audit_logs';

    protected $fillable = [
        'company_id',
        'table_name',
        'record_id',
        'action',
        'old_values',
        'new_values',
        'changed_fields',
        'metadata',
        'user_id',
        'ip_address',
        'user_agent',
        'created_at',
    ];

    /**
     * The audit trail of the current company, plus changes to shared tables (currencies, account types).
     */
    protected static function booted(): void
    {
        static::addGlobalScope('company', function (Builder $query): void {
            $query->where(fn (Builder $query) => $query
                ->where($query->qualifyColumn('company_id'), CurrentCompany::currentId())
                ->orWhereNull($query->qualifyColumn('company_id')));
        });

        static::addGlobalScope('branch', function (Builder $query): void {
            $branches = CurrentBranch::accessibleIds();

            if ($branches !== null) {
                self::limitToBranches($query, $branches);
            }
        });
    }

    /**
     * The audit rows hold the full values of the record, so a user who works in some branches only sees those of the records of these
     * branches and of the setup every branch shares. Anything else (records of no branch, period totals …) is left out.
     *
     * @param  Builder<static>  $query
     * @param  array<int, int>  $branches
     */
    private static function limitToBranches(Builder $query, array $branches): void
    {
        $table = $query->qualifyColumn('table_name');
        $record = $query->qualifyColumn('record_id');

        $query->where(function (Builder $query) use ($table, $record, $branches): void {
            $query->whereIn($table, self::SHARED_TABLES)
                ->orWhere(fn (Builder $query) => $query->where($table, 'accounting_branches')->whereIn($record, $branches))
                ->orWhere(fn (Builder $query) => $query->where($table, 'accounting_journal_entry_lines')->whereIn($record, fn ($lines) => $lines
                    ->select('line.id')->from('accounting_journal_entry_lines as line')
                    ->join('accounting_journal_entries as entry', 'entry.id', '=', 'line.journal_entry_id')
                    ->whereIn('entry.branch_id', $branches)));

            foreach (self::BRANCH_TABLES as $name) {
                $query->orWhere(fn (Builder $query) => $query->where($table, $name)->whereIn($record, fn ($records) => $records->select('id')->from($name)->whereIn('branch_id', $branches)));
            }
        });
    }

    protected function casts(): array
    {
        return [
            'old_values' => 'array',
            'new_values' => 'array',
            'changed_fields' => 'array',
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model'));
    }

    /**
     * Write an application-level audit record for a business action on a model.
     *
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     * @param  array<string, mixed>|null  $metadata
     */
    public static function record(Model $model, string $action, ?array $oldValues = null, ?array $newValues = null, ?array $metadata = null): self
    {
        $request = app()->runningInConsole() ? null : request();

        return static::query()->create([
            'company_id' => match (true) {
                $model instanceof Company => $model->getKey(),
                ($model->getAttributes()['company_id'] ?? null) !== null => $model->getAttributes()['company_id'],
                $model instanceof Currency, $model instanceof AccountType => null,
                default => CurrentCompany::currentId(),
            },
            'table_name' => $model->getTable(),
            'record_id' => $model->getKey(),
            'action' => $action,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'changed_fields' => $newValues !== null ? array_keys($newValues) : null,
            'metadata' => $metadata,
            'user_id' => Auth::id(),
            'ip_address' => $request?->ip(),
            'user_agent' => $request?->userAgent(),
            'created_at' => now(),
        ]);
    }
}
