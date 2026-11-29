<?php

namespace Alimarchal\LaravelChartOfAccounts\Database\Objects;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MySqlAccountingDatabaseObjects implements AccountingDatabaseObjects
{
    public function sync(): void
    {
        $this->createAuditTriggers();
        $this->createImmutabilityTriggers();
        $this->createBalanceGuards();
        $this->createChartGuards();
        $this->createViews();
    }

    public function drop(): void
    {
        DB::statement('DROP VIEW IF EXISTS vw_accounting_income_statement');
        DB::statement('DROP VIEW IF EXISTS vw_accounting_balance_sheet');
        DB::statement('DROP VIEW IF EXISTS vw_accounting_trial_balance');
        DB::statement('DROP VIEW IF EXISTS vw_accounting_general_ledger');
        foreach ($this->auditedTables() as $table) {
            DB::statement("DROP TRIGGER IF EXISTS {$table}_audit_insert");
            DB::statement("DROP TRIGGER IF EXISTS {$table}_audit_update");
            DB::statement("DROP TRIGGER IF EXISTS {$table}_audit_delete");
        }
        foreach ([...$this->immutabilityTriggers(), ...$this->chartGuardTriggers()] as $trigger) {
            DB::statement("DROP TRIGGER IF EXISTS {$trigger}");
        }
    }

    /**
     * JSON_OBJECT('col', ROW.col, ...) over every column of the table, so the audit trail
     * records the full before/after state, not just the id.
     */
    protected function jsonRow(string $table, string $row): string
    {
        $pairs = collect(Schema::getColumnListing($table))
            ->map(fn (string $column) => "'{$column}', {$row}.`{$column}`")
            ->implode(', ');

        return "JSON_OBJECT({$pairs})";
    }

