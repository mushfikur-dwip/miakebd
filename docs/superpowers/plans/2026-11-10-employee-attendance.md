# Employee Attendance Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Staff tap "Sign in" on an admin-only Attendance page and type their own PIN; the shop keeps a daily Present / Absent / Leave record on Bangladesh time, and an admin with the attendance PIN can correct any day and edit every rule.

**Architecture:** One controller under `api/admin/attendance/` (permission `attendance`) in front of five small services in `app/Services/Attendance/`. Days are closed lazily: the board, a sign-in and every accepted admin request first write the absences that are due, so nothing is scheduled and no customer request runs any of it. The Vue page lives in `resources/js/components/admin/attendance/`, loads only inside the admin chunk and keeps the admin PIN in page memory.

**Tech Stack:** Laravel 12 / PHP 8.3, Sanctum, Spatie permissions, `Dipokhalder\Settings`, Maatwebsite Excel, Vue 3 + vue-i18n + Tailwind, PHPUnit (in-memory sqlite), `node --test`.

**Spec:** `docs/superpowers/specs/2026-11-10-employee-attendance-design.md` (approved 2026-11-10 with "any device": `devices_only` starts `"0"`, the approved-devices feature is still built).

## Global Constraints

- Time is `Asia/Dhaka`, fixed in `App\Support\AttendanceClock::ZONE`. Dates are stored as `Y-m-d`, sign-in times as `H:i:s`, stamps as `Y-m-d H:i:s` wall-clock strings; no model casts them and nothing reads the app timezone.
- Defaults (settings group `attendance`, kept in code until saved): `off_days` `"1"` (ISO weekday, Monday = 1), `opens_at` `"06:00"`, `last_time` `"10:15"`, `max_tries` `"2"`, `lock_minutes` `"15"`, `devices_only` `"0"`.
- The window is `opens_at` through `last_time` inclusive of the whole last minute: 10:15:59 is accepted, 10:16:00 refused.
- PINs are 4-8 digits, compared as strings, stored with bcrypt. The admin PIN is `51920` until changed (no row = default). No PIN or hash ever reaches a response, an event, a log line, a URL or browser storage.
- Every `admin/*` request carries `pin`; it is checked first. A refused PIN counts the try, logs it, and does nothing else (no closing, no validation of the rest).
- Every list goes through `BranchAccess::current()` and `User::worksAt()`; a request naming an `employee_id` outside the account's branches answers 404 `employee_not_found`. The admin PIN does not widen this.
- Nothing reaches customers: no storefront route, component, store module or request; no key in `resources/js/languages/*.json`; `FlushPublicResponses` skips `api/admin/attendance/*`; no scheduled command.
- Every routed controller method is covered by `permission:attendance`; every numbered throttle names its bucket; the routes stay inside the admin group so they keep `staff`, `branch` and `flush.public`.
- Admin screens: no native date/time inputs, no `d-block`, no Iconly glyph that renders blank (locks, plus/minus/close use Font Awesome).
- Local `.env` points at the production database: never run `artisan migrate` or any DB-writing command locally. PHPUnit runs only while `bootstrap/cache/config.php` is absent. Never run `npm run build` while PHPUnit runs.
- No `git commit` steps: the owner commits the tree. Scratch files go in `%TEMP%`.
- Another session's manual-online-orders work is uncommitted in the same checkout (`routes/api.php`, `resources/js/languages/*.json`, `lang/*/all.php`, online-order files). Read `routes/api.php` right before editing it, make one small insertion, and touch none of the other files.

## Review Focus

Inputs the spec implies but its test list does not name; each is pinned by a test in the task shown.

1. A PIN with a leading zero (`0420`), or one sent as a JSON number: it must work exactly as typed, and the number `420` must not match `0420` (Task 2).
2. A junk PIN (letters, empty, 200 characters, an array): a wrong try or `admin_pin_required`, never a 500 and never hashed past 8 characters (Task 2).
3. Nobody opens the page for weeks: one request catches every missed day up, oldest first, capped at 366 days (Task 3).
4. An employee is deactivated, deleted or loses the PIN mid-month: earlier marks stay on the month sheet, no new absences are written, sign-in answers 404 (Task 6).
5. A month value that is not a real month (`2026-13`, `abc`) or has no records: 422 from validation or an empty sheet with the right number of day columns, never a 500 (Task 6).

## File Map

| File | Responsibility |
|---|---|
| `database/migrations/2026_11_10_000002_create_attendance_tables.php` | six tables, no foreign keys |
| `database/migrations/2026_11_10_000003_add_attendance_permission_and_menu.php` | permission `attendance`, role grants, menu row |
| `app/Models/{AttendancePin,AttendanceLock,Attendance,AttendanceDay,AttendanceDevice,AttendanceEvent}.php` | plain models, hashes hidden |
| `app/Support/AttendanceClock.php` | `now()` in Dhaka |
| `app/Support/AttendanceRules.php` | settings with defaults, weekly rule, window state |
| `app/Support/AttendanceException.php` | reason code + status + data |
| `app/Services/Attendance/AttendanceEventLog.php` | history rows |
| `app/Services/Attendance/AttendancePinService.php` | PIN checks, tries, locks, PIN changes |
| `app/Services/Attendance/AttendanceDayService.php` | day kinds, closing, reopening, special days |
| `app/Services/Attendance/AttendanceDeviceService.php` | approved-device cookie |
| `app/Services/Attendance/AttendanceService.php` | board, sign-in |
| `app/Services/Attendance/AttendanceAdminService.php` | admin state, marks, PINs, settings, devices |
| `app/Services/Attendance/AttendanceSheetService.php` | month grid |
| `app/Http/Exports/AttendanceMonthExport.php` | month grid as xlsx |
| `app/Http/Controllers/Admin/AttendanceController.php` | the 14 endpoints |
| `app/Console/Commands/AttendanceResetAdminPin.php` | `attendance:reset-admin-pin` |
| `app/Http/Middleware/FlushPublicResponses.php` | skip attendance writes |
| `routes/api.php`, `database/seeders/{PermissionTableSeeder,RolePermissionTableSeeder,MenuTableSeeder}.php` | wiring |
| `resources/js/components/admin/attendance/*` | the page (Task 8) |
| `resources/js/router/modules/attendanceRoutes.js`, `resources/js/router/index.js` | route |
| `tests/Feature/AttendanceTestCase.php` + `Attendance{SignIn,Admin,Access}Test.php`, `tests/js/attendance.test.js` | tests |
| `app/Http/Exports/CustomerFollowUpExport.php`, `tests/Feature/CustomerFollowUpExportFormulaTest.php` | rider (Task 9) |

