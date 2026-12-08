<?php

namespace App\Services\Attendance;

use App\Models\AttendanceDevice;
use App\Models\User;
use App\Support\AttendanceClock;
use App\Support\AttendanceException;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The browsers the admin has approved for attendance sign-in.
 *
 * A cookie holding `<id>.<random secret>`; only the secret's sha256 is stored,
 * so the table can never hand anybody a working device. Built and read exactly
 * as App\Support\LoginLock builds and reads its own known-device cookie:
 * HttpOnly, SameSite=Lax, Secure when the request or `session.secure` says so,
 * and read raw off the request because API cookies are not encrypted.
 *
 * With `devices_only` off - the owner's starting choice - the cookie is read
 * but decides nothing.
 */
class AttendanceDeviceService
{
    public const COOKIE      = 'suglow_attendance_device';
    public const COOKIE_PATH = '/api/admin/attendance';

    // Browsers cap cookie life near 400 days, so a long-lived cookie is
    // handed out again while it is being used.
    public const DAYS               = 400;
    public const REISSUE_AFTER_DAYS = 30;

    public function __construct(private readonly AttendanceEventLog $events)
    {
    }

    /** The approved device this browser is, if its cookie still matches one. */
    public function current(Request $request): ?AttendanceDevice
    {
        $raw = $request->cookies->get(self::COOKIE);
        if (!is_string($raw) || !str_contains($raw, '.')) {
            return null;
        }

        [$id, $secret] = explode('.', $raw, 2);
        if (!ctype_digit($id) || $secret === '') {
            return null;
        }

        $device = AttendanceDevice::whereNull('revoked_at')->find((int) $id);
        if (!$device) {
            return null;
        }

        return hash_equals((string) $device->token_hash, hash('sha256', $secret)) ? $device : null;
    }

    /**
     * Stamps the device as used. Returns a cookie to set when the one in hand
     * is old enough to be worth renewing - the same secret, a fresh expiry, so
     * a till that is in use every morning never loses its approval.
     */
    public function used(AttendanceDevice $device, Request $request, Carbon $now): ?Cookie
    {
        $device->update(['last_used_at' => $now->format('Y-m-d H:i:s')]);

        $issued = $device->cookie_issued_at;
        if (filled($issued)) {
            $age = Carbon::createFromFormat('Y-m-d H:i:s', (string) $issued, AttendanceClock::ZONE)->diffInDays($now, false);

            if ($age < self::REISSUE_AFTER_DAYS) {
                return null;
            }
        }

        $device->update(['cookie_issued_at' => $now->format('Y-m-d H:i:s')]);

        return $this->cookie($request, (string) $request->cookies->get(self::COOKIE), $now);
    }

    /**
     * Approves the browser this request came from. One that is already
     * approved is renamed rather than added twice.
     *
     * @return array{0: AttendanceDevice, 1: Cookie}
     */
    public function approve(Request $request, string $name, int $actorId, Carbon $now): array
    {
        $stamp    = $now->format('Y-m-d H:i:s');
        $existing = $this->current($request);

        if ($existing) {
            $existing->update(['name' => $name, 'cookie_issued_at' => $stamp, 'last_used_at' => $stamp]);
            $this->events->record('device_approved', $actorId, null, ['name' => $name], $existing->id);

            return [$existing, $this->cookie($request, (string) $request->cookies->get(self::COOKIE), $now)];
        }

        $secret = Str::random(40);
        $device = AttendanceDevice::create([
            'name'             => $name,
            'token_hash'       => hash('sha256', $secret),
            'created_by'       => $actorId,
            'cookie_issued_at' => $stamp,
            'last_used_at'     => null,
            'revoked_at'       => null,
        ]);

        $this->events->record('device_approved', $actorId, null, ['name' => $name], $device->id);

        return [$device, $this->cookie($request, $device->id . '.' . $secret, $now)];
    }

    /**
     * @throws AttendanceException device_not_found (404)
     */
    public function revoke(int $deviceId, Carbon $now): AttendanceDevice
    {
        $device = AttendanceDevice::whereNull('revoked_at')->find($deviceId);

        if (!$device) {
            throw new AttendanceException('device_not_found', 'That device is not on the approved list.', 404);
        }

        $device->update(['revoked_at' => $now->format('Y-m-d H:i:s')]);

        return $device;
    }

    /** The Settings tab's list. `approved_at` is when the cookie was last issued. */
    public function rows(?AttendanceDevice $current): array
    {
        $devices = AttendanceDevice::whereNull('revoked_at')->orderBy('id')->get();
        $names   = User::withTrashed()
            ->whereIn('id', $devices->pluck('created_by')->filter()->unique()->all())
            ->pluck('name', 'id');

        return $devices->map(fn(AttendanceDevice $device) => [
            'id'           => $device->id,
            'name'         => $device->name,
            'approved_by'  => $names[$device->created_by] ?? null,
            'approved_at'  => $device->cookie_issued_at,
            'last_used_at' => $device->last_used_at,
            'current'      => $current !== null && (int) $current->id === (int) $device->id,
        ])->values()->all();
    }

    private function cookie(Request $request, string $value, Carbon $now): Cookie
    {
        return Cookie::create(
            self::COOKIE,
            $value,
            $now->copy()->addDays(self::DAYS)->getTimestamp(),
            self::COOKIE_PATH,
            null,
            $request->secure() || (bool) config('session.secure'),
            true,
            true,
            Cookie::SAMESITE_LAX
        );
    }
}
