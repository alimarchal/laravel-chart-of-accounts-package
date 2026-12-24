<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The end of a company's ledger hash chain is kept on a sequence row (key "ledger") that a posting locks. No other table references
 * that row, so locking it cannot deadlock with the foreign key checks of the entries being inserted at the same time.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('accounting_document_sequences', 'head_hash')) {
            return;
        }

        Schema::table('accounting_document_sequences', function (Blueprint $table): void {
            $table->char('head_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('accounting_document_sequences', 'head_hash')) {
            return;
        }

        Schema::table('accounting_document_sequences', function (Blueprint $table): void {
            $table->dropColumn('head_hash');
        });
    }
};
