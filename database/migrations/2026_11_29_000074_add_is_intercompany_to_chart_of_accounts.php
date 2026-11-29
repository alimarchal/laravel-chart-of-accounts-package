<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('accounting_chart_of_accounts', 'is_intercompany')) {
            return;
        }

        Schema::table('accounting_chart_of_accounts', function (Blueprint $table): void {
            $table->boolean('is_intercompany')->default(false);
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('accounting_chart_of_accounts', 'is_intercompany')) {
            return;
        }

        Schema::table('accounting_chart_of_accounts', function (Blueprint $table): void {
            $table->dropColumn('is_intercompany');
        });
    }
};
