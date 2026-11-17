<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An employee's own last time for sign-in, given beside their PIN (owner's
 * request of 2026-11-13: "with pin I can set last sign-in time, after it they
 * cannot sign in").
 *
 * `HH:MM` as a Dhaka wall-clock string, like every other attendance time, so
 * no time zone can move it. Null means the shop's general last time from the
 * Settings tab - which is what everybody has until the admin says otherwise.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('attendance_pins', 'last_time')) {
            return;
        }

        Schema::table('attendance_pins', function (Blueprint $table) {
            $table->string('last_time', 5)->nullable()->after('tracked_from');
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('attendance_pins', 'last_time')) {
            return;
        }

        Schema::table('attendance_pins', function (Blueprint $table) {
            $table->dropColumn('last_time');
        });
    }
};
