<?php

namespace App\Services\Attendance;

use App\Models\AttendanceLock;
use App\Models\AttendancePin;
use App\Support\AttendanceClock;
use App\Support\AttendanceException;
use App\Support\AttendanceRules;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Every attendance PIN: the employees' own and the admin PIN that opens the
 * admin area.
 *
 * One rule for both, with the owner's two settings behind it (`max_tries`,
 * `lock_minutes`). An employee PIN is locked per employee, wherever it is
 * tried; the admin PIN is locked per signed-in account, so a cashier guessing
 * on the till cannot lock the owner's own login out.
 *
 * Attendance tries are counted in `attendance_locks` and never touch
 * `cash_pin_failures`, so guessing here cannot lock the cash page or the stock
 * switch, and their limits do not count attendance tries.
 *
 * A wrong try is saved in its own committed transaction *before* the request
 * is refused: unlike the older services here, this code never calls a bare
 * DB::rollBack(), which would throw away the caller's work as well as its own.
 */
class AttendancePinService
{
    public const DEFAULT_ADMIN_PIN = '51920';

    /** The admin PIN lives in attendance_pins under a user id no user has. */
    public const ADMIN_ROW = 0;

    public const SCOPE_EMPLOYEE = 'employee';
    public const SCOPE_ADMIN    = 'admin';

    public const MIN_DIGITS = 4;
    public const MAX_DIGITS = 8;

    /** How one try ended (see attempt()). */
    private const RIGHT        = 'right';
    private const WRONG        = 'wrong';
    private const NOW_LOCKED   = 'now_locked';
    private const STILL_LOCKED = 'still_locked';

    public function __construct(private readonly AttendanceEventLog $events)
    {
    }

    /** A PIN as the employee typed it: "0420" stays "0420", 420 becomes "420". */
    public static function normalize(mixed $pin): ?string
    {
        if (is_string($pin)) {
            return $pin;
        }

        return is_int($pin) ? (string) $pin : null;
    }

    public static function validFormat(?string $pin): bool
    {
        return $pin !== null && preg_match('/^\d{' . self::MIN_DIGITS . ',' . self::MAX_DIGITS . '}$/', $pin) === 1;
    }

    /**
     * The starting PIN is "no row at all" (changeAdminPin() keeps it that
     * way), so the page can be told without hashing anything on every answer.
     */
    public function usingDefaultAdminPin(): bool
    {
        return $this->adminHash() === null;
    }

    public function matchesAdmin(string $pin): bool
    {
        $hash = $this->adminHash();

        return $hash === null ? hash_equals(self::DEFAULT_ADMIN_PIN, $pin) : Hash::check($pin, $hash);
    }

    /** {locked, minutes_left} for one PIN; a lock that has run out is not one. */
    public function lockState(string $scope, int $subjectId, Carbon $now): array
    {
        $until = AttendanceLock::where('scope', $scope)->where('subject_id', $subjectId)->value('locked_until');

        $minutes = blank($until) ? 0 : $this->minutesLeft((string) $until, $now);

        return ['locked' => $minutes > 0, 'minutes_left' => $minutes];
    }

    /**
     * The admin PIN, as typed on one signed-in account.
     *
     * @throws AttendanceException admin_pin_required (422, not counted),
     *                             admin_locked (429), admin_wrong_pin (422)
     */
    public function checkAdmin(mixed $pin, int $accountId, AttendanceRules $rules, Carbon $now): void
    {
        $typed = self::normalize($pin);

        // No PIN at all is a page that has not asked for one yet, not a guess:
        // it is refused before anything else and is never counted.
        if ($typed === null || $typed === '') {
            throw new AttendanceException('admin_pin_required', 'The attendance admin PIN is required.', 422);
        }

        $this->guard(self::SCOPE_ADMIN, $accountId, $typed, $accountId, null, $rules, $now, fn(string $pin) => $this->matchesAdmin($pin));
    }

    /**
     * One employee's PIN.
     *
     * @throws AttendanceException locked (429), wrong_pin (422)
     */
    public function checkEmployee(int $employeeId, mixed $pin, int $actorId, AttendanceRules $rules, Carbon $now): void
    {
        $typed = self::normalize($pin) ?? '';

        $this->guard(self::SCOPE_EMPLOYEE, $employeeId, $typed, $actorId, $employeeId, $rules, $now, function (string $pin) use ($employeeId) {
            $hash = AttendancePin::where('user_id', $employeeId)->value('pin_hash');

            return $hash !== null && Hash::check($pin, $hash);
        });
    }

