<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Derived by `php artisan seo:generate` (see App\Support\BrandOrigins):
     * the two-letter country the product comes from, read from the name's
     * "Made in ..." or from the brand's home country, for the five countries
     * Suglow imports from (KR, JP, MY, TH, ID). Powers /korean-skincare and
     * the "Origin" fact on product pages. Safe to rerun; never edited by hand.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (!Schema::hasColumn('products', 'seo_origin')) {
                $table->string('seo_origin', 2)->nullable()->index();
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (Schema::hasColumn('products', 'seo_origin')) {
                $table->dropIndex(['seo_origin']);
                $table->dropColumn('seo_origin');
            }
        });
    }
};
