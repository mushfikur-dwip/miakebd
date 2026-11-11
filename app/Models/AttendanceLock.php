<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The wrong-try counter for one PIN: scope `employee` with the employee's id,
 * or scope `admin` with the signed-in account's id. `failed_on` and
 * `locked_until` are Dhaka wall-clock strings, uncast.
 */
class AttendanceLock extends Model
{
    protected $table = 'attendance_locks';

    protected $fillable = ['scope', 'subject_id', 'failed_tries', 'failed_on', 'locked_until'];

    protected $casts = [
        'subject_id'   => 'integer',
        'failed_tries' => 'integer',
    ];
}
