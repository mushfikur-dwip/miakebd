<?php

namespace App\Http\Controllers\Admin;

use App\Exports\AttendanceMonthExport;
use App\Services\Attendance\AttendanceAdminService;
use App\Services\Attendance\AttendanceDayService;
use App\Services\Attendance\AttendanceEventLog;
use App\Services\Attendance\AttendancePinService;
use App\Services\Attendance\AttendanceService;
use App\Services\Attendance\AttendanceSheetService;
use App\Support\AttendanceClock;
use App\Support\AttendanceException;
use App\Support\AttendanceRules;
use App\Support\BranchAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Attendance page: the board staff shift in on (a tap, no PIN) and the
 * admin area behind the attendance admin PIN.
 *
 * One permission, `attendance`, opens the screen, so the till computer signed
 * in as a cashier can show it without that cashier gaining the Employees page.
 * Everything else is the PIN: every `admin/*` request carries it in the body
 * and it is checked first, before any validation and before any day is closed.
 *
 * Refusals answer {status: false, reason, message, data} with their own status;
 * the page words each reason in English and Bengali, because admin routes set
 * no locale.
 */
class AttendanceController extends AdminController implements HasMiddleware
{
    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly AttendanceAdminService $adminService,
        private readonly AttendanceDayService $days,
        private readonly AttendancePinService $pins,
        private readonly AttendanceSheetService $sheets,
        private readonly AttendanceEventLog $log
    ) {
        parent::__construct();
    }

    public static function middleware(): array
    {
        return [new Middleware('permission:attendance')];
    }

    // ------------------------------------------------------- the shop floor

    public function board(Request $request)
    {
        return $this->answer(fn() => $this->attendance->board(
            $request,
            $request->user(),
            AttendanceRules::load(),
            AttendanceClock::now()
        ));
    }

    public function signIn(Request $request)
    {
        return $this->answer(function () use ($request) {
            // No PIN since 2026-12-03: the owner chose a plain tap on the
            // employee's row ("Shift in").
            $request->validate([
                'employee_id' => ['required', 'integer'],
            ]);

            $result = $this->attendance->signIn(
                $request,
                $request->user(),
                (int) $request->input('employee_id'),
                AttendanceRules::load(),
                AttendanceClock::now()
            );

            return $this->withCookie(['already' => $result['already'], 'employee' => $result['employee']], $result['cookie']);
        });
    }

    // -------------------------------------------------------- the admin area

    /** The PIN gate. Also reports wrong tries since the last opening. */
    public function open(Request $request)
    {
        return $this->admin($request, function () use ($request) {
            // Read before the opening is logged, or it would always say zero.
            $tries = $this->log->wrongAdminTries();
            $this->log->record('admin_opened', (int) $request->user()->id);

            return $this->state($request) + ['wrong_tries' => $tries];
        });
    }

    public function month(Request $request)
    {
        return $this->admin($request, function (AttendanceRules $rules, $now) use ($request) {
            $this->validateMonth($request);

            return $this->sheet((string) $request->input('month'), $request, $rules, $now);
        });
    }

    /** Present / Absent / Leave / Clear for one employee and one date. */
    public function mark(Request $request)
    {
        return $this->admin($request, function (AttendanceRules $rules, $now) use ($request) {
            $request->validate([
                'employee_id' => ['required', 'integer'],
                'date'        => ['required', 'date_format:Y-m-d'],
                'status'      => ['required', 'in:present,absent,leave,clear'],
                'note'        => ['nullable', 'string', 'max:255'],
                'outlet_id'   => ['nullable', 'integer'],
            ]);

            $date = (string) $request->input('date');

            $this->adminService->mark(
                $request->user(),
                (int) $request->input('employee_id'),
                $date,
                (string) $request->input('status'),
                $request->input('note') === null ? null : (string) $request->input('note'),
                $now
            );

            return ['month' => $this->sheet(substr($date, 0, 7), $request, $rules, $now)];
        });
    }

    public function export(Request $request)
    {
        return $this->admin($request, function (AttendanceRules $rules, $now) use ($request) {
            $this->validateMonth($request);
            $month = (string) $request->input('month');

            return Excel::download(
                new AttendanceMonthExport($this->sheet($month, $request, $rules, $now)),
                'Attendance-' . $month . '.xlsx'
            );
        });
    }

    public function unlock(Request $request)
    {
        return $this->admin($request, function () use ($request) {
            $request->validate(['employee_id' => ['required', 'integer']]);

            $this->adminService->unlock($request->user(), (int) $request->input('employee_id'));

            return $this->state($request);
        });
    }

    public function employeePin(Request $request)
    {
        return $this->admin($request, function (AttendanceRules $rules, $now) use ($request) {
            $request->validate([
                'employee_id' => ['required', 'integer'],
                'action'      => ['required', 'in:add,remove,time'],
                // The employee's own last time to shift in; null = the shop's.
                // With `add` it is optional: left out, the time is not touched.
                'last_time'   => ['present_if:action,time', 'nullable', 'date_format:H:i'],
            ]);

            $employeeId = (int) $request->input('employee_id');
            $lastTime   = $request->input('last_time') === null ? null : (string) $request->input('last_time');

            match ($request->input('action')) {
                'add'   => $this->adminService->addEmployee($request->user(), $employeeId, $now, $request->has('last_time'), $lastTime),
                'time'  => $this->adminService->setTime($request->user(), $employeeId, $lastTime, $now),
                default => $this->adminService->removeEmployee($request->user(), $employeeId),
            };

            return $this->state($request);
        });
    }

    public function settings(Request $request)
    {
        return $this->admin($request, function (AttendanceRules $rules, $now) use ($request) {
            $request->validate([
                'off_days'     => ['present', 'array'],
                'off_days.*'   => ['integer', 'min:1', 'max:7', 'distinct'],
                'opens_at'     => ['required', 'date_format:H:i'],
                'last_time'    => ['required', 'date_format:H:i'],
                'max_tries'    => ['required', 'integer', 'min:1', 'max:10'],
                'lock_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
                'devices_only' => ['required', 'boolean'],
                // Left out (a page from before 2026-11-13) keeps what is saved.
                'telegram_sign_in' => ['sometimes', 'boolean'],
                // Left out (a page from before 2026-12-03) keeps what is saved.
                'fine_per_minute'  => ['sometimes', 'integer', 'min:0', 'max:1000'],
                'closes_at'        => ['sometimes', 'date_format:H:i'],
            ]);

            $this->adminService->saveSettings($request->user(), [
                'off_days'     => (array) $request->input('off_days', []),
                'opens_at'     => (string) $request->input('opens_at'),
                'last_time'    => (string) $request->input('last_time'),
                'max_tries'    => (int) $request->input('max_tries'),
                'lock_minutes' => (int) $request->input('lock_minutes'),
                'devices_only' => $request->boolean('devices_only'),
                'telegram_sign_in' => $request->has('telegram_sign_in') ? $request->boolean('telegram_sign_in') : $rules->telegramSignIn,
                'fine_per_minute'  => $request->has('fine_per_minute') ? (int) $request->input('fine_per_minute') : $rules->finePerMinute,
                'closes_at'        => $request->filled('closes_at') ? (string) $request->input('closes_at') : $rules->closesAt,
            ], $now);

            return $this->state($request);
        });
    }

    /** A date the shop is Closed, or Working on an off day; null clears it. */
    public function day(Request $request)
    {
        return $this->admin($request, function (AttendanceRules $rules, $now) use ($request) {
            $request->validate([
                'date' => ['required', 'date_format:Y-m-d'],
                'kind' => ['nullable', 'in:closed,working'],
                'note' => ['nullable', 'string', 'max:255'],
            ]);

            $this->adminService->saveDay(
                $request->user(),
                (string) $request->input('date'),
                $request->input('kind') === null ? null : (string) $request->input('kind'),
                $request->input('note') === null ? null : (string) $request->input('note'),
                $now
            );

            return $this->state($request);
        });
    }

    public function pin(Request $request)
    {
        return $this->admin($request, function () use ($request) {
            $request->validate(['new_pin' => ['required']]);

            $this->adminService->changeAdminPin($request->user(), $request->input('new_pin'));

            return ['changed' => true];
        });
    }

    public function history(Request $request)
    {
        return $this->admin($request, function () use ($request) {
            $request->validate([
                'page'        => ['nullable', 'integer', 'min:1'],
                'employee_id' => ['nullable', 'integer'],
                'wrong_only'  => ['nullable', 'boolean'],
            ]);

            return $this->log->page(
                $this->access(),
                (int) $request->input('page', 1),
                $request->filled('employee_id') ? (int) $request->input('employee_id') : null,
                $request->boolean('wrong_only')
            );
        });
    }

    public function device(Request $request)
    {
        return $this->admin($request, function (AttendanceRules $rules, $now) use ($request) {
            $request->validate(['name' => ['required', 'string', 'min:1', 'max:80']]);

            [, $cookie] = $this->adminService->approveDevice($request, $request->user(), (string) $request->input('name'), $now);

            return $this->withCookie($this->state($request), $cookie);
        });
    }

    public function deviceRemove(Request $request)
    {
        return $this->admin($request, function (AttendanceRules $rules, $now) use ($request) {
            $request->validate(['device_id' => ['required', 'integer']]);

            $this->adminService->removeDevice($request->user(), (int) $request->input('device_id'), $now);

            return $this->state($request);
        });
    }

    // ------------------------------------------------------------ internals

    /**
     * Checks the admin PIN, closes the days that are due and only then runs
     * the work. A refused PIN counts the try, logs it and does nothing else -
     * no closing, and no validation of the rest of the body.
     */
    private function admin(Request $request, Closure $work)
    {
        return $this->answer(function () use ($request, $work) {
            $rules = AttendanceRules::load();
            $now   = AttendanceClock::now();

            $this->pins->checkAdmin($request->input('pin'), (int) $request->user()->id, $rules, $now);
            $this->days->closeDue($rules, $now);

            return $work($rules, $now);
        });
    }

    /**
     * Only a refusal by the attendance rules is answered here. A validation
     * error goes out as Laravel's own 422 {message, errors} with no reason
     * code, and anything unexpected is left to the application's handler,
     * which logs it and answers without the details: a database error's own
     * message spells out the statement and its values, and on this page those
     * values can be a PIN's hash.
     *
     * @return mixed an array to wrap in {status, data}, or a ready response
     */
    private function answer(Closure $work)
    {
        try {
            $result = $work();

            return $result instanceof Response ? $result : response(['status' => true, 'data' => $result]);
        } catch (AttendanceException $exception) {
            return $this->refuse($exception);
        }
    }

    private function refuse(AttendanceException $exception): Response
    {
        return response([
            'status'  => false,
            'reason'  => $exception->reason(),
            'message' => $exception->getMessage(),
            'data'    => $exception->data(),
        ], $exception->status());
    }

    private function withCookie(array $data, $cookie): Response
    {
        $response = response(['status' => true, 'data' => $data]);

        if ($cookie) {
            $response->headers->setCookie($cookie);
        }

        return $response;
    }

    private function validateMonth(Request $request): void
    {
        $request->validate([
            'month'     => ['required', 'date_format:Y-m'],
            'outlet_id' => ['nullable', 'integer'],
        ]);
    }

    /**
     * The month grid. EnsureBranchAccess has already refused an `outlet_id`
     * outside the assignment, so the filter here is only which branch to show.
     */
    private function sheet(string $month, Request $request, AttendanceRules $rules, $now): array
    {
        return $this->sheets->month(
            $month,
            $request->filled('outlet_id') ? (int) $request->input('outlet_id') : null,
            $this->access(),
            $rules,
            $now
        );
    }

    /** The whole admin state, read after the work so the tabs never lag. */
    private function state(Request $request): array
    {
        return $this->adminService->state($request, $request->user(), AttendanceClock::now());
    }

    private function access(): BranchAccess
    {
        return BranchAccess::current();
    }
}
