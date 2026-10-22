<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Derived from the product name by `php artisan seo:generate` (see
     * App\Support\ProductTypes): the product type slug ("serum") and the
     * concerns it names, stored as ",acne,soothing," so a LIKE on ",acne,"
     * works on MySQL and sqlite alike. Both are safe to rerun; neither is
     * edited by hand.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (!Schema::hasColumn('products', 'seo_type')) {
                $table->string('seo_type', 60)->nullable()->index();
            }
            if (!Schema::hasColumn('products', 'seo_concerns')) {
                $table->string('seo_concerns', 255)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (Schema::hasColumn('products', 'seo_type')) {
                $table->dropIndex(['seo_type']);
                $table->dropColumn('seo_type');
            }
            if (Schema::hasColumn('products', 'seo_concerns')) {
                $table->dropColumn('seo_concerns');
            }
        });
    }
};
