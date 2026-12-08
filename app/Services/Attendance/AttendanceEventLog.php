<?php

namespace App\Services\Attendance;

use App\Models\AttendanceDevice;
use App\Models\AttendanceEvent;
use App\Models\User;
use App\Support\AttendanceClock;
use App\Support\BranchAccess;

/**
 * The attendance history: who signed in, who typed a wrong PIN, what the admin
 * changed and when. Stamped in Dhaka time, never carrying a PIN or a hash.
 */
class AttendanceEventLog
{
    public const PER_PAGE = 30;

    /** Actions the History tab's "wrong tries only" filter keeps. */
    public const WRONG_ACTIONS = ['wrong_pin', 'locked', 'admin_wrong_pin', 'admin_locked'];

    public function record(
        string $action,
        ?int $actorId,
        ?int $employeeId = null,
        array $details = [],
        ?int $deviceId = null
    ): void {
        AttendanceEvent::create([
            'happened_at' => AttendanceClock::now()->format('Y-m-d H:i:s'),
            'actor_id'    => $actorId,
            'employee_id' => $employeeId,
            'action'      => $action,
            'details'     => $details === [] ? null : $details,
            'device_id'   => $deviceId,
            'ip'          => request()->ip(),
        ]);
    }

    /**
     * One page of history, newest first. Rows about an employee this account
     * may not see are left out; rows about nobody in particular (settings,
     * devices, the admin PIN) show to every PIN holder.
     */
    public function page(BranchAccess $access, int $page, ?int $employeeId, bool $wrongOnly): array
    {
        $page  = max(1, $page);
        $query = AttendanceEvent::query();

        if ($wrongOnly) {
            $query->whereIn('action', self::WRONG_ACTIONS);
        }

        if ($employeeId !== null) {
            $query->where('employee_id', $employeeId);
        }

        if ($access->restricted()) {
            $visible = User::withTrashed()->worksAt($access->ids())->pluck('id')->all();
            $query->where(fn($rows) => $rows->whereNull('employee_id')->orWhereIn('employee_id', $visible));
        }

        // One row over the page tells the page whether to offer "older".
        $rows = $query->orderByDesc('happened_at')
            ->orderByDesc('id')
            ->skip(($page - 1) * self::PER_PAGE)
            ->take(self::PER_PAGE + 1)
            ->get();

        $hasMore = $rows->count() > self::PER_PAGE;
        $rows    = $rows->take(self::PER_PAGE);

        $names   = User::withTrashed()
            ->whereIn('id', $rows->pluck('actor_id')->merge($rows->pluck('employee_id'))->filter()->unique()->all())
            ->pluck('name', 'id');
        $devices = AttendanceDevice::whereIn('id', $rows->pluck('device_id')->filter()->unique()->all())
            ->pluck('name', 'id');

        return [
            'events'   => $rows->map(fn(AttendanceEvent $event) => [
                'id'       => $event->id,
                'at'       => $event->happened_at,
                'action'   => $event->action,
                'actor'    => $event->actor_id ? ($names[$event->actor_id] ?? null) : null,
                'employee' => $event->employee_id ? ($names[$event->employee_id] ?? null) : null,
                'device'   => $event->device_id ? ($devices[$event->device_id] ?? null) : null,
                'details'  => $event->details ?? [],
            ])->values()->all(),
            'page'     => $page,
            'has_more' => $hasMore,
        ];
    }

    /**
     * Wrong admin-PIN tries since the admin area was last opened, so the
     * owner is told that somebody has been guessing.
     */
    public function wrongAdminTries(): array
    {
        $lastOpened = (int) AttendanceEvent::where('action', 'admin_opened')->max('id');

        $tries = AttendanceEvent::where('action', 'admin_wrong_pin')
            ->when($lastOpened > 0, fn($rows) => $rows->where('id', '>', $lastOpened))
            ->get(['id', 'happened_at']);

        return [
            'count'   => $tries->count(),
            'last_at' => $tries->max('happened_at'),
        ];
    }
}
