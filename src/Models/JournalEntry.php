<?php

namespace Alimarchal\LaravelChartOfAccounts\Models;

use Alimarchal\LaravelChartOfAccounts\Concerns\BelongsToCompany;
use Alimarchal\LaravelChartOfAccounts\Concerns\HasBranch;
use Alimarchal\LaravelChartOfAccounts\Database\Factories\JournalEntryFactory;
use Alimarchal\LaravelChartOfAccounts\Services\JournalEntryService;
use Alimarchal\LaravelChartOfAccounts\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property int $company_id
 * @property int|null $voucher_type_id
 * @property string|null $voucher_number set when the entry is posted; never changes afterwards
 * @property Carbon $entry_date
 * @property int|null $accounting_period_id
 * @property int $currency_id
 * @property string $fx_rate_to_base
 * @property string|null $reference
 * @property string|null $source_document_type a key of config('accounting.source_documents.types')
 * @property string|null $source_document_number
 * @property Carbon|null $source_document_date
 * @property string|null $sourceable_type
 * @property int|null $sourceable_id
 * @property string|null $active_source_key set while this posted entry holds its document
 * @property string|null $origin_module the sub-ledger module that created the entry (receivables, payables, …); null = manual
 * @property string|null $description
 * @property string $status draft|posted|void
 * @property Carbon|null $posted_at
 * @property int|null $posted_by
 * @property int|null $reverses_entry_id
 * @property int|null $reversed_by_entry_id
 * @property Carbon|null $reversed_at
 * @property string|null $approval_status pending|approved|rejected
 * @property Carbon|null $submitted_at
 * @property int|null $submitted_by
 * @property Carbon|null $approved_at
 * @property int|null $approved_by
 * @property Carbon|null $rejected_at
 * @property int|null $rejected_by
 * @property string|null $rejection_reason
 * @property int|null $created_by
 * @property bool $is_closing_entry
 * @property int|null $closes_period_id
 * @property Carbon|null $auto_reverse_on
 * @property-read Collection<int, JournalEntryLine> $lines
 * @property-read AccountingPeriod|null $accountingPeriod
 * @property-read Currency $currency
 * @property-read VoucherType|null $voucherType
 */
class JournalEntry extends AccountingModel
{
    use BelongsToCompany;
    use HasBranch;

    /** @use HasFactory<JournalEntryFactory> */
    use HasFactory;

    use SoftDeletes;

    protected $hidden = ['idempotency_hash'];

