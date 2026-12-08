<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per distinct storefront search term, through the Bangla/Banglish
 * engine's results page. Upserted by SearchLogService::record() - a repeat
 * search increments `searches` rather than inserting again - so the admin
 * Customer Searches page can show what shoppers typed, how often, how it was
 * matched (App\Enums\SearchMatch) and how many products it found.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('search_logs', function (Blueprint $table) {
            $table->id();
            $table->string('term', 120);
            $table->string('normalized', 120)->unique();
            $table->unsignedInteger('searches')->default(1);
            $table->unsignedInteger('results')->default(0);
            $table->string('match', 10)->default('none');
            $table->timestamp('last_searched_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('search_logs');
    }
};
