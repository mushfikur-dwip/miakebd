<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Employee attendance: the daily Present / Absent / Leave record staff write
 * by typing their own PIN.
 *
 * No foreign keys anywhere. Employees are soft-deleted and their records have
 * to stay readable on past months; `attendance_pins.user_id = 0` is the
 * changed admin PIN and belongs to no user at all (the same trick
 * CashPinService::METHOD_PIN_ROW uses).
 *
 * Dates and clock times are Dhaka wall-clock values written as strings
 * (App\Support\AttendanceClock). No model casts them, so a wrong TIMEZONE in
 * .env can never shift a day's attendance.
 */
return new class extends Migration
{
    public function up(): void
    {
        // One row per tracked employee, plus row 0 for the admin PIN once it
        // has been changed. No row 0 means the default PIN is still in use.
        Schema::create('attendance_pins', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->string('pin_hash');
            // The first day this employee is expected: the day the PIN was
            // given, or the next one when it arrived after the last time.
            $table->date('tracked_from')->nullable();
            $table->unsignedBigInteger('set_by')->nullable();
            $table->timestamps();
        });

        // The wrong-try counter for one PIN: an employee's, or the admin PIN as
        // tried by one signed-in account. Attendance tries never touch
        // cash_pin_failures, so guessing here cannot lock the cash page.
        Schema::create('attendance_locks', function (Blueprint $table) {
            $table->id();
            $table->string('scope', 16);
            $table->unsignedBigInteger('subject_id');
            $table->unsignedSmallInteger('failed_tries')->default(0);
            $table->date('failed_on')->nullable();
            $table->dateTime('locked_until')->nullable();
            $table->timestamps();

            $table->unique(['scope', 'subject_id']);
        });

        Schema::create('attendances', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->date('date');
            $table->unsignedTinyInteger('status');
            $table->time('signed_in_time')->nullable();
            $table->unsignedTinyInteger('source');
            $table->unsignedBigInteger('device_id')->nullable();
            $table->unsignedBigInteger('recorded_by')->nullable();
            $table->dateTime('recorded_at');
            $table->string('note', 255)->nullable();
            $table->timestamps();

            // Two sign-ins at once cannot make two records; the loser reads
            // the first one back.
            $table->unique(['user_id', 'date']);
            $table->index('date');
        });

        // A date's kind, once the admin set it or once the day was closed. A
        // closed day keeps the kind it was closed with for good.
        Schema::create('attendance_days', function (Blueprint $table) {
            $table->id();
            $table->date('date')->unique();
            $table->unsignedTinyInteger('kind');
            $table->string('note', 255)->nullable();
            $table->boolean('by_admin')->default(false);
            $table->dateTime('closed_at')->nullable();
            $table->unsignedBigInteger('set_by')->nullable();
            $table->timestamps();
        });

        // Browsers the admin approved for sign-in. Only the sha256 of the
        // cookie's secret is kept, so the table cannot hand anyone a device.
        Schema::create('attendance_devices', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('token_hash', 64)->unique();
            $table->unsignedBigInteger('created_by');
            $table->dateTime('cookie_issued_at');
            $table->dateTime('last_used_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->timestamps();
        });

        // The history. Never a PIN and never a hash.
        Schema::create('attendance_events', function (Blueprint $table) {
            $table->id();
            $table->dateTime('happened_at')->index();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->unsignedBigInteger('employee_id')->nullable()->index();
            $table->string('action', 40)->index();
            $table->text('details')->nullable();
            $table->unsignedBigInteger('device_id')->nullable();
            $table->string('ip', 45)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_events');
        Schema::dropIfExists('attendance_devices');
        Schema::dropIfExists('attendance_days');
        Schema::dropIfExists('attendances');
        Schema::dropIfExists('attendance_locks');
        Schema::dropIfExists('attendance_pins');
    }
};