    /**
     * Sets or replaces one employee's PIN. True when a PIN was replaced.
     *
     * Tracking starts today, or tomorrow when the last time has already
     * passed, and only on the first set - a changed PIN never moves the day
     * the employee started being counted.
     *
     * @throws AttendanceException pin_format, pin_matches_admin
     */
    public function setEmployeePin(int $employeeId, mixed $newPin, int $actorId, AttendanceRules $rules, Carbon $now, ?string $lastTime = null): bool
    {
        $pin = $this->requireFormat($newPin);

        if ($this->matchesAdmin($pin)) {
            throw new AttendanceException('pin_matches_admin', 'That PIN is the admin PIN.', 422);
        }

        $existing = AttendancePin::where('user_id', $employeeId)->first();
        $changed  = $existing !== null;

        $trackedFrom = $existing?->tracked_from;
        if (blank($trackedFrom)) {
            // "Already passed" is judged by the last time that will apply to
            // this employee: their own, when one is given together with the PIN.
            $trackedFrom = $rules->windowState($now, $rules->lastTimeFor($lastTime ?? $existing?->last_time)) === AttendanceRules::AFTER
                ? $now->copy()->addDay()->format('Y-m-d')
                : $now->format('Y-m-d');
        }

        AttendancePin::updateOrCreate(
            ['user_id' => $employeeId],
            ['pin_hash' => Hash::make($pin), 'tracked_from' => $trackedFrom, 'set_by' => $actorId]
        );

        // A lock guards the PIN that was being guessed. The admin has just
        // given a new one, and it has to work the moment it is handed over.
        $this->unlock(self::SCOPE_EMPLOYEE, $employeeId);

        $this->events->record('pin_set', $actorId, $employeeId, ['changed' => $changed]);

        return $changed;
    }

    /**
     * True when a PIN was there to remove. The records already made stay; a
     * lock on the removed PIN goes with it, or the next PIN given to this
     * employee would be refused until the old lock ran out.
     */
    public function removeEmployeePin(int $employeeId): bool
    {
        $this->unlock(self::SCOPE_EMPLOYEE, $employeeId);

        return AttendancePin::where('user_id', $employeeId)->delete() > 0;
    }

    /**
     * @throws AttendanceException pin_format, pin_matches_employee
     */
    public function changeAdminPin(mixed $newPin): void
    {
        $pin = $this->requireFormat($newPin);

        foreach (AttendancePin::where('user_id', '!=', self::ADMIN_ROW)->pluck('pin_hash') as $hash) {
            if (Hash::check($pin, $hash)) {
                throw new AttendanceException('pin_matches_employee', 'That PIN belongs to an employee.', 422);
            }
        }

        // Typing the starting PIN in again is going back to it: no row, so
        // the page keeps warning that it has not been changed.
        if (hash_equals(self::DEFAULT_ADMIN_PIN, $pin)) {
            AttendancePin::where('user_id', self::ADMIN_ROW)->delete();

            return;
        }

        AttendancePin::updateOrCreate(
            ['user_id' => self::ADMIN_ROW],
            ['pin_hash' => Hash::make($pin), 'tracked_from' => null, 'set_by' => auth()->id()]
        );
    }

    /** Back to 51920, and every admin lock lifted. Run from the server only. */
    public function resetAdminPin(): void
    {
        AttendancePin::where('user_id', self::ADMIN_ROW)->delete();
        AttendanceLock::where('scope', self::SCOPE_ADMIN)->delete();
    }

    public function unlock(string $scope, int $subjectId): void
    {
        AttendanceLock::where('scope', $scope)->where('subject_id', $subjectId)->delete();
    }

    // ------------------------------------------------------------ internals

    /**
     * One try at one PIN, then the refusal that goes with how it ended.
     *
     * The check order the spec fixes: locked first (so even the right PIN is
     * refused while a lock runs, or the lock would still let guesses through
     * one by one), then the comparison, then the counted refusal. The work is
     * done by attempt(), which has saved the try before anything is thrown.
     *
     * @throws AttendanceException
     */
    private function guard(
        string $scope,
        int $subjectId,
        string $typed,
        int $actorId,
        ?int $employeeId,
        AttendanceRules $rules,
        Carbon $now,
        \Closure $matches
    ): void {
        $admin   = $scope === self::SCOPE_ADMIN;
        $outcome = $this->attempt($scope, $subjectId, $typed, $rules, $now, $matches);

        if ($outcome['result'] === self::RIGHT) {
            return;
        }

        if ($outcome['result'] === self::STILL_LOCKED) {
            throw new AttendanceException(
                $admin ? 'admin_locked' : 'locked',
                'That PIN is locked for ' . $outcome['minutes_left'] . ' more minute(s).',
                429,
                ['minutes_left' => $outcome['minutes_left']]
            );
        }

        // The try that trips the lock is still a wrong try: the history shows
        // both, so "wrong PINs since the admin area was last opened" counts
        // the last one too.
        $this->events->record($admin ? 'admin_wrong_pin' : 'wrong_pin', $actorId, $employeeId, ['tries_left' => $outcome['tries_left']]);

        if ($outcome['result'] === self::NOW_LOCKED) {
            $this->events->record($admin ? 'admin_locked' : 'locked', $actorId, $employeeId, ['minutes' => $rules->lockMinutes]);

            throw new AttendanceException(
                $admin ? 'admin_locked' : 'locked',
                'That PIN is locked for ' . $outcome['minutes_left'] . ' more minute(s).',
                429,
                ['minutes_left' => $outcome['minutes_left']]
            );
        }

        throw new AttendanceException(
            $admin ? 'admin_wrong_pin' : 'wrong_pin',
            'Wrong PIN. ' . $outcome['tries_left'] . ' try(s) left.',
            422,
            ['tries_left' => $outcome['tries_left']]
        );
    }

