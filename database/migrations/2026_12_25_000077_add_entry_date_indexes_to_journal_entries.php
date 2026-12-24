<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The journal list is sorted by date for a company (or some of its branches) with any status, which no index served: every page
 * sorted the whole journal.
 */
return new class extends Migration
{
    private const INDEXES = [
        'acct_journals_company_date_idx' => ['company_id', 'entry_date'],
        'acct_journals_branch_date_idx' => ['company_id', 'branch_id', 'entry_date'],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $columns) {
            if (! Schema::hasIndex('accounting_journal_entries', $name)) {
                Schema::table('accounting_journal_entries', fn (Blueprint $table) => $table->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            if (Schema::hasIndex('accounting_journal_entries', $name)) {
                Schema::table('accounting_journal_entries', fn (Blueprint $table) => $table->dropIndex($name));
            }
        }
    }
};
