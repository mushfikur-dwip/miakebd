<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One employee's record for one day.
 *
 * `date`, `signed_in_time` and `recorded_at` are Dhaka wall-clock strings and
 * are deliberately not cast: a date cast would run them through the app
 * timezone, and a wrong TIMEZONE in .env would then shift the whole month.
 */
class Attendance extends Model
{
    public const PRESENT = 1;
    public const ABSENT  = 2;
    public const LEAVE   = 3;

    public const STATES = [
        self::PRESENT => 'present',
        self::ABSENT  => 'absent',
        self::LEAVE   => 'leave',
    ];

    // How the record came to exist: the employee's PIN, the admin's
    // correction, or the website closing the day.
    public const SOURCE_PIN   = 1;
    public const SOURCE_ADMIN = 2;
    public const SOURCE_AUTO  = 3;

    public const SOURCES = [
        self::SOURCE_PIN   => 'pin',
        self::SOURCE_ADMIN => 'admin',
        self::SOURCE_AUTO  => 'auto',
    ];

    protected $table = 'attendances';

    protected $fillable = [
        'user_id', 'date', 'status', 'signed_in_time', 'late_minutes', 'fine', 'source',
        'device_id', 'recorded_by', 'recorded_at', 'note',
    ];

    protected $casts = [
        'user_id'     => 'integer',
        'status'      => 'integer',
        'source'      => 'integer',
        'device_id'   => 'integer',
        'recorded_by' => 'integer',
        // A late shift-in (2026-12-03): minutes after the last time, and the
        // taka fine for them. Null when on time or not a shift-in.
        'late_minutes' => 'integer',
        'fine'         => 'integer',
    ];

    public function state(): string
    {
        return self::STATES[$this->status] ?? 'absent';
    }

    public function sourceName(): string
    {
        return self::SOURCES[$this->source] ?? 'auto';
    }
}
