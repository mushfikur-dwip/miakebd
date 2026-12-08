<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sold beyond stock (2026-10-31): how many units of a sale's line were not
 * covered by stock when the sale took them. Written by StockGuard::settle()
 * on a sale's own rows and kept as history; 0 on every other movement.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('stocks', 'beyond_stock')) {
            Schema::table('stocks', function (Blueprint $table) {
                $table->unsignedInteger('beyond_stock')->default(0)->after('quantity');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('stocks', 'beyond_stock')) {
            Schema::table('stocks', function (Blueprint $table) {
                $table->dropColumn('beyond_stock');
            });
        }
    }
};
