<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The amount typed in the Price Sheet's special price box.
 *
 * Null for every product without a typed price, including one whose offer was
 * typed as a percent on the product page. When it is set, the offer's percent
 * is derived from it (App\Support\SpecialPrice), so nothing that reads a price
 * needs to know this column exists. Same precision as selling_price, so a
 * typed amount survives the round trip unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('products', 'special_price')) {
            return;
        }

        Schema::table('products', function (Blueprint $table) {
            $table->decimal('special_price', 19, 6)->unsigned()->nullable()->after('discount');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'special_price')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('special_price');
            });
        }
    }
};
