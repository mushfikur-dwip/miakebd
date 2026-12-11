<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A shopper's checkout saved mid-way (an "incomplete order"): whatever the
 * browser carried at its furthest step, kept so staff can call about it later.
 *
 * One row per attempt, found again by `token` (the browser) or, failing that,
 * by phone - `token` is nullable because a row gives it up once a new attempt
 * starts on the same browser and is still open for reuse by phone instead.
 * `ordered_order_id`/`ordered_at` are filled in afterwards by
 * CheckoutLead::refreshOrdered(), never by the capture itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('checkout_leads', function (Blueprint $table) {
            $table->id();

            $table->string('token', 64)->nullable()->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->string('name', 120)->nullable();
            $table->string('phone', 20);
            $table->string('country_code', 8)->default('+880');
            // district
            $table->string('state', 100)->nullable();
            // thana
            $table->string('city', 100)->nullable();
            $table->text('address')->nullable();

            $table->json('items')->nullable();
            $table->decimal('total', 13, 2)->nullable();

            // 1 typing details, 2 pressed Continue / address chosen, 3 payment
            // page, 4 pressed Confirm Order. Only ever goes up for a row.
            $table->unsignedTinyInteger('step')->default(1);
            // 1 New, 2 No answer, 3 Call back, 4 Not interested. Staff-owned;
            // a capture never changes it.
            $table->unsignedTinyInteger('status')->default(1);
            $table->text('note')->nullable();
            $table->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();

            $table->dateTime('notified_at')->nullable();
            $table->foreignId('ordered_order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->dateTime('ordered_at')->nullable();

            $table->dateTime('last_seen_at');

            $table->timestamps();

            $table->index('phone');
            $table->index('last_seen_at');
            $table->index('ordered_order_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('checkout_leads');
    }
};
