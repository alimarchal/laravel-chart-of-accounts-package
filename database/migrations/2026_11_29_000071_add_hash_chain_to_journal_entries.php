<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('accounting_journal_entries', 'chain_seq')) {
            return;
        }

        Schema::table('accounting_journal_entries', function (Blueprint $table): void {
            $table->unsignedBigInteger('chain_seq')->nullable();
            $table->char('previous_hash', 64)->nullable();
            $table->char('entry_hash', 64)->nullable();
            $table->unique(['company_id', 'chain_seq'], 'acct_je_chain_unique');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('accounting_journal_entries', 'chain_seq')) {
            return;
        }

        Schema::table('accounting_journal_entries', function (Blueprint $table): void {
            $table->dropUnique('acct_je_chain_unique');
            $table->dropColumn(['chain_seq', 'previous_hash', 'entry_hash']);
        });
    }
};