## API Contract

All paths are under `/api/admin/attendance/`. Success: `{status: true, data: …}`. A refusal by the attendance rules: `{status: false, reason, message, data}` with the status below. Laravel validation answers 422 `{message, errors}` with no `reason`; a throttle answers 429 with no `reason`. The page words every reason itself (en + bn); `message` is an English fallback.

| reason | status | data |
|---|---|---|
| `wrong_pin` | 422 | `tries_left` |
| `locked` | 429 | `minutes_left` |
| `not_open_yet` | 409 | `opens_at` |
| `closed_for_today` | 409 | `last_time` |
| `off_day` | 409 | `weekday` (1-7) |
| `closed_day` | 409 | `note` |
| `marked_by_admin` | 409 | `state` (`absent`/`leave`) |
| `device_not_approved` | 403 | |
| `employee_not_found` | 404 | |
| `device_not_found` | 404 | |
| `admin_pin_required` | 422 | (not counted) |
| `admin_wrong_pin` | 422 | `tries_left` |
| `admin_locked` | 429 | `minutes_left` |
| `pin_format` | 422 | `min` 4, `max` 8 |
| `pin_matches_admin` | 422 | |
| `pin_matches_employee` | 422 | |
| `future_mark` | 422 | |
| `invalid_window` | 422 | |

The page treats any reason starting `admin_` as a PIN error and locks the admin area.

**`GET board`** →
```
{ now: "Y-m-d H:i:s", date: "Y-m-d", weekday: 1-7,
  day: { kind: "working"|"off"|"closed", note },
  window: { opens_at: "06:00", last_time: "10:15", state: "before"|"open"|"after" },
  max_tries, device: { required, approved, name },
  employees: [ { id, name, state: "present"|"absent"|"leave"|"waiting", time: "H:i:s"|null,
                 by_admin, locked, minutes_left } ] }
```
`employees` = active employees with a PIN that the account may see, by name.

**`POST sign-in`** `{employee_id, pin}` → `{already, employee: <board row>}`.

Every admin request body also carries `pin`. **State** is:
```
{ today, now, default_pin, settings: { off_days: [1], opens_at, last_time, max_tries, lock_minutes, devices_only },
  employees: [ { id, name, has_pin, tracked_from, locked, minutes_left } ],   // every active visible employee
  devices: [ { id, name, approved_by, approved_at, last_used_at, current } ],
  special_days: [ { date, kind: "closed"|"working", note } ],                  // admin-set, from 31 days back
  outlets: [ { id, name } ] }
```

| endpoint | body (besides `pin`) | data |
|---|---|---|
| `POST admin/open` | | State + `wrong_tries: {count, last_at}` |
| `POST admin/month` | `month: "Y-m"`, `outlet_id?` | Sheet |
| `POST admin/mark` | `employee_id`, `date`, `status: present\|absent\|leave\|clear`, `note?`, `outlet_id?` | `{month: Sheet}` of the marked date |
| `POST admin/unlock` | `employee_id` | State |
| `POST admin/employee-pin` | `employee_id`, `action: set\|remove`, `new_pin` (for set) | State |
| `POST admin/settings` | `off_days[]`, `opens_at`, `last_time`, `max_tries`, `lock_minutes`, `devices_only` | State |
| `POST admin/day` | `date`, `kind: closed\|working\|null`, `note?` | State |
| `POST admin/device` | `name` | State (sets the cookie) |
| `POST admin/device/remove` | `device_id` | State |
| `POST admin/pin` | `new_pin` | `{changed: true}` |
| `POST admin/history` | `page?`, `employee_id?`, `wrong_only?` | `{events: [{id, at, action, actor, employee, device, details}], page, has_more}` |
| `POST admin/export` | `month`, `outlet_id?` | file `Attendance-<month>.xlsx` |

**Sheet:**
```
{ month: "Y-m", today, days: [ { date, day, weekday, kind, note } ],
  rows: [ { id, name, active, cells: ["P","-",…],            // one per day, same order as days
            details: { "<date>": { source: "pin"|"admin"|"auto", time, note, by, at } },
            totals: { present, absent, leave } } ] }
```
Cells: `P` present, `A` absent, `L` leave, `-` off day, `H` closed day, `.` today and not decided, `""` not tracked or still to come. An off or closed day shows its sign on every row that has no record.

Event `action` values: `sign_in`, `wrong_pin`, `locked`, `unlock`, `mark`, `clear`, `pin_set`, `pin_removed`, `settings_changed`, `special_day`, `device_approved`, `device_removed`, `admin_opened`, `admin_wrong_pin`, `admin_locked`, `admin_pin_changed`, `admin_pin_reset`. `details` examples: `mark` `{date, from, to, note}`; `clear` `{date, from}`; `pin_set` `{changed}`; `settings_changed` `{from, to}` (changed keys only); `wrong_pin`, `admin_wrong_pin` `{tries_left}`; `locked`, `admin_locked` `{minutes}`; device events `{name}`; `special_day` `{date, kind, note}`; `sign_in` `{time}`.

---

### Task 1: Tables, models, clock, rules, exception

**Files:**
- Create: `database/migrations/2026_11_10_000002_create_attendance_tables.php`, the six models, `app/Support/AttendanceClock.php`, `app/Support/AttendanceRules.php`, `app/Support/AttendanceException.php`
- Test: `tests/Feature/AttendanceTestCase.php` (abstract base), `tests/Feature/AttendanceSignInTest.php` (first tests)