    protected $fillable = [
        'voucher_type_id',
        'origin_module',
        'entry_date',
        'accounting_period_id',
        'currency_id',
        'fx_rate_to_base',
        'reference',
        'source_document_type',
        'source_document_number',
        'source_document_date',
        'idempotency_key',
        'idempotency_hash',
        'description',
        'status',
        'posted_at',
        'posted_by',
        'reverses_entry_id',
        'reversed_by_entry_id',
        'reversed_at',
        'is_closing_entry',
        'closes_period_id',
        'auto_reverse_on',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'entry_date' => 'date',
            'auto_reverse_on' => 'date',
            'source_document_date' => 'date',
            'fx_rate_to_base' => 'decimal:8',
            'posted_at' => 'datetime',
            'reversed_at' => 'datetime',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'is_closing_entry' => 'boolean',
        ];
    }

    /**
     * The application model the entry records (an invoice, a bill, a payroll run, …).
     */
    public function sourceable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Entries that record the given application model.
     */
    public function scopeForSource(Builder $query, Model $source): Builder
    {
        return $query->where('sourceable_type', $source->getMorphClass())->where('sourceable_id', $source->getKey());
    }

    /**
     * Supporting documents (bills, receipts, contracts …).
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function voucherType(): BelongsTo
    {
        return $this->belongsTo(VoucherType::class, 'voucher_type_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalEntryLine::class, 'journal_entry_id')->orderBy('line_no');
    }

    public function accountingPeriod(): BelongsTo
    {
        return $this->belongsTo(AccountingPeriod::class, 'accounting_period_id');
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency_id');
    }

    public function poster(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model'), 'posted_by');
    }

    /**
     * A reversed entry stays "posted" (GAAP) and points at its reversal.
     */
    public function isReversed(): bool
    {
        return $this->reversed_by_entry_id !== null;
    }

    /**
     * @param  Builder<JournalEntry>  $query
     * @return Builder<JournalEntry>
     */
    public function scopeReversed(Builder $query): Builder
    {
        return $query->whereNotNull('reversed_by_entry_id');
    }

    /**
     * @param  Builder<JournalEntry>  $query
     * @return Builder<JournalEntry>
     */
    public function scopePosted(Builder $query): Builder
    {
        return $query->where('status', 'posted');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model'), 'approved_by');
    }

    /**
     * Who did what and when (created, submitted, rejected, approved, posted), oldest first.
     * Only a display name is exposed for each user.
     *
     * @return \Illuminate\Support\Collection<int, array<string, mixed>> each item: step, by (display name or null), at
     */
    public function trail(): \Illuminate\Support\Collection
    {
        $this->loadMissing(['creator', 'submitter', 'rejecter', 'approver', 'poster']);

        $person = fn ($user): ?string => $user ? (string) ($user->name ?? $user->email ?? '#'.$user->getKey()) : null;

        /** @var \Illuminate\Support\Collection<int, array<string, mixed>> $trail */
        $trail = collect([
            ['step' => 'Created', 'by' => $person($this->creator), 'at' => $this->created_at],
            ['step' => 'Submitted for approval', 'by' => $person($this->submitter), 'at' => $this->submitted_at],
            ['step' => 'Rejected', 'by' => $person($this->rejecter), 'at' => $this->rejected_at],
            ['step' => 'Approved', 'by' => $person($this->approver), 'at' => $this->approved_at],
            ['step' => 'Posted', 'by' => $person($this->poster), 'at' => $this->posted_at],
        ])->filter(fn (array $step): bool => $step['at'] !== null)->sortBy('at')->values();

        // Keep the user records themselves out of serialized responses.
        foreach (['creator', 'submitter', 'rejecter', 'approver', 'poster'] as $relation) {
            $this->unsetRelation($relation);
        }

        return $trail;
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model'), 'created_by');
    }

    public function rejecter(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model'), 'rejected_by');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model'), 'submitted_by');
    }

    /**
     * Drafts waiting for a checker.
     *
     * @param  Builder<JournalEntry>  $query
     * @return Builder<JournalEntry>
     */
    public function scopePendingApproval(Builder $query): Builder
    {
        return $query->where('status', 'draft')->where('approval_status', 'pending');
    }

    public function reversesEntry(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_entry_id');
    }

    public function reversedByEntry(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversed_by_entry_id');
    }

    /**
     * Create and optionally post a balanced journal entry in one call.
     *
     * Usage:
     *   JournalEntry::record(
     *       description: 'Salary payment',
     *       debitAccountCode: '6101',
     *       creditAccountCode: '1101',
     *       amount: 50000,
     *       post: true,           // false = save as draft
     *       reference: 'SAL-001', // optional
     *   );
     *
     * @param  string  $debitAccountCode  Account code for the debit line
     * @param  string  $creditAccountCode  Account code for the credit line
     * @param  float|int|string  $amount  Amount debited AND credited (strings avoid float rounding)
     * @param  bool  $post  true = post immediately, false = draft
     */
    public static function record(
        string $description,
        string $debitAccountCode,
        string $creditAccountCode,
        float|int|string $amount,
        bool $post = false,
        ?string $reference = null,
        ?Model $source = null,
        ?string $documentType = null,
        ?string $documentNumber = null,
        ?string $module = null,
    ): static {
        $amount = Money::fromCents(Money::toCents($amount));
        $debitAccount = ChartOfAccount::where('account_code', $debitAccountCode)->firstOrFail();
        $creditAccount = ChartOfAccount::where('account_code', $creditAccountCode)->firstOrFail();
        $currency = Currency::where('is_base', true)->firstOrFail();
        $period = AccountingPeriod::where('status', 'open')
            ->whereDate('start_date', '<=', now()->toDateString())
            ->whereDate('end_date', '>=', now()->toDateString())
            ->firstOrFail();

        return DB::transaction(function () use ($description, $debitAccount, $creditAccount, $amount, $post, $reference, $currency, $period, $source, $documentType, $documentNumber, $module) {
            /** @var static $entry */
            $entry = static::create([
                'entry_date' => now()->toDateString(),
                'accounting_period_id' => $period->id,
                'currency_id' => $currency->id,
                'fx_rate_to_base' => 1,
                'reference' => $reference,
                'source_document_type' => $documentType,
                'source_document_number' => $documentNumber,
                'origin_module' => $module,
                'description' => $description,
                'status' => 'draft',
                'created_by' => auth()->id(),
            ]);

            if ($source) {
                $entry->forceFill(['sourceable_type' => $source->getMorphClass(), 'sourceable_id' => $source->getKey()])->save();
            }

            $entry->lines()->createMany([
                ['line_no' => 1, 'chart_of_account_id' => $debitAccount->id, 'debit' => $amount, 'credit' => 0],
                ['line_no' => 2, 'chart_of_account_id' => $creditAccount->id, 'debit' => 0, 'credit' => $amount],
            ]);

            if ($post) {
                app(JournalEntryService::class)->post($entry);
            }

            return $entry->fresh();
        }, 3);
    }
}
