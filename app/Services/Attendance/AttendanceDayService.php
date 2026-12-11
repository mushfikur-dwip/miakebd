<?php

namespace App\Services\Attendance;

use App\Enums\Status;
use App\Models\Attendance;
use App\Models\AttendanceDay;
use App\Models\AttendancePin;
use App\Models\User;
use App\Support\AttendanceRules;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What each date is, and the lazy closing that turns "nobody signed in" into
 * an Absent record.
 *
 * Nothing is scheduled: the board, a sign-in and every accepted admin request
 * close the days that are due first, oldest first, so the host's cron can stop
 * without the shop losing a month. The work is written with unique keys and is
 * safe to run twice or from two requests at once.
 *
 * Closing is shop-wide and never branch-filtered: a day is closed for the
 * whole shop or not at all, whoever happened to open the page.
 */
class AttendanceDayService
{
    /** The first catch-up never reaches further back than this. */
    public const MAX_CATCH_UP_DAYS = 366;

    public function __construct(private readonly AttendanceEventLog $events)
    {
    }

    /**
     * Today's kind as it stands now: an admin-set row decides, otherwise the
     * weekly rule. A row written only by closing does not, so a change of
     * rules can still reopen the day.
     */
    public function liveKind(string $date, AttendanceRules $rules): array
    {
        $row = AttendanceDay::where('date', $date)->where('by_admin', true)->first();

        if ($row) {
            return ['kind' => (int) $row->kind, 'note' => $row->note];
        }

        return $this->weekly($date, $rules);
    }

    /**
     * The settled kind of a date: whatever row exists - admin-set or written
     * when the day closed - else the weekly rule. A closed day therefore keeps
     * the kind it was closed with, so a later change of off days never rewrites
     * a month that is already recorded.
     */
    public function kind(string $date, AttendanceRules $rules): array
    {
        $row = AttendanceDay::where('date', $date)->first();

        if ($row) {
            return ['kind' => (int) $row->kind, 'note' => $row->note];
        }

        return $this->weekly($date, $rules);
    }

    /**
     * The kind of every date from $from to $to, in one query - what the month
     * sheet needs.
     *
     * @return array<string, array{kind: int, note: ?string}>
     */
    public function kindsBetween(string $from, string $to, AttendanceRules $rules): array
    {
        $stored = AttendanceDay::whereBetween('date', [$from, $to])
            ->get(['date', 'kind', 'note'])
            ->keyBy(fn(AttendanceDay $day) => substr((string) $day->date, 0, 10));

        $kinds = [];
        for ($date = $from; $date <= $to; $date = $this->nextDate($date)) {
            $row = $stored->get($date);

            $kinds[$date] = $row
                ? ['kind' => (int) $row->kind, 'note' => $row->note]
                : $this->weekly($date, $rules);
        }

        return $kinds;
    }

    /**
     * Closes every date that is due, oldest first. A date before today is
     * due; today is due, employee by employee, once shift-in has closed for
     * them (12:30 since 2026-12-03, or their own later last time).
     */
    public function closeDue(AttendanceRules $rules, Carbon $now): void
    {
        $start = $this->firstDueDate($now);
        if ($start === null) {
            return;
        }

        $today = $now->format('Y-m-d');

        // Deploy day of 2026-12-03: the rule before it made people Absent at
        // the last time (10:16). Those absences, written before shift-in now
        // closes, are taken back while their owners can still shift in late.
        if (Attendance::where('date', $today)->where('source', Attendance::SOURCE_AUTO)
            ->where('recorded_at', '<=', $today . ' ' . $rules->closesAt . ':59')->exists()) {
            $this->reopenToday($rules, $now);
            $start = $this->firstDueDate($now) ?? $start;
        }

        for ($date = $start; $date <= $today; $date = $this->nextDate($date)) {
            if ($date === $today) {
                $this->closeToday($rules, $now);

                break;
            }

            $this->closeDate($date, $rules, $now);
        }
    }

