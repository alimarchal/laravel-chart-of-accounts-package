<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('accounting_inventory_items', 'valuation_method')) {
            Schema::table('accounting_inventory_items', function (Blueprint $table): void {
                $table->string('valuation_method', 10)->default('average');
            });
        }

        if (! Schema::hasColumn('accounting_party_document_lines', 'item_id')) {
            Schema::table('accounting_party_document_lines', function (Blueprint $table): void {
                $table->foreignId('item_id')->nullable()->constrained('accounting_inventory_items', indexName: 'acct_pdoc_lines_item_fk')->restrictOnDelete();
                $table->foreignId('warehouse_id')->nullable()->constrained('accounting_warehouses', indexName: 'acct_pdoc_lines_wh_fk')->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('accounting_stock_layers')) {
            Schema::create('accounting_stock_layers', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('company_id')->constrained('accounting_companies', indexName: 'acct_layers_company_fk')->restrictOnDelete();
                $table->foreignId('item_id')->constrained('accounting_inventory_items', indexName: 'acct_layers_item_fk')->cascadeOnDelete();
                $table->foreignId('movement_id')->nullable()->constrained('accounting_stock_movements', indexName: 'acct_layers_move_fk')->nullOnDelete();
                $table->date('movement_date');
                $table->decimal('remaining_quantity', 18, 4);
                $table->decimal('remaining_value', 18, 2);
                $table->timestamps();

                $table->index(['item_id', 'movement_date', 'id'], 'acct_layers_fifo_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_stock_layers');

        if (Schema::hasColumn('accounting_party_document_lines', 'item_id')) {
            Schema::table('accounting_party_document_lines', function (Blueprint $table): void {
                // SQLite cannot drop a foreign key by name: it rebuilds the table without the ones named by column.
                $sqlite = Schema::getConnection()->getDriverName() === 'sqlite';
                $table->dropForeign($sqlite ? ['item_id'] : 'acct_pdoc_lines_item_fk');
                $table->dropForeign($sqlite ? ['warehouse_id'] : 'acct_pdoc_lines_wh_fk');
                $table->dropColumn(['item_id', 'warehouse_id']);
            });
        }

        if (Schema::hasColumn('accounting_inventory_items', 'valuation_method')) {
            Schema::table('accounting_inventory_items', function (Blueprint $table): void {
                $table->dropColumn('valuation_method');
            });
        }
    }
};
