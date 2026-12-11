<?php

namespace App\Services\Attendance;

use App\Enums\Status;
use App\Models\Attendance;
use App\Models\AttendanceDay;
use App\Models\AttendanceDevice;
use App\Models\AttendancePin;
use App\Models\User;
use App\Support\AttendanceClock;
use App\Support\AttendanceException;
use App\Support\AttendanceRules;
use App\Support\BranchAccess;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The shop floor: the board staff look at and the sign-in they tap.
 *
 * Both begin by closing the days that are due, so an absence is written by
 * whichever attendance request comes first after the last time and nothing has
 * to be scheduled.
 */
class AttendanceService
{
    /** Rows still carry `locked`/`minutes_left`; with no PIN nothing locks. */
    private const NO_LOCK = ['locked' => false, 'minutes_left' => 0];

    public function __construct(
        private readonly AttendanceDayService $days,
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
        $ownTimes  = AttendancePin::whereIn('user_id', $employees->pluck('id')->all())->pluck('last_time', 'user_id');

        return [
            'now'       => $now->format('Y-m-d H:i:s'),
            'date'      => $today,
            'weekday'   => AttendanceClock::weekday($today),
            'day'       => ['kind' => AttendanceDay::KINDS[$day['kind']] ?? 'working', 'note' => $day['note']],
            'window'    => [
                'opens_at'  => $rules->opensAt,
                'last_time' => $rules->lastTime,
                'closes_at' => $rules->closesAt,
                'state'     => $rules->windowState($now),
            ],
            'max_tries' => $rules->maxTries,
            'fine_per_minute' => $rules->finePerMinute,
            'device'    => [
                'required' => $rules->devicesOnly,
                'approved' => $device !== null,
                'name'     => $device?->name,
            ],
            'employees' => $employees->map(fn(User $employee) => $this->employeeRow(
                $employee,
                $records->get($employee->id),
                self::NO_LOCK,
                $this->timeOf($ownTimes->get($employee->id), $rules, $now)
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
    public function signIn(Request $request, User $account, int $employeeId, AttendanceRules $rules, Carbon $now): array
    {
        // 1. The days that are due are closed first.
        $this->days->closeDue($rules, $now);

        $today  = $now->format('Y-m-d');
        $device = $this->devices->current($request);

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
        $time     = $this->timeOf(AttendancePin::where('user_id', $employee->id)->value('last_time'), $rules, $now);

        // 4. Already Present: the record is read back without looking at the
        //    clock, so a retry after a lost connection never reads
        //    "closed".
        if ($record && (int) $record->status === Attendance::PRESENT) {
            return [
                'already'  => true,
                'employee' => $this->employeeRow($employee, $record, self::NO_LOCK, $time),
                'cookie'   => $this->stampDevice($device, $request, $now),
            ];
        }

        // 5. Not a working day, before the opening time, or after shift-in
        //    closed (12:30). Between the last time and the closing it is
        //    allowed since 2026-12-03 - late, with a fine.
        $this->requireOpenDay($today, $rules, $now, $time['last_time']);

        $late = $rules->lateMinutes($now, $time['last_time']);
        $fine = $late > 0 ? $late * $rules->finePerMinute : null;

        // 6. The admin has already decided this day for them.
        if ($record && (int) $record->source === Attendance::SOURCE_ADMIN) {
            throw new AttendanceException(
                'marked_by_admin',
                'The admin has already marked this employee for today.',
                409,
                ['state' => $record->state()]
            );
        }

        // 7 + 8 were the employee's PIN (lock, then compare) until the owner
        // removed it on 2026-12-03: a tap on the row is the shift-in now.

        // 9. Present, at the server's Dhaka time.
        $record = $this->recordPresent($employee, $today, $account, $device?->id, $now, $late > 0 ? $late : null, $fine);

        $this->events->record('sign_in', (int) $account->id, (int) $employee->id, array_filter([
            'time'         => $now->format('H:i:s'),
            'late_minutes' => $record->late_minutes,
            'fine'         => $record->fine,
        ], fn($value) => $value !== null), $device?->id);
        $this->tellTheShop((int) $record->id, (int) $account->id, $device?->id, $rules);

        return [
            'already'  => false,
            'employee' => $this->employeeRow($employee, $record, self::NO_LOCK, $time),
            'cookie'   => $this->stampDevice($device, $request, $now),
        ];
    }

    /**
     * Stamps the approved device as used and hands back its renewed cookie
     * when one is due. Only on the two answers that carry a cookie back: a
     * refusal sends none, so renewing there moved the row's date forward while
     * the browser kept its old cookie - and a till that met one wrong PIN a
     * month would never have been renewed at all.
     */
    private function stampDevice(?AttendanceDevice $device, Request $request, Carbon $now): ?Cookie
    {
        return $device ? $this->devices->used($device, $request, $now) : null;
    }

    /**
     * The Telegram message to the shop chat (the owner's request of
     * 2026-11-13), sent once the answer has gone back to the till - the way
     * the POS alerts are sent - so a slow or broken Telegram never keeps the
     * employee waiting. Only a sign-in that was accepted now: never a retry
     * that reads an earlier one back, a refusal or an admin mark.
     */
    private function tellTheShop(int $recordId, int $accountId, ?int $deviceId, AttendanceRules $rules): void
    {
        if (!$rules->telegramSignIn) {
            return;
        }

        app()->terminating(fn() => app(AttendanceTelegramNotificationService::class)->signedIn($recordId, $accountId, $deviceId));
    }

    /** One board row. Never a PIN, a hash or anything but today's state. */
    public function employeeRow(User $employee, ?Attendance $record, array $lock, array $time): array
    {
        return [
            'id'           => (int) $employee->id,
            'name'         => $employee->name,
            'state'        => $record ? $record->state() : 'waiting',
            'time'         => $record?->signed_in_time,
            // A late shift-in: minutes past the last time and the taka fine.
            'late_minutes' => $record?->late_minutes,
            'fine'         => $record?->fine,
            'by_admin'     => $record !== null && (int) $record->source === Attendance::SOURCE_ADMIN,
            'locked'       => (bool) $lock['locked'],
            'minutes_left' => (int) $lock['minutes_left'],
            // The window as it applies to this one employee (see timeOf()):
            // 'late' means a shift-in now is fined, 'after' that it has closed.
            'last_time'    => $time['last_time'],
            'closes_at'    => $time['closes_at'],
            'own_time'     => (bool) $time['own_time'],
            'window'       => $time['window'],
        ];
    }

    /**
     * The sign-in window as it applies to one employee: the last time (their
     * own when the admin gave them one beside their PIN, otherwise the shop's)
     * and where "now" stands in it.
     *
     * @return array{last_time: string, closes_at: string, own_time: bool, window: string}
     */
    private function timeOf(mixed $own, AttendanceRules $rules, Carbon $now): array
    {
        $last = $rules->lastTimeFor($own);

        return [
            'last_time' => $last,
            'closes_at' => $rules->closeTimeFor($last),
            'own_time'  => AttendanceRules::isTime($own),
            'window'    => $rules->windowState($now, $last),
        ];
    }

    // ------------------------------------------------------------ internals

    /**
     * @throws AttendanceException off_day, closed_day, not_open_yet, closed_for_today
     */
    private function requireOpenDay(string $today, AttendanceRules $rules, Carbon $now, string $lastTime): void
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

        $state = $rules->windowState($now, $lastTime);

        if ($state === AttendanceRules::BEFORE) {
            throw new AttendanceException('not_open_yet', 'Sign-in is not open yet.', 409, ['opens_at' => $rules->opensAt]);
        }

        if ($state === AttendanceRules::AFTER) {
            // `last_time` here is when shift-in closed, which is what the
            // page says ("closed at 12:30 PM").
            throw new AttendanceException('closed_for_today', 'Shift-in has closed for today.', 409, [
                'last_time' => $rules->closeTimeFor($lastTime),
            ]);
        }
    }

    /**
     * Two requests at once cannot make two records: (user_id, date) is unique
     * and the loser reads the first one back. An automatic absence from a day
     * that was reopened is replaced; a PIN or admin record never is.
     */
    private function recordPresent(User $employee, string $today, User $account, ?int $deviceId, Carbon $now, ?int $lateMinutes, ?int $fine): Attendance
    {
        $attributes = [
            'status'         => Attendance::PRESENT,
            'signed_in_time' => $now->format('H:i:s'),
            'late_minutes'   => $lateMinutes,
            'fine'           => $fine,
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

    /** Active employees on the attendance list that the signed-in account may see. */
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