    /**
     * Today was closed, and under these rules it is not due any more - a later
     * last time, or today turned into an off or closed day. The automatic
     * absences go and today is open again.
     */
    public function reopenToday(AttendanceRules $rules, Carbon $now): void
    {
        // Called after anything that decides who is due today has changed: the
        // rules, one employee's own last time, or the kind of day. An automatic
        // absence written today stands only while its owner is still due.
        $today   = $now->format('Y-m-d');
        $working = (int) $this->liveKind($today, $rules)['kind'] === AttendanceDay::WORKING;
        $time    = $now->format('H:i');
        $times   = $working ? $this->trackedLastTimes($today, $rules) : [];
        $auto    = Attendance::where('date', $today)->where('source', Attendance::SOURCE_AUTO);

        if (!$working) {
            $auto->delete();
        } else {
            $notDue = array_keys(array_filter($times, fn(string $last) => $time <= $last));

            if ($notDue !== []) {
                $auto->whereIn('user_id', $notDue)->delete();
            }
        }

        // The day itself is open again unless everybody is still due.
        $row = AttendanceDay::where('date', $today)->first();

        if (!$row || blank($row->closed_at) || ($working && $time > $this->closingTime($times, $rules))) {
            return;
        }

        if ($row->by_admin) {
            $row->update(['closed_at' => null]);

            return;
        }

        $row->delete();
    }

    /**
     * The admin's own word on one date: Closed (a holiday), Working (open on
     * an off day), or null to drop back to the weekly rule.
     */
    public function setSpecialDay(string $date, ?int $kind, ?string $note, int $actorId, AttendanceRules $rules, Carbon $now): void
    {
        $today = $now->format('Y-m-d');

        if ($kind === null) {
            $this->clearSpecialDay($date, $rules, $actorId);
        } else {
            AttendanceDay::updateOrCreate(
                ['date' => $date],
                ['kind' => $kind, 'note' => $note, 'by_admin' => true, 'set_by' => $actorId]
            );
        }

        $effective = (int) $this->liveKind($date, $rules)['kind'];

        if ($date < $today) {
            // A past date is put right in place: the closed pointer is left
            // alone, so any day still unclosed before this one is closed in
            // its own turn.
            if ($effective === AttendanceDay::WORKING) {
                $this->writeAbsences($date, $now);
            } else {
                Attendance::where('date', $date)->where('source', Attendance::SOURCE_AUTO)->delete();
            }
        } elseif ($date === $today) {
            $this->reopenToday($rules, $now);
            $this->closeDue($rules, $now);
        }
        // A future date simply waits.

        $this->events->record('special_day', $actorId, null, [
            'date' => $date,
            'kind' => $kind === null ? null : (AttendanceDay::KINDS[$kind] ?? null),
            'note' => $note,
        ]);
    }

    // ------------------------------------------------------------ internals

    /**
     * Drops the admin's row. A date that has already been closed keeps its row
     * (and its `closed_at`) with the weekly kind written in, so the catch-up
     * pointer does not move backwards.
     */
    private function clearSpecialDay(string $date, AttendanceRules $rules, int $actorId): void
    {
        $row = AttendanceDay::where('date', $date)->first();
        if (!$row) {
            return;
        }

        if (blank($row->closed_at)) {
            $row->delete();

            return;
        }

        $row->update([
            'kind'     => $this->weekly($date, $rules)['kind'],
            'note'     => null,
            'by_admin' => false,
            'set_by'   => $actorId,
        ]);
    }

    private function weekly(string $date, AttendanceRules $rules): array
    {
        return [
            'kind' => $rules->isOffDay($date) ? AttendanceDay::OFF : AttendanceDay::WORKING,
            'note' => null,
        ];
    }

    /**
     * Today, in stages. Each tracked employee becomes Absent once shift-in
     * has closed for them - the shop's closing time (12:30), or their own
     * last time when that is later - and the day itself is closed only when
     * that is true of everybody. Between the last time and the closing a
     * shift-in is late and fined, never Absent.
     *
     * Until the day is closed this runs on every attendance request, so an
     * automatic absence the admin cleared today comes back while its owner is
     * still due. A sign-in or an admin mark is never touched.
     */
    private function closeToday(AttendanceRules $rules, Carbon $now): void
    {
        $today = $now->format('Y-m-d');

        if ((int) $this->liveKind($today, $rules)['kind'] !== AttendanceDay::WORKING) {
            return;
        }

        $time  = $now->format('H:i');
        $times = $this->trackedLastTimes($today, $rules);
        $due   = array_keys(array_filter($times, fn(string $last) => $time > $last));

        if ($due !== []) {
            $this->writeAbsences($today, $now, $due);
        }

        if ($time > $this->closingTime($times, $rules)) {
            $this->closeDate($today, $rules, $now);
        }
    }

