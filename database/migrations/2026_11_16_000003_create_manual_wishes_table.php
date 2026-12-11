<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wishes staff note down by hand (the Wishlist Box).
 *
 * Kept apart from `wishlists`, which is what a customer saved in their own
 * account: a note here is the shop's record, for a customer on the phone or
 * at the counter who may have no account, and for a product the shop may not
 * even stock. So the customer and the product are each a name, with the id
 * beside it only when one was picked from the list - and the name stays
 * readable after that customer or product is gone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('manual_wishes', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('customer_name', 190);
            $table->string('customer_phone', 30)->nullable();

            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('product_name', 190);

            $table->string('note', 500)->nullable();

            // The staff member who typed it in.
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            // The box lists newest first.
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('manual_wishes');
    }
};
