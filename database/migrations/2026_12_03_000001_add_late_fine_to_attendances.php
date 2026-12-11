<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A late shift-in and its fine, kept beside the day's attendance (owner's
 * request of 2026-12-03: "after 10:15 can shift in but fine applies per
 * minute 2 taka and it records beside attendance").
 *
 * `late_minutes` is how many minutes after the employee's last time they
 * shifted in; `fine` is the taka owed for it, worked out with the per-minute
 * rate in force at that moment, so a later change of rate never rewrites a
 * past day. Both null for an on-time shift-in and for every other record.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('attendances', 'late_minutes')) {
            return;
        }

        Schema::table('attendances', function (Blueprint $table) {
            $table->unsignedSmallInteger('late_minutes')->nullable()->after('signed_in_time');
            $table->unsignedInteger('fine')->nullable()->after('late_minutes');
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('attendances', 'late_minutes')) {
            return;
        }

        Schema::table('attendances', function (Blueprint $table) {
            $table->dropColumn(['late_minutes', 'fine']);
        });
    }
};
