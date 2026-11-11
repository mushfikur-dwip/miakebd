<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * "Now" for attendance, always in Bangladesh time.
 *
 * The zone is a constant and not the app's TIMEZONE setting, which an admin
 * can change from the settings screen: the attendance record is the shop's
 * word on who came to work, and a mistyped setting must never be able to move
 * a day or a sign-in window. Everything this feature stores, compares or shows
 * comes from here, and Carbon::setTestNow() drives it in tests.
 */
final class AttendanceClock
{
    public const ZONE = 'Asia/Dhaka';

    public static function now(): Carbon
    {
        return Carbon::now(self::ZONE);
    }

    /** The Dhaka date, `Y-m-d`. */
    public static function today(): string
    {
        return self::now()->format('Y-m-d');
    }

    /** The ISO weekday (Monday = 1) of a `Y-m-d` date, read as a Dhaka date. */
    public static function weekday(string $date): int
    {
        return (int) self::parse($date)->isoWeekday();
    }

    /** A `Y-m-d` date as midday in Dhaka - a point no zone shift can move off its day. */
    public static function parse(string $date): Carbon
    {
        return Carbon::createFromFormat('Y-m-d H:i:s', $date . ' 12:00:00', self::ZONE);
    }
}
