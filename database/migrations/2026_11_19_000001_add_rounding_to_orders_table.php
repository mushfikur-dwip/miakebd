<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A till bill is always a whole taka, rounded UP (55.50 → 56). `rounding` is
 * the amount added to get there (0.50), printed on the receipt as
 * "Adjustment". Older orders keep 0.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('orders', 'rounding')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->decimal('rounding', 19, 6)->default(0)->after('discount');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'rounding')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropColumn('rounding');
            });
        }
    }
};
