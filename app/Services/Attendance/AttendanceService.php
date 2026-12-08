<?php

namespace App\Services\Attendance;

use App\Enums\Status;
use App\Models\Attendance;
use App\Models\AttendanceDay;
use App\Models\AttendancePin;
use App\Models\User;
use App\Support\AttendanceClock;
use App\Support\AttendanceException;
use App\Support\AttendanceRules;
use App\Support\BranchAccess;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * The shop floor: the board staff look at and the sign-in they tap.
 *
 * Both begin by closing the days that are due, so an absence is written by
 * whichever attendance request comes first after the last time and nothing has
 * to be scheduled.
 */
class AttendanceService
{
    public function __construct(
        private readonly AttendanceDayService $days,
        private readonly AttendancePinService $pins,
        private readonly AttendanceDeviceService $devices,
        private readonly AttendanceEventLog $events
    ) {
    }

    /** The whole screen in one answer: the server's clock, today, and the rows. */
    public function board(Request $request, User $account, AttendanceRules $rules, Carbon $now): array
    {
        $this->days->closeDue($rules, $now);

        $today  = $now->format('Y-m-d');
        $day    = $this->days->liveKind($today, $rules);
        $device = $this->devices->current($request);

        $employees = $this->trackedEmployees();
        $records   = Attendance::where('date', $today)
            ->whereIn('user_id', $employees->pluck('id')->all())
            ->get()
            ->keyBy('user_id');

        return [
            'now'       => $now->format('Y-m-d H:i:s'),
            'date'      => $today,
            'weekday'   => AttendanceClock::weekday($today),
            'day'       => ['kind' => AttendanceDay::KINDS[$day['kind']] ?? 'working', 'note' => $day['note']],
            'window'    => [
                'opens_at'  => $rules->opensAt,
                'last_time' => $rules->lastTime,
                'state'     => $rules->windowState($now),
            ],
            'max_tries' => $rules->maxTries,
            'device'    => [
                'required' => $rules->devicesOnly,
                'approved' => $device !== null,
                'name'     => $device?->name,
            ],
            'employees' => $employees->map(fn(User $employee) => $this->employeeRow(
                $employee,
                $records->get($employee->id),
                $this->pins->lockState(AttendancePinService::SCOPE_EMPLOYEE, (int) $employee->id, $now)
            ))->values()->all(),
        ];
    }

    /**
     * The nine steps the design fixes, in order.
     *
     * @return array{already: bool, employee: array, cookie: ?\Symfony\Component\HttpFoundation\Cookie}
     *
     * @throws AttendanceException
     */
    public function signIn(Request $request, User $account, int $employeeId, mixed $pin, AttendanceRules $rules, Carbon $now): array
    {
        // 1. The days that are due are closed first.
        $this->days->closeDue($rules, $now);

        $today  = $now->format('Y-m-d');
        $device = $this->devices->current($request);
        $cookie = $device ? $this->devices->used($device, $request, $now) : null;

        // 2. Approved devices only, and this browser is not one.
        if ($rules->devicesOnly && $device === null) {
            throw new AttendanceException(
                'device_not_approved',
                'This device is not approved for attendance.',
                403
            );
        }

        // 3. Not tracked, or not this account's to see.
        $employee = $this->trackedEmployee($employeeId);
        $record   = Attendance::where('user_id', $employee->id)->where('date', $today)->first();

        // 4. Already Present: the record is read back without looking at the
        //    PIN or the clock, so a retry after a lost connection never reads
        //    "closed".
        if ($record && (int) $record->status === Attendance::PRESENT) {
            return [
                'already'  => true,
                'employee' => $this->employeeRow($employee, $record, $this->lockOf($employee, $now)),
                'cookie'   => $cookie,
            ];
        }

        // 5. Not a working day, or outside the window.
        $this->requireOpenDay($today, $rules, $now);

        // 6. The admin has already decided this day for them.
        if ($record && (int) $record->source === Attendance::SOURCE_ADMIN) {
            throw new AttendanceException(
                'marked_by_admin',
                'The admin has already marked this employee for today.',
                409,
                ['state' => $record->state()]
            );
        }

        // 7 + 8. Locked, or wrong - the try is saved before the refusal.
        $this->pins->checkEmployee($employee->id, $pin, (int) $account->id, $rules, $now);

        // 9. Present, at the server's Dhaka time.
        $record = $this->recordPresent($employee, $today, $account, $device?->id, $now);

        $this->events->record('sign_in', (int) $account->id, (int) $employee->id, ['time' => $now->format('H:i:s')], $device?->id);

        return [
            'already'  => false,
            'employee' => $this->employeeRow($employee, $record, ['locked' => false, 'minutes_left' => 0]),
            'cookie'   => $cookie,
        ];
    }

