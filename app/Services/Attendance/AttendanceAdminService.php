<?php

namespace App\Services\Attendance;

use App\Enums\Status;
use App\Models\Attendance;
use App\Models\AttendanceDay;
use App\Models\AttendanceDevice;
use App\Models\AttendancePin;
use App\Models\Outlet;
use App\Models\User;
use App\Support\AttendanceException;
use App\Support\AttendanceRules;
use App\Support\BranchAccess;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Everything behind the admin PIN except the month sheet: the state the four
 * tabs are drawn from, the corrections, the employees' PINs, the rules, the
 * special days and the approved devices.
 *
 * The admin PIN does not widen who an account may manage: a branch-limited
 * login that knows the PIN manages its own branch's employees only, and the
 * owner's login, which has every branch, manages everyone. The rules, the
 * devices and the admin PIN itself are shop-wide.
 */
class AttendanceAdminService
{
    /** How far back the Settings tab lists the admin's own special days. */
    public const SPECIAL_DAYS_BACK = 31;

    public function __construct(
        private readonly AttendancePinService $pins,
        private readonly AttendanceDayService $days,
        private readonly AttendanceDeviceService $devices,
        private readonly AttendanceEventLog $events
    ) {
    }

    /** What every admin answer carries back, so the tabs never fall behind. */
    public function state(Request $request, User $account, Carbon $now): array
    {
        $rules   = AttendanceRules::load();
        $device  = $this->devices->current($request);
        $access  = BranchAccess::current();

        $employees = User::employees()
            ->where('status', Status::ACTIVE)
            ->worksAt($access->ids())
            ->orderBy('name')
            ->get(['id', 'name']);

        $pins = AttendancePin::whereIn('user_id', $employees->pluck('id')->all())
            ->get(['user_id', 'tracked_from', 'last_time'])
            ->keyBy('user_id');

        return [
            'today'        => $now->format('Y-m-d'),
            'now'          => $now->format('Y-m-d H:i:s'),
            'default_pin'  => $this->pins->usingDefaultAdminPin(),
            'settings'     => $rules->toArray(),
            'employees'    => $employees->map(fn(User $employee) => [
                'id'           => (int) $employee->id,
                'name'         => $employee->name,
                // On the attendance list (a row in attendance_pins).
                'tracked'      => $pins->has($employee->id),
                'tracked_from' => $pins->get($employee->id)?->tracked_from,
                // Their own last time to shift in; null = the shop's.
                'last_time'    => $pins->get($employee->id)?->last_time,
            ])->values()->all(),
            'devices'      => $this->devices->rows($device),
            'special_days' => $this->specialDays($now),
            'outlets'      => $access->scope(Outlet::where('status', Status::ACTIVE), 'id')
                ->orderBy('id')
                ->get(['id', 'name'])
                ->map(fn(Outlet $outlet) => ['id' => (int) $outlet->id, 'name' => $outlet->name])
                ->values()
                ->all(),
        ];
    }

    /**
     * One employee this account may manage. EnsureBranchAccess never looks at
     * `employee_id`, so this is the check that keeps branches apart.
     *
     * @throws AttendanceException employee_not_found (404)
     */
    public function employee(int $id, bool $activeOnly): User
    {
        $query = User::withTrashed()
            ->employees()
            ->worksAt(BranchAccess::current()->ids());

        if ($activeOnly) {
            $query->whereNull('deleted_at')->where('status', Status::ACTIVE);
        }

        $employee = $query->find($id);

        if (!$employee) {
            throw new AttendanceException('employee_not_found', 'That employee is not on this attendance list.', 404);
        }

        return $employee;
    }

    // ------------------------------------------------------ the list

    /**
     * Puts an employee on the attendance list (no PIN: they shift in with a
     * tap). With $withTime their own last time is set in the same go (null =
     * the shop's); adding someone already on the list only sets that time.
     *
     * @throws AttendanceException employee_not_found (404), time_before_opening (422)
     */
    public function addEmployee(User $account, int $employeeId, Carbon $now, bool $withTime = false, ?string $lastTime = null): void
    {
        $employee = $this->employee($employeeId, true);
        $rules    = AttendanceRules::load();

        if ($withTime) {
            $this->requireAfterOpening($lastTime, $rules);
        }

        $this->pins->trackEmployee((int) $employee->id, (int) $account->id, $rules, $now, $withTime ? $lastTime : null);

        if ($withTime) {
            $this->applyTime($account, $employee, $lastTime, $rules, $now);
        }
    }

