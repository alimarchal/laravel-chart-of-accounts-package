<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('accounting_journal_entries', 'auto_reverse_on')) {
            return;
        }

        Schema::table('accounting_journal_entries', function (Blueprint $table): void {
            $table->date('auto_reverse_on')->nullable();
            $table->index('auto_reverse_on', 'acct_je_auto_reverse_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('accounting_journal_entries', 'auto_reverse_on')) {
            return;
        }

        Schema::table('accounting_journal_entries', function (Blueprint $table): void {
            $table->dropIndex('acct_je_auto_reverse_idx');
            $table->dropColumn('auto_reverse_on');
        });
    }
};