**Interfaces:**
- Produces tables: `attendance_pins(id, user_id unique [0 = the changed admin PIN], pin_hash, tracked_from date null, set_by null, timestamps)`; `attendance_locks(id, scope string16, subject_id, failed_tries smallint default 0, failed_on date null, locked_until datetime null, timestamps, unique(scope, subject_id))`; `attendances(id, user_id, date, status tinyint, signed_in_time time null, source tinyint, device_id null, recorded_by null, recorded_at datetime, note string255 null, timestamps, unique(user_id, date), index(date))`; `attendance_days(id, date unique, kind tinyint, note null, by_admin bool default false, closed_at datetime null, set_by null, timestamps)`; `attendance_devices(id, name string80, token_hash string64 unique, created_by, cookie_issued_at datetime, last_used_at datetime null, revoked_at datetime null, timestamps)`; `attendance_events(id, happened_at datetime index, actor_id null, employee_id null index, action string40 index, details text null, device_id null, ip string45 null)`.
- Produces constants: `Attendance::PRESENT = 1, ABSENT = 2, LEAVE = 3, SOURCE_PIN = 1, SOURCE_ADMIN = 2, SOURCE_AUTO = 3`, `Attendance::STATES = [1 => 'present', 2 => 'absent', 3 => 'leave']`, `Attendance::SOURCES = [1 => 'pin', 2 => 'admin', 3 => 'auto']`; `AttendanceDay::WORKING = 1, OFF = 2, CLOSED = 3`, `AttendanceDay::KINDS = [1 => 'working', 2 => 'off', 3 => 'closed']`. `AttendanceEvent` has `$timestamps = false` and casts `details` to `array`. `AttendancePin::$hidden = ['pin_hash']`, `AttendanceDevice::$hidden = ['token_hash']`.
- Produces `AttendanceClock::ZONE = 'Asia/Dhaka'`, `AttendanceClock::now(): \Illuminate\Support\Carbon` (= `Carbon::now(self::ZONE)`, so `Carbon::setTestNow()` drives it).
- Produces `AttendanceRules` (readonly `array $offDays`, `string $opensAt`, `string $lastTime`, `int $maxTries`, `int $lockMinutes`, `bool $devicesOnly`): `AttendanceRules::load(): self` (one `Settings::group('attendance')->all()` merged over `DEFAULTS`), `AttendanceRules::save(array $values): void` (API shape in, strings stored), `toArray(): array` (API shape), `isOffDay(string $date): bool`, `windowState(Carbon $now): string` (`before|open|after`, comparing `H:i`).
- Produces `new AttendanceException(string $reason, string $message, int $status = 422, array $data = [])` with `reason()`, `status()`, `data()`.
- Produces test helpers on `AttendanceTestCase`: `at(string $dhakaTime): void` (`Carbon::setTestNow(Carbon::parse($dhakaTime, 'Asia/Dhaka'))`), `outlet(string $name): Outlet`, `user(string $name, int $role, array $branches = [], bool $permitted = true): User`, `signIn(User $user): User`, `givePin(User $employee, string $pin, ?string $trackedFrom = null): void`, `adminPost(string $path, array $body = [], ?string $pin = '51920')`, `$this->owner` (Admin role), `$this->rima`, `$this->sumi` (role Stuff, PINs `4321` and `8765`, tracked from 2026-11-10). Roles are created in id order; `Carbon::setTestNow()` is cleared in `tearDown`.

- [ ] **Step 1: Write the failing tests** in `AttendanceSignInTest` (2026-11-10 is a Tuesday):

```php
public function test_the_rules_start_with_the_owners_defaults(): void
{
    $rules = AttendanceRules::load();
    $this->assertSame([1], $rules->offDays);
    $this->assertSame(['06:00', '10:15', 2, 15, false], [$rules->opensAt, $rules->lastTime, $rules->maxTries, $rules->lockMinutes, $rules->devicesOnly]);
    $this->assertTrue($rules->isOffDay('2026-11-09'));   // Monday
    $this->assertFalse($rules->isOffDay('2026-11-10'));
}

public function test_the_window_includes_the_whole_last_minute(): void
{
    $rules = AttendanceRules::load();
    $at = fn(string $time) => $rules->windowState(Carbon::parse("2026-11-10 {$time}", 'Asia/Dhaka'));
    $this->assertSame(['before', 'open', 'open', 'after'], [$at('05:59:59'), $at('06:00:00'), $at('10:15:59'), $at('10:16:00')]);
}

public function test_the_clock_is_dhaka_whatever_the_app_timezone(): void
{
    date_default_timezone_set('UTC');
    Carbon::setTestNow(Carbon::parse('2026-11-10 18:30:00', 'UTC'));
    $this->assertSame('2026-11-11 00:30:00', AttendanceClock::now()->format('Y-m-d H:i:s'));
}
```

- [ ] **Step 2: Run** `cmd //c "C:\Users\User\.config\herd\bin\php.bat vendor\bin\phpunit tests\Feature\AttendanceSignInTest.php"` — expected: errors, classes missing.
- [ ] **Step 3: Write** the migration, models, clock, rules, exception and the test base class to the interfaces above.
- [ ] **Step 4: Run** the same command — expected: 3 tests pass.

### Task 2: PINs, tries and locks

**Files:**
- Create: `app/Services/Attendance/AttendanceEventLog.php`, `app/Services/Attendance/AttendancePinService.php`
- Test: `tests/Feature/AttendanceSignInTest.php`