    /** One board row. Never a PIN, a hash or anything but today's state. */
    public function employeeRow(User $employee, ?Attendance $record, array $lock): array
    {
        return [
            'id'           => (int) $employee->id,
            'name'         => $employee->name,
            'state'        => $record ? $record->state() : 'waiting',
            'time'         => $record?->signed_in_time,
            'by_admin'     => $record !== null && (int) $record->source === Attendance::SOURCE_ADMIN,
            'locked'       => (bool) $lock['locked'],
            'minutes_left' => (int) $lock['minutes_left'],
        ];
    }

    // ------------------------------------------------------------ internals

    /**
     * @throws AttendanceException off_day, closed_day, not_open_yet, closed_for_today
     */
    private function requireOpenDay(string $today, AttendanceRules $rules, Carbon $now): void
    {
        $day = $this->days->liveKind($today, $rules);

        if ((int) $day['kind'] === AttendanceDay::OFF) {
            throw new AttendanceException('off_day', 'Today is the weekly off day.', 409, [
                'weekday' => AttendanceClock::weekday($today),
            ]);
        }

        if ((int) $day['kind'] === AttendanceDay::CLOSED) {
            throw new AttendanceException('closed_day', 'The shop is closed today.', 409, ['note' => $day['note']]);
        }

        $state = $rules->windowState($now);

        if ($state === AttendanceRules::BEFORE) {
            throw new AttendanceException('not_open_yet', 'Sign-in is not open yet.', 409, ['opens_at' => $rules->opensAt]);
        }

        if ($state === AttendanceRules::AFTER) {
            throw new AttendanceException('closed_for_today', 'Sign-in has closed for today.', 409, ['last_time' => $rules->lastTime]);
        }
    }

    /**
     * Two requests at once cannot make two records: (user_id, date) is unique
     * and the loser reads the first one back. An automatic absence from a day
     * that was reopened is replaced; a PIN or admin record never is.
     */
    private function recordPresent(User $employee, string $today, User $account, ?int $deviceId, Carbon $now): Attendance
    {
        $attributes = [
            'status'         => Attendance::PRESENT,
            'signed_in_time' => $now->format('H:i:s'),
            'source'         => Attendance::SOURCE_PIN,
            'device_id'      => $deviceId,
            'recorded_by'    => (int) $account->id,
            'recorded_at'    => $now->format('Y-m-d H:i:s'),
            'note'           => null,
        ];

        $record = Attendance::createOrFirst(['user_id' => $employee->id, 'date' => $today], $attributes);

        if (!$record->wasRecentlyCreated && (int) $record->source === Attendance::SOURCE_AUTO) {
            $record->update($attributes);
        }

        return $record;
    }

    private function lockOf(User $employee, Carbon $now): array
    {
        return $this->pins->lockState(AttendancePinService::SCOPE_EMPLOYEE, (int) $employee->id, $now);
    }

    /**
     * @throws AttendanceException employee_not_found (404)
     */
    private function trackedEmployee(int $employeeId): User
    {
        $employee = $this->trackedQuery()->find($employeeId);

        if (!$employee) {
            // The branch middleware does not look at employee_id, so this is
            // what keeps one branch's till away from another's people.
            throw new AttendanceException('employee_not_found', 'That employee is not on this attendance list.', 404);
        }

        return $employee;
    }

    private function trackedEmployees(): \Illuminate\Database\Eloquent\Collection
    {
        return $this->trackedQuery()->orderBy('name')->get(['id', 'name']);
    }

    /** Active employees with a PIN that the signed-in account may see. */
    private function trackedQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return User::employees()
            ->where('status', Status::ACTIVE)
            ->worksAt(BranchAccess::current()->ids())
            ->whereIn('id', AttendancePin::query()
                ->where('user_id', '!=', AttendancePinService::ADMIN_ROW)
                ->select('user_id'));
    }
}