    /**
     * One employee's own last time for sign-in (the owner's request of
     * 2026-11-13); null puts them back on the shop's. After that minute they
     * cannot sign in and are Absent, whatever the shop's own last time is.
     *
     * @throws AttendanceException employee_not_found (404), add_first,
     *                             time_before_opening (422)
     */
    public function setTime(User $account, int $employeeId, ?string $lastTime, Carbon $now): void
    {
        $employee = $this->employee($employeeId, true);
        $rules    = AttendanceRules::load();

        if (!AttendancePin::where('user_id', $employee->id)->exists()) {
            throw new AttendanceException('add_first', 'Add this employee to attendance first.', 422);
        }

        $this->requireAfterOpening($lastTime, $rules);
        $this->applyTime($account, $employee, $lastTime, $rules, $now);
    }

    /** An own time at or before the opening time would leave no window at all. */
    private function requireAfterOpening(?string $lastTime, AttendanceRules $rules): void
    {
        if ($lastTime !== null && $lastTime <= $rules->opensAt) {
            throw new AttendanceException(
                'time_before_opening',
                'The last time must be after the opening time.',
                422,
                ['opens_at' => $rules->opensAt]
            );
        }
    }

    /**
     * Saves the time when it really changed, writes it to the history and puts
     * today right: who is due today may have changed with it.
     */
    private function applyTime(User $account, User $employee, ?string $lastTime, AttendanceRules $rules, Carbon $now): void
    {
        $before = AttendancePin::where('user_id', $employee->id)->value('last_time');
        $before = AttendanceRules::isTime($before) ? (string) $before : null;

        if ($before === $lastTime) {
            return;
        }

        AttendancePin::where('user_id', $employee->id)->update(['last_time' => $lastTime]);

        $this->events->record('time_set', (int) $account->id, (int) $employee->id, ['from' => $before, 'to' => $lastTime]);

        $this->days->reopenToday($rules, $now);
        $this->days->closeDue($rules, $now);
    }

    /** The records already made stay; the employee simply stops being tracked. */
    public function removeEmployee(User $account, int $employeeId): void
    {
        $employee = $this->employee($employeeId, false);

        if ($this->pins->untrackEmployee((int) $employee->id)) {
            $this->events->record('removed', (int) $account->id, (int) $employee->id);
        }
    }

    public function unlock(User $account, int $employeeId): void
    {
        $employee = $this->employee($employeeId, true);

        $this->pins->unlock(AttendancePinService::SCOPE_EMPLOYEE, (int) $employee->id);
        $this->events->record('unlock', (int) $account->id, (int) $employee->id);
    }

    public function changeAdminPin(User $account, mixed $newPin): void
    {
        $this->pins->changeAdminPin($newPin);

        $this->events->record('admin_pin_changed', (int) $account->id);
    }

    // --------------------------------------------------------------- marks

    /**
     * The owner's "absent to present", and every other correction: Present,
     * Absent, Leave or Clear on any past date or today; on a future date only
     * Leave (planned leave) and Clear.
     *
     * A record the admin set carries source `admin` and is never removed or
     * changed by the automatic rules again.
     *
     * @throws AttendanceException employee_not_found (404), future_mark (422)
     */
    public function mark(User $account, int $employeeId, string $date, string $status, ?string $note, Carbon $now): void
    {
        // withTrashed: a month that has already happened can still be put
        // right after the employee has left.
        $employee = $this->employee($employeeId, false);
        $today    = $now->format('Y-m-d');

        if ($date > $today && !in_array($status, ['leave', 'clear'], true)) {
            throw new AttendanceException('future_mark', 'A future date can only be marked Leave or cleared.', 422);
        }

        $existing = Attendance::where('user_id', $employee->id)->where('date', $date)->first();
        $from     = $existing?->state();

        if ($status === 'clear') {
            if ($existing) {
                $existing->delete();
                $this->events->record('clear', (int) $account->id, (int) $employee->id, ['date' => $date, 'from' => $from]);
            }

            return;
        }

        $statusId = (int) array_search($status, Attendance::STATES, true);
        $keep     = $statusId === Attendance::PRESENT && $existing && (int) $existing->status === Attendance::PRESENT;

        Attendance::updateOrCreate(['user_id' => $employee->id, 'date' => $date], [
            'status' => $statusId,
            // A Present that was already Present keeps the time it was typed
            // and its late fine; anything else has neither.
            'signed_in_time' => $keep ? $existing->signed_in_time : null,
            'late_minutes'   => $keep ? $existing->late_minutes : null,
            'fine'           => $keep ? $existing->fine : null,
            'source'      => Attendance::SOURCE_ADMIN,
            'device_id'   => null,
            'recorded_by' => (int) $account->id,
            'recorded_at' => $now->format('Y-m-d H:i:s'),
            'note'        => $note,
        ]);

        $this->events->record('mark', (int) $account->id, (int) $employee->id, [
            'date' => $date,
            'from' => $from,
            'to'   => $status,
            'note' => $note,
        ]);
    }

