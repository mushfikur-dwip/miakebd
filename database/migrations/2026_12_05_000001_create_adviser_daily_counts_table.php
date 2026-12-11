<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The storefront adviser's daily counters (the mascot's chat panel,
 * 2026-12-05): how many times the panel was opened, a quiz finished, a card
 * opened, a product added to the cart from it.
 *
 * One row per day and event, with a number. On purpose there is no visitor,
 * no page and no text in it: the figures answer "is she used, and does she
 * sell", and nothing here can identify a shopper.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('adviser_daily_counts')) {
            return;
        }

        Schema::create('adviser_daily_counts', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->string('event', 30);
            $table->unsignedInteger('count')->default(0);

            $table->unique(['day', 'event']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('adviser_daily_counts');
    }
};
