<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The admin's own "Search words" box: other names customers type for
     * this product (Bangla, Banglish or short names), read by
     * ProductSearchIndex::rows() alongside the name, brand, category, type
     * and tags. Free text, so no index - the matching engine already turns
     * it into words itself.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (!Schema::hasColumn('products', 'search_terms')) {
                $table->text('search_terms')->nullable()->after('description');
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (Schema::hasColumn('products', 'search_terms')) {
                $table->dropColumn('search_terms');
            }
        });
    }
};
