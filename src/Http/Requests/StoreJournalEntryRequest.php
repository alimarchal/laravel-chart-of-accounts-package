<?php

namespace Alimarchal\LaravelChartOfAccounts\Http\Requests;

use Alimarchal\LaravelChartOfAccounts\Concerns\HasAccountingValidationRules;
use Alimarchal\LaravelChartOfAccounts\Models\ChartOfAccount;
use Alimarchal\LaravelChartOfAccounts\Models\CostCenter;
use Alimarchal\LaravelChartOfAccounts\Models\Currency;
use Alimarchal\LaravelChartOfAccounts\Models\VoucherType;
use Alimarchal\LaravelChartOfAccounts\Support\CompanyRule;
use Alimarchal\LaravelChartOfAccounts\Support\SourceDocuments;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Lines may reference accounts by id (chart_of_account_id) or by code (account_code), cost centers by
 * id or code, and the currency by id or ISO code — so API clients never have to look up internal ids.
 */
class StoreJournalEntryRequest extends FormRequest
{
    use HasAccountingValidationRules;

    protected function prepareForValidation(): void
    {
        $lines = $this->input('lines');

        if (is_array($lines)) {
            // Codes are stored upper-case; legacy lower-case ones are still found.
            $codes = collect($lines)->pluck('account_code')->filter()->unique()->flatMap(fn ($code) => [$code, mb_strtoupper(trim((string) $code))])->unique()->values();
            $accounts = $codes->isEmpty() ? collect() : ChartOfAccount::query()->whereIn('account_code', $codes)->pluck('id', 'account_code');

            $centerCodes = collect($lines)->pluck('cost_center_code')->filter()->unique()->values();
            $centers = $centerCodes->isEmpty() ? collect() : CostCenter::query()->whereIn('code', $centerCodes)->pluck('id', 'code');

            $lines = array_map(function ($line) use ($accounts, $centers) {
                if (! is_array($line)) {
                    return $line;
                }

                if (empty($line['chart_of_account_id']) && ! empty($line['account_code'])) {
                    $found = $accounts->get($line['account_code']) ?? $accounts->get(mb_strtoupper(trim((string) $line['account_code'])));

                    if ($found !== null) {
                        $line['chart_of_account_id'] = $found;
                        $line['account_code'] = (string) $accounts->search($found);   // the code as stored
                    }
                }

                if (empty($line['cost_center_id']) && ! empty($line['cost_center_code']) && $centers->has($line['cost_center_code'])) {
                    $line['cost_center_id'] = $centers->get($line['cost_center_code']);
                }

                return $line;
            }, $lines);
        }

        $merge = ['auto_post' => $this->boolean('auto_post')];

        if (is_array($lines)) {
            $merge['lines'] = $lines;
        }

        if (! $this->filled('currency_id') && $this->filled('currency_code')) {
            $merge['currency_id'] = Currency::query()->where('code', strtoupper((string) $this->input('currency_code')))->value('id') ?? 0;
        }

        if (! $this->filled('voucher_type_id') && $this->filled('voucher_type_code')) {
            $merge['voucher_type_id'] = VoucherType::query()->where('code', strtoupper((string) $this->input('voucher_type_code')))->value('id') ?? 0;
        }

        $this->merge($merge);
    }

    public function authorize(): bool
    {
        return ($this->user()?->can('journal-entries.create') ?? false) && $this->canAutoPost();
    }

    /**
     * Posting immediately (auto_post) requires the separate "post" permission,
     * so creating/editing drafts and posting them stay segregated duties.
     */
    protected function canAutoPost(): bool
    {
        return ! $this->boolean('auto_post') || ($this->user()?->can('journal-entries.post') ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'entry_date' => ['required', 'date'],
            'auto_reverse_on' => ['nullable', 'date', 'after:entry_date'],
            'branch_id' => ['nullable', 'integer'],
            'voucher_type_id' => ['nullable', 'integer', CompanyRule::exists('accounting_voucher_types', 'id')->where(fn ($query) => $query->where('is_active', true))],
            'voucher_type_code' => ['nullable', 'string', 'max:20'],
            'currency_id' => ['nullable', Rule::exists('accounting_currencies', 'id')->where(fn ($query) => $query->where('is_active', true))],
            'currency_code' => ['nullable', 'string', 'size:3'],
            'fx_rate_to_base' => ['nullable', 'numeric', 'gt:0'],
            'reference' => ['nullable', 'string', 'max:255'],
            ...SourceDocuments::rules(),
            'description' => ['nullable', 'string', 'max:5000'],
            'auto_post' => ['sometimes', 'boolean'],
            'lines' => ['required', 'array', 'min:2', 'max:500'],
            'lines.*.id' => ['nullable', 'integer'],
            'lines.*.chart_of_account_id' => ['required_without:lines.*.account_code', 'nullable', 'integer', CompanyRule::exists('accounting_chart_of_accounts', 'id')->where(fn ($query) => $query->where('is_group', false))],
            'lines.*.account_code' => ['nullable', 'string', CompanyRule::exists('accounting_chart_of_accounts', 'account_code')->where(fn ($query) => $query->where('is_group', false))],
            'lines.*.cost_center_id' => ['nullable', 'integer', CompanyRule::exists('accounting_cost_centers', 'id')->where(fn ($query) => $query->where('is_active', true))],
            'lines.*.cost_center_code' => ['nullable', 'string', CompanyRule::exists('accounting_cost_centers', 'code')->where(fn ($query) => $query->where('is_active', true))],
            'lines.*.debit' => $this->moneyRules(),
            'lines.*.credit' => $this->moneyRules(),
            'lines.*.description' => ['nullable', 'string', 'max:255'],
            'lines.*.tax_code_id' => ['nullable', 'integer', CompanyRule::exists('accounting_tax_codes', 'id')->where(fn ($query) => $query->where('is_active', true))],
            'lines.*.tax_inclusive' => ['nullable', 'boolean'],
            'lines.*.tax_role' => ['nullable', 'in:base,tax'],
            'lines.*.tax_rate' => ['nullable', 'numeric', 'min:0', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'lines.*.chart_of_account_id.required_without' => 'Each line needs a chart_of_account_id or an account_code.',
            'currency_id.exists' => 'The selected currency is invalid or inactive.',
            'voucher_type_id.exists' => 'Choose an active voucher type of this company.',
            'lines.*.chart_of_account_id.exists' => 'Line :position: choose a posting account of this company (group accounts only total their children).',
            'lines.*.account_code.exists' => 'Line :position: choose a posting account of this company (group accounts only total their children).',
        ];
    }

    /**
     * Validated data in the shape JournalEntryService expects (codes resolved to ids).
     *
     * @return array<string, mixed>
     */
    public function journalData(): array
    {
        $data = $this->validated();
        unset($data['currency_code'], $data['voucher_type_code']);

        $data['lines'] = array_map(function (array $line): array {
            unset($line['account_code'], $line['cost_center_code']);

            return $line;
        }, $data['lines']);

        return $data;
    }
}