    /**
     * Double entry at the database layer: an entry cannot become posted unless it has two lines and its debits equal its credits (in
     * the entry's currency and in the base currency), and every line has exactly one side greater than zero. The application checks the
     * same with friendlier messages; this is what stops a direct write. Lines of a posted entry are immutable, so the balance holds for good.
     * (Triggers rather than CHECK constraints: they behave the same on every MySQL and MariaDB version.)
     */
    protected function createBalanceGuards(): void
    {
        $sum = fn (string $column) => "(SELECT COALESCE(SUM({$column}), 0) FROM accounting_journal_entry_lines WHERE journal_entry_id = NEW.id)";

        DB::unprepared("CREATE TRIGGER acct_journals_balance_guard BEFORE UPDATE ON accounting_journal_entries FOR EACH ROW BEGIN
            IF NEW.status = 'posted' AND OLD.status <> 'posted' AND (
                (SELECT COUNT(*) FROM accounting_journal_entry_lines WHERE journal_entry_id = NEW.id) < 2
                OR {$sum('debit')} <> {$sum('credit')}
                OR {$sum('base_debit')} <> {$sum('base_credit')}
            ) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A journal entry can only be posted when it has at least two lines and its debits equal its credits.'; END IF;
        END");

        $shape = 'NOT ((NEW.debit > 0 AND NEW.credit = 0) OR (NEW.credit > 0 AND NEW.debit = 0))';
        $message = "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A journal line must have either a debit or a credit greater than zero, not both and not neither.'";
        DB::unprepared("CREATE TRIGGER acct_lines_shape_guard_insert BEFORE INSERT ON accounting_journal_entry_lines FOR EACH ROW BEGIN
            IF {$shape} THEN {$message}; END IF;
        END");
        DB::unprepared("CREATE TRIGGER acct_lines_shape_guard_update BEFORE UPDATE ON accounting_journal_entry_lines FOR EACH ROW BEGIN
            IF {$shape} THEN {$message}; END IF;
        END");
    }

    /**
     * @return array<int, string>
     */
    protected function immutabilityTriggers(): array
    {
        return [
            'acct_journals_posted_guard_update',
            'acct_journals_posted_guard_delete',
            'acct_lines_posted_guard_insert',
            'acct_lines_posted_guard_update',
            'acct_lines_posted_guard_delete',
            'acct_journals_balance_guard',
            'acct_lines_shape_guard_insert',
            'acct_lines_shape_guard_update',
        ];
    }

    /**
     * Posted journal entries (and their lines) are immutable at the database layer. Only the
     * reversal / closing / reconciliation bookkeeping columns may still change.
     */
    protected function createImmutabilityTriggers(): void
    {
        foreach ($this->immutabilityTriggers() as $trigger) {
            DB::statement("DROP TRIGGER IF EXISTS {$trigger}");
        }

        $message = "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal entries are immutable; reverse them instead.'";
        $voucher = Schema::hasColumn('accounting_journal_entries', 'voucher_number')
            ? 'OR NOT (NEW.voucher_number <=> OLD.voucher_number) OR NOT (NEW.voucher_type_id <=> OLD.voucher_type_id)'
            : '';
        // A posted entry stays in its branch, as it stays in its company.
        $voucher .= Schema::hasColumn('accounting_journal_entries', 'branch_id') ? ' OR NOT (NEW.branch_id <=> OLD.branch_id)' : '';

        if (Schema::hasColumn('accounting_journal_entries', 'source_document_number')) {
            $voucher .= ' OR NOT (NEW.source_document_type <=> OLD.source_document_type) OR NOT (NEW.source_document_number <=> OLD.source_document_number) OR NOT (NEW.source_document_date <=> OLD.source_document_date) OR NOT (NEW.sourceable_type <=> OLD.sourceable_type) OR NOT (NEW.sourceable_id <=> OLD.sourceable_id)';
        }

        if (Schema::hasColumn('accounting_journal_entries', 'origin_module')) {
            $voucher .= ' OR NOT (NEW.origin_module <=> OLD.origin_module)';
        }
        // The reporting attributes of a posted entry and its lines never change either.
        $voucher .= ' OR NOT (NEW.reference <=> OLD.reference) OR NOT (NEW.description <=> OLD.description) OR NOT (NEW.accounting_period_id <=> OLD.accounting_period_id)';
        $lineColumns = ['cost_center_id', 'description', 'line_no', ...(Schema::hasColumn('accounting_journal_entry_lines', 'tax_code_id') ? ['tax_code_id', 'tax_role', 'tax_rate'] : [])];
        $lineChanges = collect($lineColumns)->map(fn (string $column) => "NOT (NEW.{$column} <=> OLD.{$column})")->implode(' OR ');
        $parentPosted = fn (string $row) => "(SELECT status FROM accounting_journal_entries WHERE id = {$row}.journal_entry_id) = 'posted'";

        DB::unprepared("CREATE TRIGGER acct_journals_posted_guard_update BEFORE UPDATE ON accounting_journal_entries FOR EACH ROW BEGIN
            IF OLD.status = 'posted' AND (NEW.status <> 'posted' OR NEW.entry_date <> OLD.entry_date OR NEW.currency_id <> OLD.currency_id
                OR NEW.company_id <> OLD.company_id
                {$voucher}
                OR NEW.fx_rate_to_base <> OLD.fx_rate_to_base OR NOT (NEW.deleted_at <=> OLD.deleted_at)) THEN {$message}; END IF;
        END");
        DB::unprepared("CREATE TRIGGER acct_journals_posted_guard_delete BEFORE DELETE ON accounting_journal_entries FOR EACH ROW BEGIN
            IF OLD.status = 'posted' THEN {$message}; END IF;
        END");
        DB::unprepared("CREATE TRIGGER acct_lines_posted_guard_insert BEFORE INSERT ON accounting_journal_entry_lines FOR EACH ROW BEGIN
            IF {$parentPosted('NEW')} THEN {$message}; END IF;
        END");
        DB::unprepared("CREATE TRIGGER acct_lines_posted_guard_update BEFORE UPDATE ON accounting_journal_entry_lines FOR EACH ROW BEGIN
            IF {$parentPosted('OLD')} AND (NEW.debit <> OLD.debit OR NEW.credit <> OLD.credit
                OR NEW.base_debit <> OLD.base_debit OR NEW.base_credit <> OLD.base_credit
                OR NEW.chart_of_account_id <> OLD.chart_of_account_id OR NEW.journal_entry_id <> OLD.journal_entry_id
                OR {$lineChanges}) THEN {$message}; END IF;
        END");
        DB::unprepared("CREATE TRIGGER acct_lines_posted_guard_delete BEFORE DELETE ON accounting_journal_entry_lines FOR EACH ROW BEGIN
            IF {$parentPosted('OLD')} THEN {$message}; END IF;
        END");
    }

    /**
     * @return array<int, string>
     */
    protected function chartGuardTriggers(): array
    {
        return [
            'acct_coa_guard_insert',
            'acct_coa_guard_update',
            'acct_lines_company_guard_insert',
            'acct_lines_company_guard_update',
            'acct_journals_group_guard',
        ];
    }

    /**
     * Chart-of-accounts integrity at the database layer (the application enforces the same rules with
     * friendlier messages): parents are group accounts of the same type and company, no cycles, the
     * meaning of an account with journal lines cannot change, groups with children stay groups,
     * journal lines stay in their entry's company, and only posting accounts can be posted to.
     */
    protected function createChartGuards(): void
    {
        // Created once the multi-company migration has added company_id.
        if (! Schema::hasColumn('accounting_chart_of_accounts', 'company_id')) {
            return;
        }

        foreach ($this->chartGuardTriggers() as $trigger) {
            DB::statement("DROP TRIGGER IF EXISTS {$trigger}");
        }

        $fail = fn (string $message) => "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}'";
        $parentCheck = "IF NEW.parent_id IS NOT NULL AND NOT EXISTS (
                SELECT 1 FROM accounting_chart_of_accounts p
                WHERE p.id = NEW.parent_id AND p.is_group = 1 AND p.account_type_id = NEW.account_type_id AND p.company_id <=> NEW.company_id
            ) THEN {$fail('The parent account must be a group account of the same type and company.')}; END IF;";

        DB::unprepared("CREATE TRIGGER acct_coa_guard_insert BEFORE INSERT ON accounting_chart_of_accounts FOR EACH ROW BEGIN
            {$parentCheck}
        END");

        DB::unprepared("CREATE TRIGGER acct_coa_guard_update BEFORE UPDATE ON accounting_chart_of_accounts FOR EACH ROW BEGIN
            DECLARE cursor_id BIGINT UNSIGNED;
            DECLARE depth INT DEFAULT 0;

            IF NOT (NEW.company_id <=> OLD.company_id) THEN {$fail('An account cannot move to another company.')}; END IF;

            IF (NEW.account_type_id <> OLD.account_type_id OR NEW.normal_balance <> OLD.normal_balance OR NEW.is_group <> OLD.is_group)
                AND EXISTS (SELECT 1 FROM accounting_journal_entry_lines WHERE chart_of_account_id = OLD.id) THEN
                {$fail('An account with journal lines: its type, normal balance and group flag cannot change.')};
            END IF;

            IF OLD.is_group = 1 AND NEW.is_group = 0 AND EXISTS (SELECT 1 FROM accounting_chart_of_accounts WHERE parent_id = OLD.id) THEN
                {$fail('A group account with child accounts cannot become a posting account.')};
            END IF;

            IF NEW.account_type_id <> OLD.account_type_id
                AND EXISTS (SELECT 1 FROM accounting_chart_of_accounts WHERE parent_id = OLD.id AND account_type_id <> NEW.account_type_id) THEN
                {$fail('Child accounts must have the same type as their group.')};
            END IF;

            {$parentCheck}

            IF NOT (NEW.parent_id <=> OLD.parent_id) THEN
                SET cursor_id = NEW.parent_id;
                WHILE cursor_id IS NOT NULL AND depth < 1000 DO
                    IF cursor_id = NEW.id THEN
                        {$fail('An account cannot be placed under itself or one of its own sub-accounts.')};
                    END IF;
                    SET cursor_id = (SELECT parent_id FROM accounting_chart_of_accounts WHERE id = cursor_id);
                    SET depth = depth + 1;
                END WHILE;
            END IF;
        END");

        $lineCompany = fn () => "IF NOT ((SELECT company_id FROM accounting_chart_of_accounts WHERE id = NEW.chart_of_account_id)
                <=> (SELECT company_id FROM accounting_journal_entries WHERE id = NEW.journal_entry_id)) THEN
                {$fail('A journal line must use an account of its entry company.')};
            END IF;";

        DB::unprepared("CREATE TRIGGER acct_lines_company_guard_insert BEFORE INSERT ON accounting_journal_entry_lines FOR EACH ROW BEGIN
            {$lineCompany()}
        END");
        DB::unprepared("CREATE TRIGGER acct_lines_company_guard_update BEFORE UPDATE ON accounting_journal_entry_lines FOR EACH ROW BEGIN
            IF NEW.chart_of_account_id <> OLD.chart_of_account_id OR NEW.journal_entry_id <> OLD.journal_entry_id THEN
                {$lineCompany()}
            END IF;
        END");

        DB::unprepared("CREATE TRIGGER acct_journals_group_guard BEFORE UPDATE ON accounting_journal_entries FOR EACH ROW BEGIN
            IF NEW.status = 'posted' AND OLD.status <> 'posted' AND EXISTS (
                SELECT 1 FROM accounting_journal_entry_lines l
                JOIN accounting_chart_of_accounts a ON a.id = l.chart_of_account_id
                WHERE l.journal_entry_id = NEW.id AND a.is_group = 1
            ) THEN {$fail('Journal lines can only post to posting (non-group) accounts.')}; END IF;
        END");
    }

    protected function createAuditTriggers(): void
    {
        foreach ($this->auditedTables() as $table) {
            DB::statement("DROP TRIGGER IF EXISTS {$table}_audit_insert");
            DB::statement("DROP TRIGGER IF EXISTS {$table}_audit_update");
            DB::statement("DROP TRIGGER IF EXISTS {$table}_audit_delete");

            $new = $this->jsonRow($table, 'NEW');
            $old = $this->jsonRow($table, 'OLD');

            $newCompany = $this->companyOf($table, 'NEW');
            $oldCompany = $this->companyOf($table, 'OLD');

            DB::unprepared("CREATE TRIGGER {$table}_audit_insert AFTER INSERT ON {$table} FOR EACH ROW INSERT INTO accounting_audit_logs (company_id, table_name, record_id, action, new_values, metadata, created_at) VALUES ({$newCompany}, '{$table}', NEW.id, 'insert', {$new}, JSON_OBJECT('source', 'database_trigger'), NOW())");
            DB::unprepared("CREATE TRIGGER {$table}_audit_update AFTER UPDATE ON {$table} FOR EACH ROW INSERT INTO accounting_audit_logs (company_id, table_name, record_id, action, old_values, new_values, metadata, created_at) VALUES ({$newCompany}, '{$table}', NEW.id, 'update', {$old}, {$new}, JSON_OBJECT('source', 'database_trigger'), NOW())");
            DB::unprepared("CREATE TRIGGER {$table}_audit_delete AFTER DELETE ON {$table} FOR EACH ROW INSERT INTO accounting_audit_logs (company_id, table_name, record_id, action, old_values, metadata, created_at) VALUES ({$oldCompany}, '{$table}', OLD.id, 'delete', {$old}, JSON_OBJECT('source', 'database_trigger'), NOW())");
        }
    }

    /**
     * SQL for the company an audited row belongs to: its own company_id, its journal entry's for
     * lines, NULL for shared tables (currencies).
     */
    protected function companyOf(string $table, string $row): string
    {
        return match ($table) {
            'accounting_currencies' => 'NULL',
            'accounting_journal_entry_lines' => "(SELECT company_id FROM accounting_journal_entries WHERE id = {$row}.journal_entry_id)",
            default => "{$row}.company_id",
        };
    }

    /**
     * @return array<int, string>
     */
    protected function auditedTables(): array
    {
        return [
            'accounting_currencies',
            'accounting_periods',
            'accounting_chart_of_accounts',
            'accounting_journal_entries',
            'accounting_journal_entry_lines',
        ];
    }

    protected function createViews(): void
    {
        DB::statement(str_replace('je.company_id', 'je.company_id'.$this->ledgerDocumentColumns(), <<<'SQL'
            CREATE OR REPLACE VIEW vw_accounting_general_ledger AS
            SELECT
                je.id AS journal_entry_id,
                je.entry_date,
                je.reference,
                je.description AS journal_description,
                je.status,
                coa.id AS account_id,
                coa.account_code,
                coa.account_name,
                jed.line_no,
                jed.debit,
                jed.credit,
                jed.base_debit,
                jed.base_credit,
                jed.description AS line_description,
                cc.code AS cost_center_code,
                cc.name AS cost_center_name,
                c.code AS currency_code,
                je.fx_rate_to_base,
                je.company_id
            FROM accounting_journal_entry_lines jed
            JOIN accounting_journal_entries je ON je.id = jed.journal_entry_id
            JOIN accounting_chart_of_accounts coa ON coa.id = jed.chart_of_account_id
            LEFT JOIN accounting_cost_centers cc ON cc.id = jed.cost_center_id
            LEFT JOIN accounting_currencies c ON c.id = je.currency_id
        SQL));

        DB::statement(<<<'SQL'
            CREATE OR REPLACE VIEW vw_accounting_trial_balance AS
            SELECT
                coa.company_id,
                coa.id AS account_id,
                coa.account_code,
                coa.account_name,
                at.name AS account_type,
                at.report_group,
                coa.normal_balance,
                COALESCE(SUM(CASE WHEN je.status = 'posted' THEN jed.base_debit ELSE 0 END), 0) AS total_debits,
                COALESCE(SUM(CASE WHEN je.status = 'posted' THEN jed.base_credit ELSE 0 END), 0) AS total_credits,
                CASE
                    WHEN coa.normal_balance = 'debit' THEN COALESCE(SUM(CASE WHEN je.status = 'posted' THEN jed.base_debit - jed.base_credit ELSE 0 END), 0)
                    ELSE COALESCE(SUM(CASE WHEN je.status = 'posted' THEN jed.base_credit - jed.base_debit ELSE 0 END), 0)
                END AS balance
            FROM accounting_chart_of_accounts coa
            JOIN accounting_account_types at ON at.id = coa.account_type_id
            LEFT JOIN accounting_journal_entry_lines jed ON jed.chart_of_account_id = coa.id
            LEFT JOIN accounting_journal_entries je ON je.id = jed.journal_entry_id
            WHERE coa.is_active = 1 OR je.id IS NOT NULL
            GROUP BY coa.company_id, coa.id, coa.account_code, coa.account_name, at.name, at.report_group, coa.normal_balance
        SQL);

        DB::statement("CREATE OR REPLACE VIEW vw_accounting_balance_sheet AS SELECT * FROM vw_accounting_trial_balance WHERE report_group = 'BalanceSheet'");
        DB::statement("CREATE OR REPLACE VIEW vw_accounting_income_statement AS SELECT * FROM vw_accounting_trial_balance WHERE report_group = 'IncomeStatement'");
    }

    /**
     * Voucher and source-document columns of the general ledger view, once their migrations have run.
     */
    protected function ledgerDocumentColumns(): string
    {
        $columns = [];

        if (Schema::hasColumn('accounting_journal_entries', 'voucher_number')) {
            $columns[] = 'je.voucher_number';
        }

        if (Schema::hasColumn('accounting_journal_entries', 'source_document_number')) {
            array_push($columns, 'je.source_document_type', 'je.source_document_number', 'je.source_document_date');
        }

        if (Schema::hasColumn('accounting_journal_entries', 'branch_id')) {
            $columns[] = 'je.branch_id';
        }

        return $columns === [] ? '' : ', '.implode(', ', $columns);
    }
}
