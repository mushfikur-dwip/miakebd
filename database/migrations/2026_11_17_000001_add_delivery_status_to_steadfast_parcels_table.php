<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where the parcel is now, as Steadfast last said (in_review, pending,
     * hold, delivered, cancelled ...), and when it was last asked. Shown on
     * the Online Orders list; kept fresh by `steadfast:sync-status`.
     */
    public function up(): void
    {
        Schema::table('steadfast_parcels', function (Blueprint $table) {
            if (!Schema::hasColumn('steadfast_parcels', 'delivery_status')) {
                $table->string('delivery_status', 40)->nullable()->after('tracking_code');
            }
            if (!Schema::hasColumn('steadfast_parcels', 'status_checked_at')) {
                $table->timestamp('status_checked_at')->nullable()->after('sent_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('steadfast_parcels', function (Blueprint $table) {
            foreach (['delivery_status', 'status_checked_at'] as $column) {
                if (Schema::hasColumn('steadfast_parcels', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
