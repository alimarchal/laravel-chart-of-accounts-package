<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['accounting_party_documents', 'accounting_party_payments'] as $table) {
            if (Schema::hasColumn($table, 'voided_on')) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->date('voided_on')->nullable();
            });

            // Voids made before this column existed: the day the row was last changed is the best record of when.
            foreach (DB::table($table)->where('status', 'void')->get(['id', 'updated_at']) as $row) {
                DB::table($table)->where('id', $row->id)->update(['voided_on' => substr((string) $row->updated_at, 0, 10) ?: null]);
            }
        }
    }

    public function down(): void
    {
        foreach (['accounting_party_documents', 'accounting_party_payments'] as $table) {
            if (Schema::hasColumn($table, 'voided_on')) {
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->dropColumn('voided_on');
                });
            }
        }
    }
};
