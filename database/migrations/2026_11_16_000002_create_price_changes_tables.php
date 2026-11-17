<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The record of every one-click price change (the Price Sheet).
 *
 * `price_changes` is one click: who, what was asked, how many products it
 * touched, and whether it was undone. `price_change_items` holds each touched
 * product's prices before and after, which is what lets the owner put every
 * price back exactly - "decrease 10%" does not undo "increase 10%".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->string('direction', 10);                 // increase | decrease
            $table->string('mode', 10);                      // percent | fixed
            $table->decimal('amount', 19, 6);
            $table->unsignedSmallInteger('round_to');        // 1 | 5 | 10 taka

            $table->string('scope', 10);                     // all | category | brand
            $table->unsignedBigInteger('scope_id')->nullable();
            // The category's or brand's name on the day, so the history still
            // reads right after it is renamed or deleted.
            $table->string('scope_name')->nullable();
            $table->boolean('move_special')->default(false);

            $table->unsignedInteger('changed')->default(0);
            $table->unsignedInteger('unchanged')->default(0);
            $table->unsignedInteger('skipped')->default(0);

            $table->timestamp('undone_at')->nullable();
            $table->foreignId('undone_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('restored')->nullable();
            $table->unsignedInteger('left_alone')->nullable();

            $table->timestamps();
        });

        Schema::create('price_change_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('price_change_id')->constrained('price_changes')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();

            // The product's price fields as PriceChangeService::snapshot()
            // writes them: selling and sort price, the offer, each variation.
            $table->json('before');
            $table->json('after');

            $table->index(['price_change_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('price_change_items');
        Schema::dropIfExists('price_changes');
    }
};
