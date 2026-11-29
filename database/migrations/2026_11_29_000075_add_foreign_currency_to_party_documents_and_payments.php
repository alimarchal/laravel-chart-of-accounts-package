<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('accounting_party_documents', 'currency_id')) {
            Schema::table('accounting_party_documents', function (Blueprint $table): void {
                $table->foreignId('currency_id')->nullable()->constrained('accounting_currencies', indexName: 'acct_pdoc_currency_fk')->restrictOnDelete();
                $table->decimal('fx_rate_to_base', 18, 8)->nullable();
                $table->decimal('base_total', 18, 2)->nullable();
            });

            // Everything so far is in the base currency: its base total is its total.
            DB::table('accounting_party_documents')->update(['base_total' => DB::raw('total')]);
        }

        if (! Schema::hasColumn('accounting_party_payments', 'currency_id')) {
            Schema::table('accounting_party_payments', function (Blueprint $table): void {
                $table->foreignId('currency_id')->nullable()->constrained('accounting_currencies', indexName: 'acct_ppay_currency_fk')->restrictOnDelete();
                $table->decimal('fx_rate_to_base', 18, 8)->nullable();
                $table->decimal('base_amount', 18, 2)->nullable();
            });

            DB::table('accounting_party_payments')->update(['base_amount' => DB::raw('amount')]);
        }

        if (! Schema::hasColumn('accounting_party_allocations', 'fx_entry_id')) {
            Schema::table('accounting_party_allocations', function (Blueprint $table): void {
                $table->decimal('fx_gain_loss', 18, 2)->default(0);
                $table->foreignId('fx_entry_id')->nullable()->constrained('accounting_journal_entries', indexName: 'acct_palloc_fx_entry_fk')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        $sqlite = Schema::getConnection()->getDriverName() === 'sqlite';

        foreach ([['accounting_party_allocations', 'fx_entry_id', 'acct_palloc_fx_entry_fk', ['fx_gain_loss']], ['accounting_party_payments', 'currency_id', 'acct_ppay_currency_fk', ['fx_rate_to_base', 'base_amount']], ['accounting_party_documents', 'currency_id', 'acct_pdoc_currency_fk', ['fx_rate_to_base', 'base_total']]] as [$table, $column, $foreign, $others]) {
            if (! Schema::hasColumn($table, $column)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($column, $foreign, $others, $sqlite): void {
                // SQLite cannot drop a foreign key by name: it rebuilds the table without the one named by column.
                $blueprint->dropForeign($sqlite ? [$column] : $foreign);
                $blueprint->dropColumn([$column, ...$others]);
            });
        }
    }
};
