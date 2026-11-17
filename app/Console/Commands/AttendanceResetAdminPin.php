<?php

namespace App\Console\Commands;

use App\Services\Attendance\AttendanceEventLog;
use App\Services\Attendance\AttendancePinService;
use Illuminate\Console\Command;

/**
 * The way back in when the attendance admin PIN is forgotten.
 *
 * Employee PINs cannot be read back by anyone and neither can this one, so a
 * forgotten admin PIN would otherwise lock the owner out of their own
 * corrections for good. Run over SSH on the server; it deletes the stored PIN
 * (which puts the default back) and lifts every admin lock. The PIN itself is
 * never printed, and the reset is written to the history.
 */
class AttendanceResetAdminPin extends Command
{
    protected $signature = 'attendance:reset-admin-pin';

    protected $description = 'Put the attendance admin PIN back to its default and lift every admin lock';

    public function handle(AttendancePinService $pins, AttendanceEventLog $events): int
    {
        $pins->resetAdminPin();
        $events->record('admin_pin_reset', null);

        $this->info('The attendance admin PIN is back to its default. Open Attendance > Admin and change it.');

        return self::SUCCESS;
    }
}
