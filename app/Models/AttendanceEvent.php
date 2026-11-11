<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The history row behind every sign-in, wrong try, lock and admin change.
 * Never holds a PIN or a hash.
 *
 * `happened_at` is the Dhaka wall-clock stamp, written by the event log, so
 * the table carries no created_at/updated_at of its own.
 */
class AttendanceEvent extends Model
{
    public $timestamps = false;

    protected $table = 'attendance_events';

    protected $fillable = ['happened_at', 'actor_id', 'employee_id', 'action', 'details', 'device_id', 'ip'];

    protected $casts = [
        'actor_id'    => 'integer',
        'employee_id' => 'integer',
        'device_id'   => 'integer',
        'details'     => 'array',
    ];
}
