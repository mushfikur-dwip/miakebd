<?php

namespace App\Services\Attendance;

use App\Enums\Status;
use App\Models\Attendance;
use App\Models\AttendanceDay;
use App\Models\AttendancePin;
use App\Models\User;
use App\Support\AttendanceClock;
use App\Support\AttendanceRules;
use App\Support\BranchAccess;
use Carbon\Carbon;

/**
 * The Month tab's grid: one row per employee, one cell per day of the month.
 *
 * Rows are the employees who are tracked now plus anyone - deactivated or even
 * deleted - who has a record in that month, so a past month always reads the
 * same however the staff list has changed since.
 */
class AttendanceSheetService
{
    /** What one cell prints. */
    public const PRESENT   = 'P';
    public const ABSENT    = 'A';
    public const LEAVE     = 'L';
    public const OFF_DAY   = '-';
    public const CLOSED    = 'H';
    public const UNDECIDED = '.';
    public const BLANK     = '';

    private const MARKS = [
        Attendance::PRESENT => self::PRESENT,
        Attendance::ABSENT  => self::ABSENT,
        Attendance::LEAVE   => self::LEAVE,
    ];

    public function __construct(private readonly AttendanceDayService $days)
    {
    }

    public function month(string $month, ?int $outletId, BranchAccess $access, AttendanceRules $rules, Carbon $now): array
    {
        $first = Carbon::createFromFormat('Y-m-d H:i:s', $month . '-01 12:00:00', AttendanceClock::ZONE);
        $from  = $first->format('Y-m-d');
        $to    = $first->copy()->endOfMonth()->format('Y-m-d');
        $today = $now->format('Y-m-d');

        $kinds     = $this->days->kindsBetween($from, $to, $rules);
        $employees = $this->employees($month, $from, $to, $outletId, $access);
        $ids       = $employees->pluck('id')->all();

        $records = Attendance::whereBetween('date', [$from, $to])
            ->whereIn('user_id', $ids)
            ->get()
            ->groupBy('user_id');

        $trackedFrom = AttendancePin::whereIn('user_id', $ids)->pluck('tracked_from', 'user_id');
        $actors      = User::withTrashed()
            ->whereIn('id', $records->flatten()->pluck('recorded_by')->filter()->unique()->all())
            ->pluck('name', 'id');

        $days = [];
        foreach (array_keys($kinds) as $date) {
            $days[] = [
                'date'    => $date,
                'day'     => (int) substr($date, 8, 2),
                'weekday' => AttendanceClock::weekday($date),
                'kind'    => AttendanceDay::KINDS[$kinds[$date]['kind']] ?? 'working',
                'note'    => $kinds[$date]['note'],
            ];
        }

        return [
            'month' => $month,
            'today' => $today,
            'days'  => $days,
            'rows'  => $employees->map(fn(User $employee) => $this->row(
                $employee,
                ($records->get($employee->id) ?? collect())->keyBy(fn(Attendance $record) => substr((string) $record->date, 0, 10)),
                $kinds,
                $trackedFrom->get($employee->id),
                $today,
                $actors
            ))->values()->all(),
        ];
    }

    // ------------------------------------------------------------ internals

    private function row(
        User $employee,
        \Illuminate\Support\Collection $records,
        array $kinds,
        mixed $trackedFrom,
        string $today,
        \Illuminate\Support\Collection $actors
    ): array {
        $tracked = blank($trackedFrom) ? null : substr((string) $trackedFrom, 0, 10);

        $cells   = [];
        $details = [];
        $totals  = ['present' => 0, 'absent' => 0, 'leave' => 0, 'late' => 0, 'fine' => 0];

        foreach ($kinds as $date => $kind) {
            $record = $records->get($date);

            if ($record) {
                $cells[] = self::MARKS[(int) $record->status] ?? self::BLANK;
                $totals[$record->state()] = ($totals[$record->state()] ?? 0) + 1;
                if ((int) $record->fine > 0 || (int) $record->late_minutes > 0) {
                    $totals['late']++;
                    $totals['fine'] += (int) $record->fine;
                }
                $details[$date] = [
                    'source' => $record->sourceName(),
                    'time'   => $record->signed_in_time,
                    'late_minutes' => $record->late_minutes,
                    'fine'         => $record->fine,
                    'note'   => $record->note,
                    'by'     => $record->recorded_by ? ($actors[$record->recorded_by] ?? null) : null,
                    'at'     => $record->recorded_at,
                ];

                continue;
            }

            // An off or closed day shows its sign on every row without a
            // record, even before the employee was tracked.
            if ((int) $kind['kind'] === AttendanceDay::OFF) {
                $cells[] = self::OFF_DAY;

                continue;
            }

            if ((int) $kind['kind'] === AttendanceDay::CLOSED) {
                $cells[] = self::CLOSED;

                continue;
            }

            if ($tracked === null || $date < $tracked || $date > $today) {
                $cells[] = self::BLANK;

                continue;
            }

            $cells[] = $date === $today ? self::UNDECIDED : self::BLANK;
        }

        return [
            'id'      => (int) $employee->id,
            'name'    => $employee->name,
            'active'  => $employee->deleted_at === null && (int) $employee->status === Status::ACTIVE,
            'cells'   => $cells,
            'details' => $details,
            'totals'  => $totals,
        ];
    }

    /**
     * Active employees with a PIN, plus anyone with a record in the month -
     * all limited to the branch asked for, or to the account's own branches.
     */
    private function employees(string $month, string $from, string $to, ?int $outletId, BranchAccess $access): \Illuminate\Database\Eloquent\Collection
    {
        $branchIds = $outletId ? [$outletId] : $access->ids();

        $withPin = AttendancePin::query()
            ->where('user_id', '!=', AttendancePinService::ADMIN_ROW)
            ->select('user_id');

        $withRecord = Attendance::query()
            ->whereBetween('date', [$from, $to])
            ->select('user_id');

        return User::withTrashed()
            ->employees()
            ->worksAt($branchIds)
            ->where(function ($users) use ($withPin, $withRecord) {
                $users
                    ->where(fn($tracked) => $tracked->whereNull('deleted_at')
                        ->where('status', Status::ACTIVE)
                        ->whereIn('id', $withPin))
                    ->orWhereIn('id', $withRecord);
            })
            ->orderBy('name')
            ->get(['id', 'name', 'status', 'deleted_at']);
    }
}
