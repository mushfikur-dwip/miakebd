<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Marks an SEO row that `php artisan seo:generate` wrote from the product
     * name and live facts. Null means a person wrote it (the admin SEO editor
     * or the spreadsheet import), and the generator must leave it alone.
     */
    public function up(): void
    {
        Schema::table('product_seos', function (Blueprint $table) {
            if (!Schema::hasColumn('product_seos', 'generated_at')) {
                $table->timestamp('generated_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('product_seos', function (Blueprint $table) {
            if (Schema::hasColumn('product_seos', 'generated_at')) {
                $table->dropColumn('generated_at');
            }
        });
    }
};