    /**
     * [employee id => when shift-in closes for them] for every active
     * employee who is tracked on $date.
     *
     * @return array<int, string>
     */
    private function trackedLastTimes(string $date, AttendanceRules $rules): array
    {
        $pins = AttendancePin::where('user_id', '!=', AttendancePinService::ADMIN_ROW)
            ->whereNotNull('tracked_from')
            ->where('tracked_from', '<=', $date)
            ->get(['user_id', 'last_time']);

        if ($pins->isEmpty()) {
            return [];
        }

        $active = User::employees()
            ->where('status', Status::ACTIVE)
            ->whereIn('id', $pins->pluck('user_id')->all())
            ->pluck('id')
            ->map(fn($id) => (int) $id)
            ->all();

        $times = [];
        foreach ($pins as $pin) {
            if (in_array((int) $pin->user_id, $active, true)) {
                // When shift-in closes for them (12:30, or their own later
                // last time): until then a late shift-in is still allowed.
                $times[(int) $pin->user_id] = $rules->closeTimeFor($rules->lastTimeFor($pin->last_time));
            }
        }

        return $times;
    }

    /** The time after which nobody can still sign in today. */
    private function closingTime(array $times, AttendanceRules $rules): string
    {
        return max([$rules->closeTimeFor(), ...array_values($times)]);
    }

    /**
     * Where the catch-up starts: the day after the newest closed date, else
     * the earliest day any employee has been tracked from. Nothing to do while
     * no employee has a PIN.
     */
    private function firstDueDate(Carbon $now): ?string
    {
        $closed = AttendanceDay::whereNotNull('closed_at')->max('date');

        $start = $closed
            ? $this->nextDate(substr((string) $closed, 0, 10))
            : $this->earliestTrackedFrom();

        if ($start === null) {
            return null;
        }

        // However long the page has been left alone, one request never walks
        // more than a year of dates.
        $floor = $now->copy()->subDays(self::MAX_CATCH_UP_DAYS)->format('Y-m-d');

        return max($start, $floor);
    }

    private function earliestTrackedFrom(): ?string
    {
        $date = AttendancePin::where('user_id', '!=', AttendancePinService::ADMIN_ROW)
            ->whereNotNull('tracked_from')
            ->min('tracked_from');

        return $date ? substr((string) $date, 0, 10) : null;
    }

    /** One date, in one transaction: the day row, then the day's absences. */
    private function closeDate(string $date, AttendanceRules $rules, Carbon $now): void
    {
        $kind  = $this->kind($date, $rules);
        $stamp = $now->format('Y-m-d H:i:s');

        DB::transaction(function () use ($date, $kind, $stamp, $now) {
            AttendanceDay::insertOrIgnore([
                'date'       => $date,
                'kind'       => $kind['kind'],
                'note'       => $kind['note'],
                'by_admin'   => false,
                'closed_at'  => $stamp,
                'set_by'     => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // An admin-set row was already there: it keeps its kind and note
            // and only gains the stamp.
            AttendanceDay::where('date', $date)->whereNull('closed_at')->update(['closed_at' => $stamp]);

            if ($kind['kind'] === AttendanceDay::WORKING) {
                $this->writeAbsences($date, $now);
            }
        });
    }

    /**
     * An Absent for every active employee tracked on $date who has no record
     * of their own. insertOrIgnore and the unique (user_id, date) key mean a
     * sign-in or an admin mark is never overwritten, and two requests closing
     * at once cannot double up.
     */
    private function writeAbsences(string $date, Carbon $now, ?array $only = null): void
    {
        $trackedIds = AttendancePin::where('user_id', '!=', AttendancePinService::ADMIN_ROW)
            ->whereNotNull('tracked_from')
            ->where('tracked_from', '<=', $date)
            ->when($only !== null, fn($pins) => $pins->whereIn('user_id', $only))
            ->pluck('user_id')
            ->all();

        if ($trackedIds === []) {
            return;
        }

        $employees = User::employees()
            ->where('status', Status::ACTIVE)
            ->whereIn('id', $trackedIds)
            ->pluck('id');

        if ($employees->isEmpty()) {
            return;
        }

        $stamp = $now->format('Y-m-d H:i:s');

        Attendance::insertOrIgnore($employees->map(fn($id) => [
            'user_id'        => $id,
            'date'           => $date,
            'status'         => Attendance::ABSENT,
            'signed_in_time' => null,
            'source'         => Attendance::SOURCE_AUTO,
            'device_id'      => null,
            'recorded_by'    => null,
            'recorded_at'    => $stamp,
            'note'           => null,
            'created_at'     => now(),
            'updated_at'     => now(),
        ])->all());
    }

    private function nextDate(string $date): string
    {
        return Carbon::createFromFormat('Y-m-d H:i:s', $date . ' 12:00:00', 'UTC')
            ->addDay()
            ->format('Y-m-d');
    }
}
