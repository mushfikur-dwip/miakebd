<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A customer's courier record as Steadfast's fraud check gave it, one row
     * per 11-digit phone, kept for a day so the Online Orders list does not
     * ask Steadfast again on every visit (the check is rate-limited).
     *
     * total / delivered / cancelled stay null when Steadfast answered with
     * ratios only (its newer score answer); success_ratio is then set alone.
     */
    public function up(): void
    {
        if (Schema::hasTable('steadfast_fraud_checks')) {
            return;
        }

        Schema::create('steadfast_fraud_checks', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 15)->unique();
            $table->unsignedInteger('total')->nullable();
            $table->unsignedInteger('delivered')->nullable();
            $table->unsignedInteger('cancelled')->nullable();
            $table->decimal('success_ratio', 5, 2)->nullable();
            $table->unsignedInteger('reports')->default(0);
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('steadfast_fraud_checks');
    }
};