    /**
     * Looks at the lock, compares the PIN and saves a wrong try - all while
     * holding this PIN's row in `attendance_locks`.
     *
     * Holding the row is what makes "2 tries" mean two. Checked, compared and
     * counted as three separate steps, a burst of guesses sent in the same
     * instant would each read "not locked yet" and each be compared before
     * the first of them was counted. Here every try on one PIN waits for the
     * one before it, so the third guess always finds the lock, however fast
     * it was sent. Other employees' PINs are other rows and never wait.
     *
     * The transaction commits before guard() throws, so the count survives
     * the refused request.
     *
     * @return array{result: string, tries_left?: int, minutes_left?: int}
     */
    private function attempt(
        string $scope,
        int $subjectId,
        string $typed,
        AttendanceRules $rules,
        Carbon $now,
        \Closure $matches
    ): array {
        $key   = ['scope' => $scope, 'subject_id' => $subjectId];
        $today = $now->format('Y-m-d');
        $stamp = $now->format('Y-m-d H:i:s');

        // The row to queue behind has to exist before anyone can wait on it.
        // Made in a statement of its own, outside the transaction, so two
        // first tries arriving together both find it there.
        if (!AttendanceLock::where($key)->exists()) {
            AttendanceLock::insertOrIgnore($this->freshLock($key));
        }

        return DB::transaction(function () use ($key, $typed, $rules, $now, $today, $stamp, $matches) {
            $row = $this->heldRow($key);

            if (filled($row->locked_until) && (string) $row->locked_until > $stamp) {
                return [
                    'result'       => self::STILL_LOCKED,
                    'minutes_left' => $this->minutesLeft((string) $row->locked_until, $now),
                ];
            }

            // A PIN that cannot be one is wrong without ever being hashed, so
            // a 200-character body never reaches bcrypt.
            if (self::validFormat($typed) && $matches($typed)) {
                // A correct PIN leaves nothing behind: the count starts again.
                $row->delete();

                return ['result' => self::RIGHT];
            }

            // The count also starts again on a new Dhaka day and once a lock
            // has run out (a lock still on the row here is one that has).
            $carried = (string) $row->failed_on === $today && blank($row->locked_until)
                ? (int) $row->failed_tries
                : 0;

            $tries  = $carried + 1;
            $locked = $tries >= $rules->maxTries;

            $row->update([
                'failed_tries' => $tries,
                'failed_on'    => $today,
                'locked_until' => $locked ? $now->copy()->addMinutes($rules->lockMinutes)->format('Y-m-d H:i:s') : null,
            ]);

            return [
                'result'       => $locked ? self::NOW_LOCKED : self::WRONG,
                'tries_left'   => max(0, $rules->maxTries - $tries),
                'minutes_left' => $locked ? $rules->lockMinutes : 0,
            ];
        }, 3);
    }

    /**
     * This PIN's row, locked for the rest of the transaction.
     *
     * A correct PIN typed on another device, or an admin unlock, can take the
     * row away between attempt()'s two statements. It is put back with
     * insertOrIgnore and taken again: a plain create() here would meet a
     * second request doing the same and fail on the unique key, which MySQL
     * reports as a database error rather than as a wrong PIN. Nothing is
     * compared unless the row is held.
     */
    private function heldRow(array $key): AttendanceLock
    {
        $row = AttendanceLock::where($key)->lockForUpdate()->first();

        if (!$row) {
            AttendanceLock::insertOrIgnore($this->freshLock($key));
            $row = AttendanceLock::where($key)->lockForUpdate()->first();
        }

        if (!$row) {
            throw new \RuntimeException('The attendance lock row could not be held.');
        }

        return $row;
    }

    /** A lock row with no tries on it yet. */
    private function freshLock(array $key): array
    {
        return $key + [
            'failed_tries' => 0,
            'failed_on'    => null,
            'locked_until' => null,
            'created_at'   => now(),
            'updated_at'   => now(),
        ];
    }

    /** Whole minutes until a `Y-m-d H:i:s` Dhaka stamp, rounded up; 0 once it has passed. */
    private function minutesLeft(string $until, Carbon $now): int
    {
        $seconds = (int) $now->diffInSeconds(
            Carbon::createFromFormat('Y-m-d H:i:s', $until, AttendanceClock::ZONE),
            false
        );

        return $seconds <= 0 ? 0 : (int) ceil($seconds / 60);
    }

    /**
     * @throws AttendanceException pin_format
     */
    private function requireFormat(mixed $pin): string
    {
        $typed = self::normalize($pin);

        if (!self::validFormat($typed)) {
            throw new AttendanceException(
                'pin_format',
                'A PIN is ' . self::MIN_DIGITS . ' to ' . self::MAX_DIGITS . ' digits.',
                422,
                ['min' => self::MIN_DIGITS, 'max' => self::MAX_DIGITS]
            );
        }

        return (string) $typed;
    }

    private function adminHash(): ?string
    {
        return AttendancePin::where('user_id', self::ADMIN_ROW)->value('pin_hash');
    }
}
