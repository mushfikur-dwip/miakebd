<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One employee's attendance PIN, or row ADMIN_ROW (0) for the admin PIN once
 * it has been changed. `tracked_from` is a Dhaka date string and is left
 * uncast on purpose - see App\Support\AttendanceClock.
 */
class AttendancePin extends Model
{
    protected $table = 'attendance_pins';

    protected $fillable = ['user_id', 'pin_hash', 'tracked_from', 'set_by'];

    /** The hash must never reach a response, not even by accident. */
    protected $hidden = ['pin_hash'];

    protected $casts = [
        'user_id' => 'integer',
        'set_by'  => 'integer',
    ];
}
