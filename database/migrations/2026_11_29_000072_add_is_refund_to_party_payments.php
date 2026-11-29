<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('accounting_party_payments', 'is_refund')) {
            return;
        }

        Schema::table('accounting_party_payments', function (Blueprint $table): void {
            $table->boolean('is_refund')->default(false);
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('accounting_party_payments', 'is_refund')) {
            return;
        }

        Schema::table('accounting_party_payments', function (Blueprint $table): void {
            $table->dropColumn('is_refund');
        });
    }
};
