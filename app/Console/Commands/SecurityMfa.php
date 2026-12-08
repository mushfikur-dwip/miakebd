<?php

namespace App\Console\Commands;

use App\Enums\Activity;
use App\Support\StaffLoginOtp;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Console\Command;

/**
 * `php artisan security:mfa on|off|status` - the staff sign-in code switch,
 * from the server. The same switch is in Settings > Site; this one is for
 * the day a code cannot be delivered (SMS balance gone, mail down) and no
 * trusted device is at hand, so the owner can get back into the admin
 * without touching the database.
 */
class SecurityMfa extends Command
{
    protected $signature = 'security:mfa {state : on, off or status}';

    protected $description = 'Switch the one-time code on staff sign-ins on or off';

    public function handle(): int
    {
        $state = strtolower((string) $this->argument('state'));

        if ($state === 'on' || $state === 'off') {
            Settings::group('site')->set([StaffLoginOtp::SETTING => $state === 'on' ? Activity::ENABLE : Activity::DISABLE]);
        } elseif ($state !== 'status') {
            $this->error('Use: security:mfa on | off | status');

            return self::INVALID;
        }

        $this->info('Staff login OTP is ' . (StaffLoginOtp::enabled() ? 'ON' : 'OFF') . '.');

        return self::SUCCESS;
    }
}
