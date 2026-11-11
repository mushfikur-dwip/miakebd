<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A browser the admin approved for sign-in. Only the sha256 of the cookie's
 * secret is stored, so nothing here can be turned back into a cookie.
 */
class AttendanceDevice extends Model
{
    protected $table = 'attendance_devices';

    protected $fillable = [
        'name', 'token_hash', 'created_by', 'cookie_issued_at', 'last_used_at', 'revoked_at',
    ];

    /** Never in a response, as the PIN hashes are never in one. */
    protected $hidden = ['token_hash'];

    protected $casts = [
        'created_by' => 'integer',
    ];
}
