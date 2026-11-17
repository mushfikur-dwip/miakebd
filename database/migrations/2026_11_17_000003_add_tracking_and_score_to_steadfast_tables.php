<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Steadfast's own words on a parcel ("Rider assigned", "Delivered to the
     * customer"...) and the time Steadfast gave with its last update, both
     * from its webhook; and the customer's parcel volume band from the fraud
     * score answer.
     *
     * The stored fraud checks are emptied: they came from the older
     * /fraud_check endpoint, which answered "no history" for every customer.
     * They are a cache and are asked again from the score endpoint.
     */
    public function up(): void
    {
        Schema::table('steadfast_parcels', function (Blueprint $table) {
            if (!Schema::hasColumn('steadfast_parcels', 'tracking_message')) {
                $table->string('tracking_message', 255)->nullable()->after('delivery_status');
            }
            if (!Schema::hasColumn('steadfast_parcels', 'steadfast_updated_at')) {
                $table->timestamp('steadfast_updated_at')->nullable()->after('status_checked_at');
            }
        });

        Schema::table('steadfast_fraud_checks', function (Blueprint $table) {
            if (!Schema::hasColumn('steadfast_fraud_checks', 'volume_band')) {
                $table->string('volume_band', 20)->nullable()->after('reports');
            }
        });

        DB::table('steadfast_fraud_checks')->delete();
    }

    public function down(): void
    {
        Schema::table('steadfast_parcels', function (Blueprint $table) {
            foreach (['tracking_message', 'steadfast_updated_at'] as $column) {
                if (Schema::hasColumn('steadfast_parcels', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
        Schema::table('steadfast_fraud_checks', function (Blueprint $table) {
            if (Schema::hasColumn('steadfast_fraud_checks', 'volume_band')) {
                $table->dropColumn('volume_band');
            }
        });
    }
};
