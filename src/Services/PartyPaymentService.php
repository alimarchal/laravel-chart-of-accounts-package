<?php

namespace Alimarchal\LaravelChartOfAccounts\Services;

use Alimarchal\LaravelChartOfAccounts\Exceptions\AccountingException;
use Alimarchal\LaravelChartOfAccounts\Models\AccountingAuditLog;
use Alimarchal\LaravelChartOfAccounts\Models\Currency;
use Alimarchal\LaravelChartOfAccounts\Models\JournalEntry;
use Alimarchal\LaravelChartOfAccounts\Models\Party;
use Alimarchal\LaravelChartOfAccounts\Models\PartyAllocation;
use Alimarchal\LaravelChartOfAccounts\Models\PartyDocument;
use Alimarchal\LaravelChartOfAccounts\Models\PartyPayment;
use Alimarchal\LaravelChartOfAccounts\Support\AccountRoles;
use Alimarchal\LaravelChartOfAccounts\Support\CompanyRule;
use Alimarchal\LaravelChartOfAccounts\Support\CurrentBranch;
use Alimarchal\LaravelChartOfAccounts\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Money received from customers and paid to suppliers, and the allocations that settle invoices and bills — with a
 * payment, or with a credit / debit note of the same party.
 *
 * A payment is posted when it is recorded (the bank account against the party's control account) and numbered
 * (RCT-… / PAY-…). It can be allocated to documents at once, later, or auto-allocated oldest-due first; what is not
 * allocated stays on the party's account as an unapplied payment.
 */
class PartyPaymentService
{
    public function __construct(
        private readonly JournalEntryService $journals,
        private readonly DocumentNumberService $numbers,
        private readonly PartyDocumentService $documents,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validate(array $input): array
    {
        if (isset($input['allocations'])) {
            $input['allocations'] = self::cleanAllocations((array) $input['allocations']);
        }

        $data = Validator::make($input, [
            'party_id' => ['required', 'integer', CompanyRule::exists('accounting_parties', 'id')->where(fn ($query) => $query->where('is_active', true))],
            'kind' => ['required', Rule::in(['receipt', 'payment'])],
            'payment_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999999'],
            'account_id' => ['required', 'integer', CompanyRule::exists('accounting_chart_of_accounts', 'id')->where(fn ($query) => $query->where('is_group', false)->where('is_active', true)->whereNull('control_type')->whereIn('account_type_id', fn ($sub) => $sub->select('id')->from('accounting_account_types')->where('code', 'ASSET')))],
            'method' => ['nullable', 'string', 'max:20'],
            'reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'branch_id' => ['nullable', 'integer'],
            'is_refund' => ['nullable', 'boolean'],
            // A foreign-currency receipt or payment settles documents in the same currency; the rate defaults to the day's rate.
            'currency_id' => ['nullable', 'integer', Rule::exists('accounting_currencies', 'id')->where(fn ($query) => $query->where('is_active', true))],
            'fx_rate_to_base' => ['nullable', 'numeric', 'gt:0'],
            'auto_allocate' => ['nullable', 'boolean'],
            'allocations' => ['nullable', 'array', 'max:200'],
            'allocations.*.document_id' => ['required', 'integer', CompanyRule::exists('accounting_party_documents', 'id')],
            'allocations.*.amount' => ['required', 'numeric', 'gt:0'],
        ], [
            'account_id.exists' => 'Choose an active bank or cash account of this company.',
        ])->validate();

        $party = Party::query()->findOrFail($data['party_id']);

        if (($data['kind'] === 'receipt' && ! $party->isCustomer()) || ($data['kind'] === 'payment' && ! $party->isSupplier())) {
            throw new AccountingException($data['kind'] === 'receipt' ? "{$party->name} is not a customer." : "{$party->name} is not a supplier.");
        }

        if (! empty($data['is_refund']) && (! empty($data['allocations']) || ! empty($data['auto_allocate']))) {
            throw new AccountingException('A refund pays back an unapplied credit or payment: it is not allocated to documents.');
        }

        return $data;
    }

    /**
     * Drops the blank rows of an allocation form (documents left without an amount).
     *
     * @param  array<int|string, mixed>  $allocations
     * @return list<mixed>
     */
    public static function cleanAllocations(array $allocations): array
    {
        return array_values(array_filter($allocations, fn ($row) => ! is_array($row) || (float) ($row['amount'] ?? 0) > 0));
    }

    /**
     * @param  array<string, mixed>  $data  validated
     */
    public function create(array $data): PartyPayment
    {
        $payment = DB::transaction(function () use ($data): PartyPayment {
            $party = Party::query()->findOrFail($data['party_id']);

            // The same receipt/payment sent twice (double click, refresh, retried request) is recognised and refused. Needs a reference to be certain.
            if (! empty($data['reference']) && PartyPayment::query()->where('party_id', $party->id)->where('kind', $data['kind'])->where('status', 'posted')
                ->whereDate('payment_date', $data['payment_date'])->where('reference', $data['reference'])->where('amount', Money::fromCents(Money::toCents((string) $data['amount'])))->exists()) {
                throw new AccountingException("A {$data['kind']} from {$party->name} for the same amount, date and reference ({$data['reference']}) is already posted: it was probably submitted twice.");
            }

            $receipt = $data['kind'] === 'receipt';
            $refund = ! empty($data['is_refund']);
            $currencyId = ! empty($data['currency_id']) && ! Currency::query()->whereKey($data['currency_id'])->value('is_base') ? (int) $data['currency_id'] : null;

            if ($refund && $currencyId !== null) {
                throw new AccountingException('A refund is made in the base currency.');
            }

            $side = $receipt ? 'receivable' : 'payable';

            // A refund pays back what the party is owed and has not used: unapplied credit notes and payments, as of the day.
            if ($refund) {
                $open = app(PartyLedgerService::class)->openItems($party, $side, (string) $data['payment_date']);
                $refundable = array_sum(array_map(fn (array $credit) => Money::toCents($credit['open']), $open['credits']));

                if (Money::toCents((string) $data['amount']) > $refundable) {
                    throw new AccountingException('The refund of '.Money::fromCents(Money::toCents((string) $data['amount']))." is more than {$party->name} has unapplied: ".Money::fromCents($refundable).'.');
                }
            }

            $number = $this->numbers->next($refund ? ($receipt ? 'rct_refund' : 'pay_refund') : $data['kind'], (int) substr((string) $data['payment_date'], 0, 4));
            $control = $this->documents->controlAccount($party, $receipt ? 'receivables' : 'payables');
            $amount = Money::fromCents(Money::toCents((string) $data['amount']));
            $branchId = CurrentBranch::resolve(array_key_exists('branch_id', $data) ? $data['branch_id'] : CurrentBranch::defaultId());
            $entry = $this->journals->create([
                'branch_id' => $branchId,
                'entry_date' => $data['payment_date'],
                'origin_module' => $receipt ? 'receivables' : 'payables',
                'reference' => $number,
                'source_document_type' => $data['kind'],
                'source_document_number' => $number,
                'source_document_date' => $data['payment_date'],
                'description' => ($refund ? 'Refund' : ($receipt ? 'Receipt' : 'Payment'))." {$number} — {$party->name}",
                // Money in debits the bank; a refund goes the other way round: to a customer, the bank pays out against the receivable; from a supplier, the bank receives against the payable.
                'currency_id' => $currencyId,
                'fx_rate_to_base' => $currencyId === null ? null : ($data['fx_rate_to_base'] ?? null),
                'lines' => [
                    ['chart_of_account_id' => ($receipt xor $refund) ? $data['account_id'] : $control->id, 'debit' => $amount, 'description' => $data['reference'] ?? null],
                    ['chart_of_account_id' => ($receipt xor $refund) ? $control->id : $data['account_id'], 'credit' => $amount, 'description' => $data['reference'] ?? null],
                ],
                'auto_post' => true,
                'system_generated' => true,
            ]);

            $payment = new PartyPayment(['branch_id' => $entry->branch_id, 'party_id' => $party->id, 'kind' => $data['kind'], 'payment_date' => $data['payment_date'], 'amount' => $amount, 'account_id' => $data['account_id'], 'method' => $data['method'] ?? null, 'reference' => $data['reference'] ?? null, 'notes' => $data['notes'] ?? null]);
            $payment->forceFill([
                'number' => $number, 'status' => 'posted', 'journal_entry_id' => $entry->id, 'is_refund' => $refund,
                'currency_id' => $currencyId, 'fx_rate_to_base' => $currencyId === null ? null : $entry->fx_rate_to_base,
                // What the party's account moved by in the base currency: the base amount of the control line.
                'base_amount' => Money::fromCents((int) round(DB::table('accounting_journal_entry_lines')->where('journal_entry_id', $entry->id)->where('chart_of_account_id', $control->id)
                    ->selectRaw('COALESCE(SUM(base_debit), 0) + COALESCE(SUM(base_credit), 0) as base')->value('base') * 100)),
            ])->save();
            AccountingAuditLog::record($payment, 'PARTY_PAYMENT_POSTED', null, ['number' => $number, 'amount' => $amount, 'party_id' => $party->id, 'journal_entry_id' => $entry->id]);

            if (! empty($data['allocations'])) {
                $this->allocate($payment, $data['allocations']);
            } elseif (! empty($data['auto_allocate'])) {
                $this->autoAllocate($payment);
            }

            return $payment->refresh();
        });

        $this->notify($payment);

        return $payment;
    }

    /**
     * The customer's WhatsApp message for a receipt (accounting.whatsapp.notifications.receipt names the template). It is sent after the
     * receipt is saved and never stops it: a missing phone number, WhatsApp being off or Meta refusing the message only leaves a record.
     */
    private function notify(PartyPayment $payment): void
    {
        $key = config('accounting.whatsapp.notifications.receipt');

        if ($payment->kind !== 'receipt' || $payment->is_refund || ! is_string($key) || $key === '' || ! config('accounting.whatsapp.enabled')) {
            return;
        }

        try {
            $party = Party::query()->find($payment->party_id);

            if ($party === null || blank($party->phone)) {
                return;
            }

            $values = [
                'party' => $party->name, 'name' => $party->name, 'student' => $party->name, 'customer' => $party->name,
                'amount' => number_format((float) $payment->amount, 2), 'receipt' => (string) $payment->number, 'receipt_no' => (string) $payment->number, 'number' => (string) $payment->number,
                'date' => Carbon::parse($payment->payment_date)->format('j M Y'), 'reference' => (string) ($payment->reference ?? '-'), 'method' => (string) ($payment->method ?? '-'),
            ];
            $names = (array) config("accounting.whatsapp.templates.{$key}.parameters", []);
            $parameters = array_map(fn ($name) => $values[(string) $name] ?? '-', $names);
            $whatsapp = app(WhatsAppService::class);

            config('accounting.whatsapp.queue')
                ? $whatsapp->queueTemplate((string) $party->phone, $key, $parameters, null, $payment)
                : $whatsapp->template((string) $party->phone, $key, $parameters, null, $payment);
        } catch (\Throwable $exception) {
            Log::warning('WhatsApp receipt message not sent', ['payment' => $payment->id, 'error' => $exception->getMessage()]);
        }
    }

    /**
     * Settle invoices / bills with a payment.
     *
     * @param  list<array{document_id: int, amount: int|float|string}>  $allocations
     */
    public function allocate(PartyPayment $payment, array $allocations): PartyPayment
    {
        return DB::transaction(function () use ($payment, $allocations): PartyPayment {
            $payment = PartyPayment::query()->lockForUpdate()->findOrFail($payment->id);

            if ($payment->status !== 'posted') {
                throw new AccountingException('A voided payment cannot be allocated.');
            }

            if ($payment->is_refund) {
                throw new AccountingException('A refund is not allocated to documents.');
            }

            $remaining = Money::toCents((string) $payment->amount) - Money::toCents((string) PartyAllocation::query()->where('payment_id', $payment->id)->sum('amount'));
            $kind = $payment->kind === 'receipt' ? 'invoice' : 'bill';

            foreach ($allocations as $row) {
                $cents = Money::toCents((string) $row['amount']);
                $document = PartyDocument::query()->lockForUpdate()->findOrFail($row['document_id']);
                $this->assertAllocatable($document, $payment->party_id, $kind, $cents, $payment->currency_id);
                $openBefore = Money::toCents($this->documents->openAmount($document));
                $leftBefore = $remaining;

                if ($cents > $remaining) {
                    throw new AccountingException("{$payment->number} has only ".Money::fromCents($remaining).' left to allocate.');
                }

                $remaining -= $cents;
                $allocation = PartyAllocation::query()->create(['party_id' => $payment->party_id, 'document_id' => $document->id, 'payment_id' => $payment->id, 'amount' => Money::fromCents($cents), 'allocated_on' => max($payment->payment_date, $document->issue_date)->toDateString()]);
                $this->settleExchange($allocation, $payment->party_id, $payment->kind === 'receipt', $document, $openBefore, $cents, Money::toCents($payment->base_amount ?? $payment->amount), Money::toCents($payment->amount), $leftBefore);
            }

            AccountingAuditLog::record($payment, 'PARTY_PAYMENT_ALLOCATED', null, ['allocations' => count($allocations)]);

            return $payment->refresh();
        });
    }

    /**
     * Oldest due date first, as far as the payment goes.
     */
    public function autoAllocate(PartyPayment $payment): PartyPayment
    {
        $kind = $payment->kind === 'receipt' ? 'invoice' : 'bill';
        $remaining = Money::toCents((string) $payment->amount) - Money::toCents((string) PartyAllocation::query()->where('payment_id', $payment->id)->sum('amount'));
        $plan = [];

        foreach (PartyDocument::query()->where('party_id', $payment->party_id)->where('kind', $kind)->where('status', 'posted')->orderBy('due_date')->orderBy('id')->get() as $document) {
            if ($remaining <= 0) {
                break;
            }

            $open = Money::toCents($this->documents->openAmount($document));
            $take = min($open, $remaining);

            if ($take > 0) {
                $plan[] = ['document_id' => $document->id, 'amount' => Money::fromCents($take)];
                $remaining -= $take;
            }
        }

        return $plan === [] ? $payment : $this->allocate($payment, $plan);
    }

    /**
     * Settle invoices (or bills) with a credit (or debit) note of the same party.
     *
     * @param  list<array{document_id: int, amount: int|float|string}>  $allocations
     */
    public function applyCredit(PartyDocument $credit, array $allocations): PartyDocument
    {
        return DB::transaction(function () use ($credit, $allocations): PartyDocument {
            $credit = PartyDocument::query()->lockForUpdate()->findOrFail($credit->id);

            if ($credit->status !== 'posted' || in_array($credit->kind, PartyDocument::RAISING, true)) {
                throw new AccountingException('Only a posted credit or debit note can be applied.');
            }

            $remaining = Money::toCents($this->documents->openAmount($credit));
            $kind = $credit->kind === 'credit_note' ? 'invoice' : 'bill';

            foreach ($allocations as $row) {
                $cents = Money::toCents((string) $row['amount']);
                $document = PartyDocument::query()->lockForUpdate()->findOrFail($row['document_id']);
                $this->assertAllocatable($document, $credit->party_id, $kind, $cents, $credit->currency_id);
                $openBefore = Money::toCents($this->documents->openAmount($document));
                $leftBefore = $remaining;

                if ($cents > $remaining) {
                    throw new AccountingException("{$credit->number} has only ".Money::fromCents($remaining).' left to apply.');
                }

                $remaining -= $cents;
                $allocation = PartyAllocation::query()->create(['party_id' => $credit->party_id, 'document_id' => $document->id, 'credit_document_id' => $credit->id, 'amount' => Money::fromCents($cents), 'allocated_on' => max($credit->issue_date, $document->issue_date)->toDateString()]);
                $this->settleExchange($allocation, $credit->party_id, $credit->kind === 'credit_note', $document, $openBefore, $cents, Money::toCents($credit->base_total ?? $credit->total), Money::toCents($credit->total), $leftBefore);
            }

            AccountingAuditLog::record($credit, 'PARTY_CREDIT_APPLIED', null, ['allocations' => count($allocations)]);

            return $credit->refresh();
        });
    }

    /**
     * Release one allocation (the amount becomes open again).
     */
    public function unallocate(PartyAllocation $allocation): void
    {
        DB::transaction(function () use ($allocation): void {
            $this->reverseExchange($allocation);
            AccountingAuditLog::record($allocation, 'PARTY_ALLOCATION_REMOVED', ['document_id' => $allocation->document_id, 'amount' => $allocation->amount]);
            $allocation->delete();
        });
    }

    /**
     * Void a payment: its entry is reversed and its allocations released.
     */
    public function void(PartyPayment $payment): PartyPayment
    {
        return DB::transaction(function () use ($payment): PartyPayment {
            $payment = PartyPayment::query()->lockForUpdate()->findOrFail($payment->id);

            if ($payment->status !== 'posted') {
                throw new AccountingException('The payment is already voided.');
            }

            if ($payment->journal_entry_id !== null) {
                $this->journals->reverse(JournalEntry::query()->findOrFail($payment->journal_entry_id), "Void of {$payment->number}");
            }

            foreach (PartyAllocation::query()->where('payment_id', $payment->id)->get() as $allocation) {
                $this->reverseExchange($allocation);
            }

            PartyAllocation::query()->where('payment_id', $payment->id)->delete();
            $payment->forceFill(['status' => 'void', 'voided_on' => now()->toDateString()])->save();
            AccountingAuditLog::record($payment, 'PARTY_PAYMENT_VOIDED', null, ['number' => $payment->number]);

            return $payment->refresh();
        });
    }

    /**
     * What is left of a payment after its allocations.
     */
    public function unapplied(PartyPayment $payment): string
    {
        if ($payment->is_refund) {
            return Money::fromCents(0);
        }

        return Money::fromCents(Money::toCents((string) $payment->amount) - Money::toCents((string) PartyAllocation::query()->where('payment_id', $payment->id)->sum('amount')));
    }

    /**
     * The realised exchange difference of an allocation between two foreign-currency items (or one foreign item and the base currency's
     * own): what the settling side is worth in the base currency against what the document it settles was booked at. A gain (receivables:
     * paid at a higher rate than invoiced; payables: paid at a lower rate than billed) debits the control account and credits the
     * exchange account; a loss does the reverse. Same-currency base documents have no difference and book nothing.
     */
    private function settleExchange(PartyAllocation $allocation, int $partyId, bool $receivable, PartyDocument $document, int $openBefore, int $cents, int $sourceBase, int $sourceTotal, int $sourceLeftBefore): void
    {
        $documentBase = Money::toCents($document->base_total ?? $document->total);
        $documentTotal = Money::toCents($document->total);
        $documentSlice = Money::share($documentBase, $documentTotal, $openBefore) - Money::share($documentBase, $documentTotal, $openBefore - $cents);
        $sourceSlice = Money::share($sourceBase, $sourceTotal, $sourceLeftBefore) - Money::share($sourceBase, $sourceTotal, $sourceLeftBefore - $cents);
        $gain = $receivable ? $sourceSlice - $documentSlice : $documentSlice - $sourceSlice;

        if ($gain === 0) {
            return;
        }

        $fx = AccountRoles::account('fx_gain_loss') ?? throw new AccountingException('Set the exchange gain or loss account (Account roles) to settle foreign-currency documents.');
        $party = Party::query()->findOrFail($partyId);
        $control = $this->documents->controlAccount($party, $receivable ? 'receivables' : 'payables');
        $amount = Money::fromCents(abs($gain));
        $date = Carbon::parse($allocation->allocated_on)->toDateString();
        $entry = $this->journals->create([
            'branch_id' => $document->branch_id,
            'entry_date' => $date,
            'origin_module' => $receivable ? 'receivables' : 'payables',
            'reference' => $document->number,
            'description' => "Exchange difference on {$document->number} — {$party->name}",
            'lines' => [
                ['chart_of_account_id' => $gain > 0 ? $control->id : $fx->id, 'debit' => $amount, 'credit' => 0],
                ['chart_of_account_id' => $gain > 0 ? $fx->id : $control->id, 'debit' => 0, 'credit' => $amount],
            ],
            'auto_post' => true,
            'system_generated' => true,
        ]);
        $allocation->forceFill(['fx_gain_loss' => Money::fromCents($gain), 'fx_entry_id' => $entry->id])->save();
        AccountingAuditLog::record($allocation, 'PARTY_EXCHANGE_DIFFERENCE', null, ['document_id' => $document->id, 'gain_loss' => Money::fromCents($gain), 'journal_entry_id' => $entry->id]);
    }

    /** Take an allocation's exchange difference back out of the books (the allocation is being released). */
    private function reverseExchange(PartyAllocation $allocation): void
    {
        if ($allocation->fx_entry_id === null) {
            return;
        }

        $entry = JournalEntry::query()->find($allocation->fx_entry_id);

        if ($entry !== null && $entry->reversed_by_entry_id === null) {
            $this->journals->reverse($entry, 'Reversal of exchange difference');
        }
    }

    private function assertAllocatable(PartyDocument $document, int $partyId, string $kind, int $cents, ?int $currencyId = null): void
    {
        if ((int) $document->currency_id !== (int) $currencyId) {
            throw new AccountingException("Document {$document->number} is in another currency: a payment or credit note settles documents in its own currency.");
        }

        if ($document->party_id !== $partyId || $document->kind !== $kind || $document->status !== 'posted') {
            throw new AccountingException("Document {$document->number} cannot be settled here: it must be a posted {$kind} of the same party.");
        }

        if ($cents > Money::toCents($this->documents->openAmount($document))) {
            throw new AccountingException("Document {$document->number} has only {$this->documents->openAmount($document)} open.");
        }
    }
}