    // ----------------------------------------------------- rules and days

    /**
     * The rules apply from the moment they are saved and never touch a day
     * that is already recorded - but a change that reopens today (a later last
     * time, or today turning off or closed) takes today's automatic absences
     * back out.
     *
     * @throws AttendanceException invalid_window (422)
     */
    public function saveSettings(User $account, array $values, Carbon $now): void
    {
        if ((string) ($values['opens_at'] ?? '') >= (string) ($values['last_time'] ?? '')) {
            throw new AttendanceException('invalid_window', 'The opening time must be before the last time.', 422);
        }

        if ((string) ($values['closes_at'] ?? '') < (string) ($values['last_time'] ?? '')) {
            throw new AttendanceException('closes_before_last_time', 'Shift-in cannot close before the last time.', 422);
        }

        // An employee with a last time of their own must be left a window too.
        $early = AttendancePin::where('user_id', '!=', AttendancePinService::ADMIN_ROW)
            ->whereNotNull('last_time')
            ->where('last_time', '<=', (string) $values['opens_at'])
            ->orderBy('last_time')
            ->first();

        if ($early) {
            throw new AttendanceException(
                'opens_after_employee_time',
                'The opening time must be before every employee\'s own last time.',
                422,
                [
                    'employee'  => User::withTrashed()->find($early->user_id)?->name,
                    'last_time' => (string) $early->last_time,
                ]
            );
        }

        $before = AttendanceRules::load()->toArray();
        AttendanceRules::save($values);
        $rules = AttendanceRules::load();
        $after = $rules->toArray();

        $changed = array_keys(array_filter($after, fn($value, $key) => $value !== ($before[$key] ?? null), ARRAY_FILTER_USE_BOTH));

        if ($changed !== []) {
            $this->events->record('settings_changed', (int) $account->id, null, [
                'from' => array_intersect_key($before, array_flip($changed)),
                'to'   => array_intersect_key($after, array_flip($changed)),
            ]);
        }

        $this->days->reopenToday($rules, $now);
        $this->days->closeDue($rules, $now);
    }

    public function saveDay(User $account, string $date, ?string $kind, ?string $note, Carbon $now): void
    {
        $kindId = $kind === null ? null : (int) array_search($kind, AttendanceDay::KINDS, true);

        $this->days->setSpecialDay($date, $kindId, $note, (int) $account->id, AttendanceRules::load(), $now);
    }

    // ------------------------------------------------------------- devices

    /** @return array{0: AttendanceDevice, 1: Cookie} */
    public function approveDevice(Request $request, User $account, string $name, Carbon $now): array
    {
        return $this->devices->approve($request, $name, (int) $account->id, $now);
    }

    public function removeDevice(User $account, int $deviceId, Carbon $now): void
    {
        $device = $this->devices->revoke($deviceId, $now);

        $this->events->record('device_removed', (int) $account->id, null, ['name' => $device->name], $device->id);
    }

    // ------------------------------------------------------------ internals

    private function specialDays(Carbon $now): array
    {
        return AttendanceDay::where('by_admin', true)
            ->where('date', '>=', $now->copy()->subDays(self::SPECIAL_DAYS_BACK)->format('Y-m-d'))
            ->orderBy('date')
            ->get(['date', 'kind', 'note'])
            ->map(fn(AttendanceDay $day) => [
                'date' => substr((string) $day->date, 0, 10),
                'kind' => AttendanceDay::KINDS[(int) $day->kind] ?? 'working',
                'note' => $day->note,
            ])
            ->values()
            ->all();
    }
}