**Interfaces:**
- Consumes: Task 1 models, `AttendanceRules`, `AttendanceException`.
- Produces `AttendanceEventLog::record(string $action, ?int $actorId, ?int $employeeId = null, array $details = [], ?int $deviceId = null): void` (stamps Dhaka time and `request()->ip()`), `page(BranchAccess $access, int $page, ?int $employeeId, bool $wrongOnly): array` (30 a page, newest first, `{events, page, has_more}`; rows about an employee outside the account's branches are left out, rows about no employee always show), `wrongAdminTries(): array` (`{count, last_at}` of `admin_wrong_pin` since the last `admin_opened`).
- Produces `AttendancePinService`: `DEFAULT_ADMIN_PIN = '51920'`, `ADMIN_ROW = 0`, `SCOPE_EMPLOYEE = 'employee'`, `SCOPE_ADMIN = 'admin'`; `static normalize(mixed $pin): ?string` (string or int → string, anything else null); `static validFormat(?string $pin): bool` (`/^\d{4,8}$/`); `usingDefaultAdminPin(): bool`; `matchesAdmin(string $pin): bool`; `lockState(string $scope, int $subjectId, Carbon $now): array` (`{locked, minutes_left}`); `checkAdmin(mixed $pin, int $accountId, AttendanceRules $rules, Carbon $now): void`; `checkEmployee(int $employeeId, mixed $pin, int $actorId, AttendanceRules $rules, Carbon $now): void`; `setEmployeePin(int $employeeId, mixed $newPin, int $actorId, AttendanceRules $rules, Carbon $now): bool` (true when a PIN was replaced; `tracked_from` = today, or tomorrow when the window state is `after`, set only on first set); `removeEmployeePin(int $employeeId): bool`; `changeAdminPin(mixed $newPin): void`; `resetAdminPin(): void`; `unlock(string $scope, int $subjectId): void`.
- Check order in both `check*` methods: missing PIN (admin only → `admin_pin_required`, not counted) → locked (refused even with the right PIN) → compare (`hash_equals` for the default, `Hash::check` for a stored hash; a PIN that fails `validFormat` is wrong without hashing) → wrong: the try is saved in its own committed `DB::transaction` with `lockForUpdate()` **before** throwing, the event is logged, and when tries reach `max_tries` the lock starts (`locked_until` = now + `lock_minutes`) and the answer is the 429 → right: tries cleared.
- The count restarts on a correct PIN, when the lock has ended, on unlock, and on a new Dhaka date (`failed_on`).

- [ ] **Step 1: Write the failing tests** (service level, no HTTP):

```php
public function test_a_wrong_pin_says_how_many_tries_are_left_and_the_second_locks(): void
{
    $this->at('2026-11-10 09:00:00');
    $try = fn(string $pin) => $this->refusal(fn() => $this->pins()->checkEmployee($this->rima->id, $pin, $this->owner->id, AttendanceRules::load(), AttendanceClock::now()));
    $this->assertSame(['wrong_pin', 422, ['tries_left' => 1]], $try('0000'));
    $this->assertSame(['locked', 429, ['minutes_left' => 15]], $try('0000'));
    $this->assertSame(['locked', 429, ['minutes_left' => 15]], $try('4321'));     // right PIN, still locked
    $this->at('2026-11-10 09:15:00');
    $this->assertNull($try('4321'));                                               // lock over
    $this->assertSame(['wrong_pin', 422, ['tries_left' => 1]], $try('0000'));     // count restarted
}

public function test_tries_restart_on_a_new_day_and_one_lock_leaves_others_alone(): void   // rima wrong once on the 10th, wrong once on the 11th → tries_left 1; rima locked, sumi's 8765 passes
public function test_the_default_admin_pin_works_until_it_is_changed(): void               // 51920 passes; changeAdminPin('246810'); 51920 → admin_wrong_pin; 246810 passes; resetAdminPin(); 51920 passes
public function test_the_admin_lock_belongs_to_one_account(): void                         // owner wrong twice → admin_locked; a second admin account with 51920 passes
public function test_a_missing_admin_pin_is_refused_without_counting(): void               // null, '', [] → admin_pin_required; attendance_locks stays empty
public function test_a_pin_is_compared_exactly_as_typed(): void                            // givePin(rima, '0420'): '0420' passes; 420 (int) and '420' are wrong_pin
public function test_a_junk_pin_is_a_wrong_try_not_an_error(): void                        // 'abcd', str_repeat('9', 200), ['1'] → wrong_pin / locked, no exception besides AttendanceException
public function test_pin_rules_for_setting_one(): void                                     // '123' and '123456789' → pin_format {min: 4, max: 8}; '51920' → pin_matches_admin; changeAdminPin('4321') → pin_matches_employee
public function test_no_event_carries_a_pin(): void                                        // after the flows above, no attendance_events.details contains '4321', '0000' or '51920'
```
`refusal(Closure $work): ?array` on the base class returns `[reason, status, data]` of the thrown `AttendanceException`, or null when nothing was thrown.

- [ ] **Step 2: Run** the test file — expected: fails, `AttendancePinService` missing.
- [ ] **Step 3: Implement** the two services to the interfaces above.
- [ ] **Step 4: Run** the test file — expected: all pass.

### Task 3: Day kinds and closing

**Files:**
- Create: `app/Services/Attendance/AttendanceDayService.php`
- Test: `tests/Feature/AttendanceAdminTest.php`

**Interfaces:**
- Consumes: Task 1, Task 2 (`attendance_pins.tracked_from`).
- Produces `AttendanceDayService`: `liveKind(string $date, AttendanceRules $rules): array` (`{kind, note}`: an admin-set row decides, else the weekly rule); `kind(string $date, AttendanceRules $rules): array` (the stored kind of any existing row, else the weekly rule — a closed day keeps the kind it was closed with); `kindsBetween(string $from, string $to, AttendanceRules $rules): array` (date => `{kind, note}`, one query); `closeDue(AttendanceRules $rules, Carbon $now): void`; `reopenToday(AttendanceRules $rules, Carbon $now): void`; `setSpecialDay(string $date, ?int $kind, ?string $note, int $actorId, AttendanceRules $rules, Carbon $now): void`.
- `closeDue`: start = the day after the newest `attendance_days.date` with `closed_at`, else the earliest employee `tracked_from` (nothing to do when no employee has a PIN), never more than 366 days back. Each date before today is due; today is due only when its live kind is working and the window state is `after`. Per date, in one transaction: write or stamp the day row (`insertOrIgnore`), then for a working day `insertOrIgnore` an Absent (`SOURCE_AUTO`) for every active employee whose `tracked_from` is on or before that date and who has no record. Shop-wide, never branch-filtered.
- `reopenToday`: when today has `closed_at` but is no longer due under the given rules, delete today's `SOURCE_AUTO` rows and clear `closed_at` (delete the row when it is not admin-set).
- `setSpecialDay`: `kind` null removes the admin-set row (a closed row falls back to the weekly kind). A past date: becoming Closed/Off deletes only its `SOURCE_AUTO` rows; becoming Working gives every employee tracked on that date and without a record an Absent. Today: `reopenToday` then `closeDue`. A future date waits.

- [ ] **Step 1: Write the failing tests:**

```php
public function test_after_the_last_time_unsigned_employees_are_absent(): void
{
    $this->at('2026-11-10 10:16:00');
    $this->days()->closeDue(AttendanceRules::load(), AttendanceClock::now());
    $this->assertDatabaseHas('attendances', ['user_id' => $this->rima->id, 'date' => '2026-11-10', 'status' => Attendance::ABSENT, 'source' => Attendance::SOURCE_AUTO]);
    $this->assertDatabaseHas('attendance_days', ['date' => '2026-11-10', 'kind' => AttendanceDay::WORKING]);
}

public function test_nothing_closes_before_the_last_time(): void                       // 10:15:59 → no attendances rows
public function test_closing_catches_up_missed_days_and_skips_the_off_day(): void      // now 2026-11-17 12:00 → rima absent on 10-14, 15, 17; none on Monday 16; day row 16 is OFF
public function test_closing_twice_writes_nothing_new(): void                          // row counts equal after a second closeDue
public function test_closing_keeps_signed_in_and_admin_marked_rows(): void             // a PRESENT and a LEAVE (admin) on the 10th survive closing unchanged
public function test_a_pin_given_after_the_last_time_is_tracked_from_tomorrow(): void  // setEmployeePin at 11:00 → tracked_from 2026-11-11, no absent on the 10th
public function test_a_long_gap_is_caught_up_in_one_call(): void                       // now 2026-12-20 12:00 → 41 dates closed (10 Nov - 20 Dec), 36 absences for rima (5 Mondays skipped)
public function test_only_active_employees_get_absences(): void                        // sumi inactive → no rows for sumi
public function test_marking_a_past_working_day_closed_removes_only_automatic_absences(): void   // auto absent removed, an admin-marked absent stays
public function test_marking_a_past_off_day_working_gives_absences(): void
public function test_a_later_last_time_reopens_today(): void                           // closed at 10:16; rules with last_time 11:00; reopenToday at 10:30 → auto absences gone, closed_at null
public function test_removing_a_special_day_falls_back_to_the_weekly_rule(): void
```

- [ ] **Step 2: Run** `…phpunit tests\Feature\AttendanceAdminTest.php` — expected: fails, service missing.
- [ ] **Step 3: Implement** `AttendanceDayService`.
- [ ] **Step 4: Run** — expected: all pass.

### Task 4: Board and sign-in over HTTP

**Files:**
- Create: `app/Services/Attendance/AttendanceDeviceService.php`, `app/Services/Attendance/AttendanceService.php`, `app/Http/Controllers/Admin/AttendanceController.php`
- Modify: `routes/api.php` (one `use` line beside `EmployeeController`, one group before `Route::prefix('employee')`), `app/Http/Middleware/FlushPublicResponses.php`
- Test: `tests/Feature/AttendanceSignInTest.php`

**Interfaces:**
- Consumes: Tasks 1-3.
- Produces `AttendanceDeviceService`: `COOKIE = 'suglow_attendance_device'`, `COOKIE_PATH = '/api/admin/attendance'`, `DAYS = 400`, `REISSUE_AFTER_DAYS = 30`; `current(Request $request): ?AttendanceDevice` (raw cookie `<id>.<secret>`, sha256 of the secret compared with `hash_equals`, revoked rows never match); `used(AttendanceDevice $device, Request $request, Carbon $now): ?Cookie` (stamps `last_used_at`; returns a fresh cookie when the old one is older than 30 days); `approve(Request $request, string $name, int $actorId, Carbon $now): array` (`[AttendanceDevice, Cookie]`; an already approved browser is renamed, not duplicated); `revoke(int $deviceId, Carbon $now): AttendanceDevice` (404 `device_not_found`); `rows(?AttendanceDevice $current): array`. The cookie is built as `LoginLock` builds its own: HttpOnly, SameSite=Lax, Secure when the request or `session.secure` says so.
- Produces `AttendanceService::board(Request $request, User $account, AttendanceRules $rules, Carbon $now): array` and `signIn(Request $request, User $account, int $employeeId, mixed $pin, AttendanceRules $rules, Carbon $now): array` (`{already, employee, cookie}`), following the spec's nine-step order exactly; the record is written with `Attendance::createOrFirst` on `(user_id, date)` so the loser of a race gets the first record; `employeeRow(User $employee, ?Attendance $record, array $lock): array`.
- Produces `AttendanceController extends AdminController implements HasMiddleware`, `middleware()` = `[new Middleware('permission:attendance')]`, methods `board`, `signIn`, `open`, `month`, `mark`, `unlock`, `employeePin`, `settings`, `day`, `device`, `deviceRemove`, `pin`, `history`, `export`. A private `refuse(AttendanceException $e)` builds the refusal answer. A private `admin(Request $request, Closure $work)` checks the PIN, closes due days, then runs `$work($rules, $now)`; request-shape validation happens inside `$work`.
- Routes, inside the admin group: `Route::prefix('attendance')->name('admin.attendance.')->group(...)`: `GET /board`; `POST /sign-in` with `throttle:120,1,attendance-sign-in`; `Route::prefix('admin')->middleware('throttle:120,1,attendance-admin')` with `POST /open`, `/month`, `/mark`, `/unlock`, `/employee-pin`, `/settings`, `/day`, `/device`, `/device/remove`, `/pin`, `/history`, `/export`.
- `FlushPublicResponses::handle()` returns the response untouched when `$request->is('api/admin/attendance/*')`.

- [ ] **Step 1: Write the failing tests:**

```php
public function test_a_correct_pin_marks_the_employee_present_with_the_dhaka_time(): void
{
    $this->at('2026-11-10 09:05:30');
    $this->signIn($this->owner);
    $this->postJson('/api/admin/attendance/sign-in', ['employee_id' => $this->rima->id, 'pin' => '4321'])
        ->assertOk()->assertJsonPath('data.already', false)
        ->assertJsonPath('data.employee.state', 'present')->assertJsonPath('data.employee.time', '09:05:30');
    $this->assertDatabaseHas('attendances', ['user_id' => $this->rima->id, 'date' => '2026-11-10', 'signed_in_time' => '09:05:30',
        'status' => Attendance::PRESENT, 'source' => Attendance::SOURCE_PIN, 'recorded_by' => $this->owner->id]);
    $this->assertDatabaseHas('attendance_events', ['action' => 'sign_in', 'employee_id' => $this->rima->id]);
}

public function test_signing_in_twice_returns_the_first_record_without_checking_the_pin(): void   // second call at 11:00 with '0000' → 200, already true, time unchanged, no lock row
public function test_sign_in_is_refused_outside_the_window_and_on_days_off(): void                // 05:59:59 → 409 not_open_yet {opens_at: '06:00'}; 10:16:00 → 409 closed_for_today; Monday 16th → 409 off_day {weekday: 1}; a Closed special day → 409 closed_day with its note; a Working special Monday → 200
public function test_utc_morning_is_dhaka_morning(): void                                         // default tz UTC, now 2026-11-10 04:10 UTC → 200 with time 10:10:00; at 18:30 UTC board date is 2026-11-11
public function test_wrong_pins_over_http_count_and_lock(): void                                  // 422 wrong_pin tries_left 1 → 429 locked minutes_left 15 → right PIN 429
public function test_an_admin_mark_of_absent_or_leave_blocks_sign_in(): void                      // 409 marked_by_admin {state: 'leave'}
public function test_an_employee_without_a_pin_inactive_or_from_another_branch_is_not_found(): void   // 404 employee_not_found each
public function test_the_board_lists_the_accounts_tracked_employees_and_no_secrets(): void        // owner sees rima+sumi; a Prime-branch manager sees only the Prime employee; JSON has no 'pin_hash', no '4321'
public function test_with_devices_only_an_unapproved_browser_is_refused(): void                   // settings devices_only → 403 device_not_approved; approve through admin/device, send the cookie (withCredentials + withUnencryptedCookie) → 200; after admin/device/remove → 403
public function test_with_devices_only_off_the_cookie_is_ignored(): void
public function test_a_sign_in_leaves_the_public_cache_alone(): void                              // catalogue GET MISS then HIT; sign-in 200; catalogue GET still HIT
public function test_missing_fields_are_a_validation_error(): void                                // {} → 422 with errors.employee_id and errors.pin
```

- [ ] **Step 2: Run** the test file — expected: 404s, routes missing.
- [ ] **Step 3: Implement** the device service, `AttendanceService`, the controller's `board` and `signIn` (the other twelve methods arrive in Tasks 5-6, each with its route), the routes and the middleware skip.
- [ ] **Step 4: Run** the test file — expected: all pass.

### Task 5: The admin area

**Files:**
- Create: `app/Services/Attendance/AttendanceAdminService.php`
- Modify: `app/Http/Controllers/Admin/AttendanceController.php`, `routes/api.php`
- Test: `tests/Feature/AttendanceAdminTest.php`

**Interfaces:**
- Consumes: Tasks 1-4.
- Produces `AttendanceAdminService`: `state(Request $request, User $account, Carbon $now): array`; `employee(int $id, bool $activeOnly): User` (through `BranchAccess::current()`; 404 `employee_not_found`); `setPin(User $account, int $employeeId, mixed $newPin, Carbon $now): void`; `removePin(User $account, int $employeeId): void`; `unlock(User $account, int $employeeId): void`; `saveSettings(User $account, array $values, Carbon $now): void` (`opens_at` not before `last_time` → `invalid_window`; logs changed keys only; then `reopenToday` and `closeDue` under the new rules); `saveDay(User $account, string $date, ?string $kind, ?string $note, Carbon $now): void`; `approveDevice(...)`, `removeDevice(...)`; `changeAdminPin(User $account, mixed $newPin): void`.
- Validation (inside `admin()`'s work closure): `off_days` array of distinct integers 1-7 (may be empty), `opens_at`/`last_time` `date_format:H:i`, `max_tries` integer 1-10, `lock_minutes` integer 1-1440, `devices_only` boolean, `date` `date_format:Y-m-d`, `note` string max 255, device `name` string 1-80, `page` integer min 1.

- [ ] **Step 1: Write the failing tests:**

```php
public function test_the_default_pin_opens_the_admin_area(): void
{
    $this->at('2026-11-10 09:00:00');
    $this->signIn($this->owner);
    $this->adminPost('admin/open')->assertOk()
        ->assertJsonPath('data.default_pin', true)->assertJsonPath('data.settings.last_time', '10:15')
        ->assertJsonPath('data.settings.off_days', [1])->assertJsonPath('data.wrong_tries.count', 0);
    $this->assertDatabaseHas('attendance_events', ['action' => 'admin_opened', 'actor_id' => $this->owner->id]);
}

public function test_a_wrong_admin_pin_counts_locks_and_does_no_work(): void    // admin/mark with pin '11111' → 422 admin_wrong_pin tries_left 1, no attendances row; at 10:20 a second wrong → 429 admin_locked and nothing was closed (no attendance_days row); right PIN → 429; 15 min later → 200 and wrong_tries.count 2
public function test_a_request_without_a_pin_is_refused_before_validation(): void   // admin/settings with {} → 422 reason admin_pin_required
public function test_changing_the_admin_pin_over_http(): void                    // admin/pin new_pin 246810 → changed; old PIN 422; new PIN opens with default_pin false; '12' → pin_format
public function test_setting_and_removing_an_employee_pin(): void                // set for a third employee → has_pin true, tracked_from today, appears on the board; '51920' → pin_matches_admin; remove → off the board, old records kept
public function test_unlock_clears_an_employee_lock(): void
public function test_a_later_last_time_lets_staff_sign_in_again_today(): void    // 10:30: rima absent (auto); settings last_time 11:00 → rima waiting; sign-in at 10:45 → 200; event settings_changed details {from: {last_time: '10:15'}, to: {last_time: '11:00'}}
public function test_an_opening_time_after_the_last_time_is_refused(): void      // 422 invalid_window, settings unchanged
public function test_special_days_over_http(): void                              // admin/day closed 2026-11-12 'Eid' → state.special_days has it; sign-in on the 12th → 409 closed_day note 'Eid'; kind null removes it
public function test_a_branch_manager_cannot_reach_another_branchs_employee(): void   // admin/mark, admin/unlock, admin/employee-pin for the other branch's employee → 404; admin/month with the other branch's outlet_id → 403
public function test_history_is_newest_first_filters_wrong_tries_and_hides_other_branches(): void
public function test_the_admin_area_works_from_an_unapproved_device(): void      // devices_only on, no cookie: admin/open → 200
```

- [ ] **Step 2: Run** the test file — expected: 404/405 on the new paths.
- [ ] **Step 3: Implement** the service and the controller methods `open`, `unlock`, `employeePin`, `settings`, `day`, `device`, `deviceRemove`, `pin`, `history`.
- [ ] **Step 4: Run** the test file — expected: all pass.

### Task 6: Month sheet, marks, export

**Files:**
- Create: `app/Services/Attendance/AttendanceSheetService.php`, `app/Http/Exports/AttendanceMonthExport.php`
- Modify: `app/Services/Attendance/AttendanceAdminService.php` (`mark`), `app/Http/Controllers/Admin/AttendanceController.php` (`month`, `mark`, `export`)
- Test: `tests/Feature/AttendanceAdminTest.php`

**Interfaces:**
- Consumes: Tasks 1-5.
- Produces `AttendanceSheetService::month(string $month, ?int $outletId, BranchAccess $access, AttendanceRules $rules, Carbon $now): array` (the Sheet). Rows = active employees with a PIN ∪ anyone (`withTrashed`) with a record in that month, limited by `worksAt` (the asked branch, else the account's branches), by name.
- Produces `AttendanceAdminService::mark(User $account, int $employeeId, string $date, string $status, ?string $note, Carbon $now): void` — employee looked up `withTrashed`; a date after today takes only `leave` and `clear` (else `future_mark`); `clear` deletes the row; otherwise the row is written with `SOURCE_ADMIN`, the account, the stamp and the note; a Present that was already Present keeps its sign-in time.
- Produces `App\Exports\AttendanceMonthExport implements FromArray, WithHeadings` built from a Sheet: `new AttendanceMonthExport(array $sheet)`; headings `Employee`, one `"<day> <Mon>"` per day, `Present`, `Absent`, `Leave`; then a blank row, a `Notes` row and `[Date, Employee, Mark, Note, Set by, At]` for every admin-set or noted record. It must not implement `WithCustomValueBinder`.
- `month` validation: `month` `date_format:Y-m`; `outlet_id` nullable integer.

- [ ] **Step 1: Write the failing tests:**

```php
public function test_the_admin_can_turn_an_absent_into_present(): void
{
    $this->at('2026-11-11 09:00:00');
    $this->signIn($this->owner);
    $this->adminPost('admin/open')->assertOk();                         // closes the 10th: rima absent
    $this->adminPost('admin/mark', ['employee_id' => $this->rima->id, 'date' => '2026-11-10', 'status' => 'present', 'note' => 'Was at the bank'])
        ->assertOk()->assertJsonPath('data.month.month', '2026-11');
    $this->assertDatabaseHas('attendances', ['user_id' => $this->rima->id, 'date' => '2026-11-10', 'status' => Attendance::PRESENT,
        'source' => Attendance::SOURCE_ADMIN, 'recorded_by' => $this->owner->id, 'note' => 'Was at the bank']);
    $event = AttendanceEvent::where('action', 'mark')->first();
    $this->assertSame(['absent', 'present'], [$event->details['from'], $event->details['to']]);
}

public function test_the_month_sheet_marks_each_kind_of_day(): void     // on the 13th at 09:00, rima's cells for 9-13 Nov = ['-', 'P', 'A', 'L', '.'] and 14 Nov = ''; a Closed 5th shows 'H'; totals {present: 1, absent: 1, leave: 1}; details of the 12th carry source 'admin', the note and the owner's name
public function test_clear_deletes_the_record(): void
public function test_a_future_date_takes_only_leave_or_clear(): void    // present on the 20th → 422 future_mark; leave → 200; closing the 20th later keeps the leave
public function test_an_automatic_rule_never_touches_an_admin_mark(): void   // admin absent on a working day stays when that day is later marked Closed
public function test_a_deactivated_or_deleted_employee_keeps_past_marks(): void   // sumi present on the 10th, then status inactive / soft-deleted on the 11th: sheet still has sumi's row with 'P' and active false; no absences from the 11th on; sign-in → 404
public function test_a_bad_month_is_a_validation_error_and_an_empty_month_is_empty(): void   // '2026-13', 'abc' → 422 errors.month; '2027-02' → 200, 28 days, rows cells all '' or '-'
public function test_the_export_is_formula_safe(): void                 // employee named '=HYPERLINK("http://x","y")' and a note '=1+1': Excel::raw(new AttendanceMonthExport($sheet), Excel::XLSX) reloaded with IOFactory → those cells are DataType::TYPE_STRING
public function test_the_export_downloads_over_http(): void             // admin/export → 200, content-disposition has Attendance-2026-11.xlsx
```

- [ ] **Step 2: Run** the test file — expected: the new tests fail.
- [ ] **Step 3: Implement** the sheet service, `mark`, the export class and the three controller methods.
- [ ] **Step 4: Run** the test file — expected: all pass.

### Task 7: Permission, menu, seeders, reset command

**Files:**
- Create: `database/migrations/2026_11_10_000003_add_attendance_permission_and_menu.php`, `app/Console/Commands/AttendanceResetAdminPin.php`
- Modify: `database/seeders/PermissionTableSeeder.php` (an `Attendance` entry after the Employees block), `database/seeders/RolePermissionTableSeeder.php` (`['name' => 'attendance']` in the Manager and POS Operator lists and a new block for `Role::find(5)`), `database/seeders/MenuTableSeeder.php` (a row right after Employees: `'name' => 'Attendance', 'language' => 'attendance', 'url' => 'attendance', 'icon' => 'lab lab-line-calendar', 'priority' => 100`)
- Test: `tests/Feature/AttendanceAccessTest.php`

**Interfaces:**
- Migration `up()`: nothing when `permissions` is empty; permission row (`title` `Attendance`, `name` `attendance`, `guard_name` `sanctum`, `url` `attendance`, `parent` 0) if absent; a `role_has_permissions` row for every role id except `Role::CUSTOMER` if absent; `forgetCachedPermissions()`; menu row under the parent of the `employees` row (`type` `MenuType::BACKEND`, `status` 1, priority 100) if the parent exists and the row is absent. `down()` removes the three. The only literal url in the file is `'url' => 'attendance'`.
- Command `attendance:reset-admin-pin`: `AttendancePinService::resetAdminPin()` (deletes row 0 and every admin lock), logs `admin_pin_reset`, prints one line, returns `self::SUCCESS`.

- [ ] **Step 1: Write the failing tests:**

```php
public function test_guests_customers_and_staff_without_the_permission_are_refused(): void
{
    $this->getJson('/api/admin/attendance/board')->assertStatus(401);
    $this->signIn($this->user('Shopper', EnumRole::CUSTOMER, [], false));
    $this->getJson('/api/admin/attendance/board')->assertStatus(403);
    $this->signIn($this->user('New cashier', EnumRole::POS_OPERATOR, [], false));
    $this->getJson('/api/admin/attendance/board')->assertStatus(403);
    $this->adminPost('admin/open')->assertStatus(403);
}

public function test_the_migration_grants_every_role_but_customer(): void        // after up(): roles 1, 3, 4, 5 have it, role 2 does not
public function test_the_menu_row_sits_directly_below_employees(): void          // MenuService order of the Users group: … Employees, Attendance
public function test_running_the_migration_twice_adds_nothing(): void
public function test_nothing_is_added_to_an_unseeded_database(): void
public function test_public_settings_carry_no_attendance_rules(): void           // GET /api/frontend/setting body has no 'last_time', 'devices_only' or 'attendance'
public function test_the_reset_command_restores_the_default_pin(): void          // changeAdminPin, artisan attendance:reset-admin-pin → 51920 opens; event admin_pin_reset
```

- [ ] **Step 2: Run** `…phpunit tests\Feature\AttendanceAccessTest.php` — expected: migration and command tests fail.
- [ ] **Step 3: Write** the migration, the command and the three seeder edits.
- [ ] **Step 4: Run** the three attendance test files plus `AdminAccessTest`, `RouteActionsTest`, `ThrottleBucketsTest`, `PublicResponseCacheTest`, `CustomerSearchesMenuTest` — expected: all pass.

### Task 8: The screens

**Files:**
- Create in `resources/js/components/admin/attendance/`: `AttendanceComponent.vue` (board), `AttendancePinPadComponent.vue`, `AttendanceAdminComponent.vue` (PIN gate + four tabs), `AttendanceMonthTab.vue`, `AttendancePinsTab.vue`, `AttendanceSettingsTab.vue`, `AttendanceHistoryTab.vue`, `attendanceText.js`, `attendanceHttp.js`, `attendanceMenuLabel.js`, `attendanceMenu.js`
- Create: `resources/js/router/modules/attendanceRoutes.js`, `tests/js/attendance.test.js`
- Modify: `resources/js/router/index.js` (import + list entry), `resources/js/components/layouts/backend/BackendMenuComponent.vue` (one import of `attendanceMenu.js`), `resources/js/components/admin/employees/EmployeeListComponent.vue` (an "Attendance" link in `db-card-filter`, `v-if="permissionChecker('attendance')"`), `tests/js/adminSectionsAudit.test.js` (add the new components to its lists)

**Interfaces:**
- Consumes: the API Contract above, nothing else from the server.
- `attendanceHttp.js`: `get(path)`, `post(path, body)` resolving `{ok: true, data}` or `{ok: false, status, reason, data, message}` (never throws for an HTTP error); `download(path, body, filename)` for the xlsx (POST, blob).
- `attendanceText.js`: `tr(key, params)` in the shape of `cashCalculation/cashCalculationText.js`, with `en` and `bn` blocks covering every label and every reason code in the contract.
- `attendanceMenuLabel.js` (no imports): `labels = {en: "Attendance", bn: "হাজিরা", ar: "الحضور"}`, `mergeLabel(global, locale): boolean` — merges `menu.attendance` only when `global.availableLocales.includes(locale)`. `attendanceMenu.js` imports `i18n` and Vue's `watch`, merges for `en` and the current locale, and again whenever `i18n.global.locale` changes.
- `attendanceRoutes.js`: path `/admin/attendance`, lazy component, `meta: {isFrontend: false, auth: true, permissionUrl: "attendance", breadcrumb: "attendance"}`.
- Behaviour the spec fixes: the clock runs from the server's `now` (offset measured at load, re-read every few minutes and when the tab becomes visible); the PIN pad is numeric, masked, works by touch at phone width; a wrong PIN shows the tries left; the admin PIN lives in component memory only and is dropped on leaving the page, after 5 idle minutes and on any `admin_*` reason; the Month tab has its own previous/next month switcher (future months allowed, for planned leave), a branch filter, a horizontally scrolling grid with a fixed name column, admin-set marks drawn differently with who/when/note, and a cell popup with Present / Absent / Leave / Clear and a note; time-of-day settings use selects (hour, minute, AM/PM), special days use the vuepic Datepicker with `utc="false"`; turning a past off or closed date into a working day warns before saving.

- [ ] **Step 1: Write the failing test** `tests/js/attendance.test.js`:

```js
test("no attendance wording ships in the storefront language files", …)   // /attendance|হাজিরা/i absent from resources/js/languages/{en,bn,ar}.json
test("only the admin side imports the attendance folder", …)               // the only files outside the folder that import from it: router/modules/attendanceRoutes.js and layouts/backend/BackendMenuComponent.vue; store/index.js and app.js do not
test("the attendance page is a lazy route with its permission", …)        // component: () => import(, permissionUrl: "attendance"
test("the menu label is never merged into a locale that is not loaded", () => {
    const merged = [];
    const global = { availableLocales: ["en"], mergeLocaleMessage: (locale, messages) => merged.push([locale, messages]) };
    assert.equal(mergeLabel(global, "bn"), false);
    assert.equal(mergeLabel(global, "en"), true);
    assert.deepEqual(merged, [["en", { menu: { attendance: "Attendance" } }]]);
});
test("the admin PIN is never put in storage or a URL", …)                 // no localStorage / sessionStorage / document.cookie in the folder; attendanceHttp sends bodies, never query strings
test("every reason code has wording in both languages", …)                // each reason in the contract appears as a key in the en and bn blocks
test("the attendance screens use no native pickers, d-block or blank glyphs", …)   // no type="date|time|month", no d-block, no lab-line-(lock|plus|minus|close)
```

- [ ] **Step 2: Run** `node --test tests/js/attendance.test.js` — expected: fails, files missing.
- [ ] **Step 3: Build** the files above.
- [ ] **Step 4: Run** `node --test tests/js/attendance.test.js tests/js/adminMenuRoutes.test.js tests/js/adminSectionsAudit.test.js` — expected: all pass.

### Task 9: Rider — formula-safe follow-up export

**Files:**
- Modify: `app/Http/Exports/CustomerFollowUpExport.php`
- Test: `tests/Feature/CustomerFollowUpExportFormulaTest.php`

- [ ] **Step 1: Write the failing test** `test_a_customer_name_starting_with_equals_is_exported_as_text` — build the real `CustomerFollowUpExport` over a row whose name is `=HYPERLINK("http://x","y")`, `Excel::raw(...)`, reload, assert the name cell is `DataType::TYPE_STRING` and the phone column is still a string.
- [ ] **Step 2: Run** it — expected: fails (the cell is a formula).
- [ ] **Step 3: Change** the class to `extends \App\Support\SafeExcelValueBinder` with `public function bindValue(Cell $cell, $value): bool`, keeping its column-B rule and falling through to `parent::bindValue()`.
- [ ] **Step 4: Run** it — expected: passes.

### Task 10: Verification and release

- [ ] **Step 1:** `npm test` — expected: every JS test passes.
- [ ] **Step 2:** full PHPUnit through Herd's `php.bat` — expected: no failures (report honestly any that belong to the other session's unfinished work).
- [ ] **Step 3:** `npm run build` (only after PHPUnit has finished).
- [ ] **Step 4:** browser harness: the board at phone and till widths, the PIN pad by touch, the four admin tabs, the month grid scrolling with its fixed name column.
- [ ] **Step 5:** one fresh reviewer over the attendance files; fix what it finds.
- [ ] **Step 6:** `make-zip.ps1`, verify the zip, and hand over the SSH block: phpMyAdmin export first, `php artisan migrate --force`, then the checks — `api/admin/attendance/board` answers 401 with `Accept: application/json`, the sidebar shows Attendance below Employees, the storefront bundle has no attendance wording. After deploy the owner opens Attendance → Admin with the PIN and sets each employee's PIN.
