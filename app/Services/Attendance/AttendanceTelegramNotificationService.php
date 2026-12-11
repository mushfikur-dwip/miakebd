<?php

namespace App\Services\Attendance;

use App\Models\Attendance;
use App\Models\AttendanceDevice;
use App\Models\User;
use App\Services\TelegramNotifier;
use App\Support\AttendanceClock;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells the shop's Telegram chat each time an employee signs in with their
 * PIN (the owner's request of 2026-11-13): who, at what time, for which
 * branch, and from which login and device - so a sign-in made for somebody
 * else from another phone stands out.
 *
 * Goes through the same switch, bot and chat as the POS alerts (Admin ->
 * Settings -> Telegram); the attendance Settings tab can turn these messages
 * off on their own. Never a PIN in the message, and a Telegram that is down
 * only writes to the log.
 */
class AttendanceTelegramNotificationService
{
    public function __construct(private readonly TelegramNotifier $telegram)
    {
    }

    public function signedIn(int $recordId, int $accountId, ?int $deviceId): void
    {
        try {
            // Once per record, however often the request's after-work runs
            // and however many taps arrived together.
            if (!Cache::add('attendance_sign_in_telegram_' . $recordId, true, now()->addDays(2))) {
                return;
            }

            if (!$this->telegram->enabled()) {
                return;
            }

            $record = Attendance::find($recordId);
            if (!$record || (int) $record->status !== Attendance::PRESENT || (int) $record->source !== Attendance::SOURCE_PIN) {
                return;
            }

            $this->telegram->send($this->message($record, $accountId, $deviceId), 'attendance sign-in');
        } catch (Throwable $exception) {
            // After-work: nothing may escape it, not even an Error.
            Log::info('Attendance Telegram message not sent: ' . $exception->getMessage());
        }
    }

    private function message(Attendance $record, int $accountId, ?int $deviceId): string
    {
        $employee = User::withTrashed()->with('outlets')->find($record->user_id);
        $account  = User::withTrashed()->find($accountId);
        $device   = $deviceId ? AttendanceDevice::find($deviceId) : null;
        $date     = substr((string) $record->date, 0, 10);

        $lines = [
            '<b>' . $this->escape(($employee?->name ?? 'An employee') . ' shifted in') . '</b>',
            'Time: ' . $this->escape($this->clock($record) . ', ' . AttendanceClock::parse($date)->format('D j M Y')),
        ];

        if ((int) $record->late_minutes > 0) {
            $lines[] = 'Late: ' . (int) $record->late_minutes . ' min, fine Tk ' . (int) $record->fine;
        }

        $branches = $employee ? $employee->outlets->pluck('name')->filter()->implode(', ') : '';
        if ($branches !== '') {
            $lines[] = 'Branch: ' . $this->escape($branches);
        }

        $lines[] = 'Login used: ' . $this->escape($account?->name ?? 'N/A');

        if ($device) {
            $lines[] = 'Device: ' . $this->escape($device->name);
        }

        return implode("\n", $lines);
    }

    /** "9:05 AM" from the Dhaka wall-clock time the sign-in was saved with. */
    private function clock(Attendance $record): string
    {
        $time = (string) ($record->signed_in_time ?: substr((string) $record->recorded_at, 11, 8));

        try {
            return Carbon::createFromFormat('H:i:s', substr($time, 0, 8), AttendanceClock::ZONE)->format('g:i A');
        } catch (Exception) {
            return $time;
        }
    }

    private function escape(?string $value): string
    {
        return TelegramNotifier::escape($value);
    }
}
