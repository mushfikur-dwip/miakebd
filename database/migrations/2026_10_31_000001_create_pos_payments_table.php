<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The parts of a till sale paid by more than one method: one row per
     * method with its amount and the reference the till asks for (card last
     * 4 digits, MFS TrxID, a note). Only a sale whose pos_payment_method is
     * SPLIT has rows; a single-method sale keeps everything on the order.
     * No foreign key: till sales are never deleted, and the POS tables keep
     * to that convention.
     */
    public function up(): void
    {
        Schema::create('pos_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id')->index();
            $table->unsignedTinyInteger('method');
            $table->decimal('amount', 19, 6);
            $table->string('note', 200)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_payments');
    }
};
