<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What one date is: a working day, the weekly off day, or a day the shop was
 * closed. A row exists once the admin set the date or once the day was closed
 * (`closed_at`), and a closed day keeps the kind it was closed with.
 *
 * `date` and `closed_at` are Dhaka wall-clock strings, uncast.
 */
class AttendanceDay extends Model
{
    public const WORKING = 1;
    public const OFF     = 2;
    public const CLOSED  = 3;

    public const KINDS = [
        self::WORKING => 'working',
        self::OFF     => 'off',
        self::CLOSED  => 'closed',
    ];

    protected $table = 'attendance_days';

    protected $fillable = ['date', 'kind', 'note', 'by_admin', 'closed_at', 'set_by'];

    protected $casts = [
        'kind'     => 'integer',
        'by_admin' => 'boolean',
        'set_by'   => 'integer',
    ];

    public function kindName(): string
    {
        return self::KINDS[$this->kind] ?? 'working';
    }
}
