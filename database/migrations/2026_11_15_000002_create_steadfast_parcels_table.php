<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per order sent (or tried) to Steadfast Courier. The unique
     * order_id is what keeps an order from being booked twice.
     */
    public function up(): void
    {
        if (Schema::hasTable('steadfast_parcels')) {
            return;
        }

        Schema::create('steadfast_parcels', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id')->unique();
            $table->string('status', 20)->default('failed');
            $table->string('consignment_id', 60)->nullable();
            $table->string('tracking_code', 60)->nullable();
            $table->decimal('cod_amount', 19, 2)->nullable();
            $table->string('error', 500)->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('steadfast_parcels');
    }
};
