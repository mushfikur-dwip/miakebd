# Employee attendance — design (approved)

Date: 2026-11-10. Status: **approved by the owner on 2026-11-10** with the
words "Approve, any device": the plan as written, with sign-in allowed on any
device where a staff member is signed in (`devices_only` starts off), and the
export rider included. The owner asked for a plan first and said to build only
after they approve it. Every choice the owner did not make is marked "Claude's
call"; the owner was shown them with the plan and struck none. A second
engineer read this as the builder would and checked its statements against the
code; the answers are folded in.

## Intent

The owner's ask, in their words:

> make a system in emplyee page there can do attendance when tap sign in with
> there indivisual pin decided by admin, it will keep the attendance of the
> emplyee except monday because its off day emplyee, admin can set from seeting
> in emplyee page that is pin protected 51920 , (2 time can try only) time of
> last attendance 10:15 ,website will operate thin in back end only admin and
> stuff can call for customer it is hidden and no data cost no call, website ill
> maintain local bd time, but admin with pin can make absent to present.
> everything is editable, make plan and let me know then if i approve then build
> the system

What it is for (inferred, the owner did not say why): the shop wants a record,
kept by the website and not on paper, of which employee came to work on time
each working day, that staff cannot fake and the owner can correct.

## What the owner decided

1. It lives in the Employees part of the admin panel.
2. An employee taps **Sign in** and types **their own PIN, chosen by the admin**.
3. Attendance is kept every day **except Monday**, the weekly off day.
4. The settings are **behind a PIN, 51920**.
5. A PIN may be tried **2 times only**.
6. The **last time to give attendance is 10:15**.
7. **Back end only**: admin and staff. For customers it is hidden, costs no
   data and makes no call.
8. The website keeps **Bangladesh local time**.
9. **The admin, with the PIN, can change absent to present.**
10. **Everything is editable.**

## How it works today (what this touches)

- An employee is a `users` row whose role is not Admin or Customer
  (`User::scopeEmployees`, `EmployeeService::$blockRoles`). Some employees have
  `can_login = false`: they exist only to be credited with sales and cannot
  sign in to the website at all. Employees can be tied to branches through
  `outlet_user`; none means every branch (`App\Support\BranchAccess`,
  `User::scopeWorksAt`).
- The Employees page needs the `employees` permission. By default only Admin
  and Manager have it; a POS Operator has `dashboard`, `pos`, `pos-orders`.
  So the till computer, signed in as a cashier, cannot open the Employees page.
- Every `api/admin/*` route sits behind
  `auth:sanctum, active, staff, branch, throttle:300,1,admin, flush.public`
  (`routes/api.php:254`). Tests pin four rules a new admin controller must meet:
  - `AdminAccessTest`: the controller implements `HasMiddleware` and every
    routed method is covered by a `permission:` middleware.
  - `RouteActionsTest`: every routed method exists and is public.
  - `ThrottleBucketsTest`: every numbered throttle names its bucket
    (third argument), and one bucket name carries one limit.
  - `PublicResponseCacheTest::test_every_admin_route_clears_the_cache_on_writes`:
    every admin route carries `flush.public`.
- `flush.public` (`FlushPublicResponses`) empties the storefront's shared
  catalogue cache after **every** successful admin request that is not
  GET/HEAD/OPTIONS. A PIN must travel in a request body, so attendance requests
  are POSTs: left alone, each sign-in would empty the customers' cache.
- PINs exist already for cash and stock: `App\Services\CashPinService`
  (bcrypt hashes in `cash_pins`, wrong tries in `cash_pin_failures`, the PIN
  sent in the body of each guarded request and checked every time). Its default
  branch PIN is also `51920`. The stock switch (`StockSetupService`,
  `StockListComponent.vue`) shows the PIN-box pattern the admin uses today.
- Staff devices are already recognised by a signed, HttpOnly cookie
  (`App\Support\LoginLock`, cookie path `/api/auth`).
- Time: `config('app.timezone')` comes from the Site setting (`TIMEZONE` in
  `.env`), which an admin can change. It is expected to be Asia/Dhaka on the
  live site, but this design does not rely on it. Pages such as Cash
  Calculation take "today" from the server, never from the device.
- The storefront bundle: `resources/js/languages/en.json` and
  `resources/js/router/index.js` (with every `router/modules/*.js` route list)
  are in the entry chunk every customer downloads. Admin page components are
  lazy chunks; admin store modules load through `registerAdminModules()`; admin
  wording that must not ship to customers lives in a text module beside the
  page (`cashCalculationText.js`, `cashHttp.js`).
- Sidebar and breadcrumb labels are `$t('menu.' + key)`
  (`BackendMenuComponent.vue`, `BreadcrumbComponent.vue`), both admin chunks.
- New permissions and menu rows reach existing installs through data-patch
  migrations (`2026_09_27_000002_add_cash_calculation_permission_and_menu.php`,
  `2026_10_24_000003_add_customer_follow_up_menu.php`), mirrored in the seeders.
  `tests/js/adminMenuRoutes.test.js` fails when a menu url has no page.
- `/admin/*` is a private tree in `App\Support\StorefrontPaths`; a new admin
  path needs no entry there.
- Nothing named "attendance" exists anywhere in the project.

## Goals

1. Each tracked employee can record "I am here" once per working day by tapping
   their name and typing their PIN, between the opening time and the last time.
2. Whoever has not signed in by the last time is recorded absent, by the
   website, without anyone doing anything.
3. The weekly off day (Monday) and days the shop is closed carry no attendance
   and no absence.
4. An admin area behind the admin PIN holds everything else: the month sheet,
   corrections (absent to present and any other change), each employee's PIN,
   the rules, the approved devices and the history.
5. Two wrong tries lock the PIN that was tried.
6. Every date and time is Bangladesh time taken from the server.
7. Customers see nothing, download nothing for it, and their phones make no
   request for it; using the system never slows the customer site.
8. Every rule and every record can be changed by the admin, and every change
   is written down with who made it and when.

## Non-goals

- No sign-out, working hours, overtime or breaks.
- No "late" mark: after the last time the employee is absent until the admin
  changes it.
- No salary or payroll calculation.
- No SMS, Telegram or email alerts.
- No photo, fingerprint, GPS or network-address check.
- No attendance for the Admin role (the owner's own account).
- No employee self-service (an employee cannot see their own month or change
  their own PIN).

## Anti-goals

- A customer's browser must never load attendance wording, call an attendance
  URL, or wait longer because staff are signing in.
- A PIN must never appear in a URL, a log line, a response, `localStorage`, or
  the history. Employee PINs cannot be read back by anyone, the admin included.
- The 2-try rule must not be able to lock the cash page or the stock switch,
  and their limits must not count attendance tries.
- A change of rules must never rewrite days that are already recorded.
- The device's clock must never decide a date or a time.

## Constraints

- Main checkout `E:\suglow-web\miakebd`, shared with other live sessions:
  targeted edits only, never `git commit` (the owner commits), scratch files in
  `%TEMP%` only.
- The local `.env` points at the production database: no `artisan migrate`, no
  database writes, no reads of production data from this machine. Tests run in
  PHPUnit on in-memory sqlite through Herd's `php.bat`, only while
  `bootstrap/cache/config.php` is absent.
- SQL must run on sqlite (tests) and MySQL (live).
- No new Composer or npm package (the host cannot run `composer install`).
- No cron entry and no `ScheduleFallback` task: the host's cron has stopped
  before, and the fallback runs after customer page loads.
- Legacy services call a stray `DB::rollBack()` in their catch blocks; the new
  code must not copy that. A wrong-PIN record must be saved before the request
  fails.
- `Settings::group()` handles are single-use and values are strings.
- Admin UI rules of this project: no native date inputs (vuepic Datepicker with
  `utc="false"`), `d-block` has no CSS (use Tailwind `block`), several Iconly
  glyphs are blank (every lock, plus/minus/close: use Font Awesome; sizes need
  `!text-*`), pages with a period open on the current month
  (`MonthFilterComponent`).
- The release ends with the project's hand-off: tests, `make-zip.ps1` zip,
  the old-style SSH block with `php artisan migrate --force`, post-deploy
  checks.

## Approaches

### Where it lives

**A. Its own Attendance screen, reached from the Employees page, with its own
permission; the admin area is inside it behind the PIN. (Chosen, Claude's
call.)** An "Attendance" button on the Employees page and an "Attendance" item
under Employees in the sidebar both open `/admin/attendance`. A new permission
`attendance` decides who can open it, so the till computer signed in as a
cashier can show it without that cashier gaining the Employees page.

B. A tab inside the Employees page under the `employees` permission. Closest to
the owner's words, but only Admin and Manager can open that page today, so the
shop computer would have to stay signed in as a manager, and everyone signing
in would stand in front of the employee list with phone numbers and sales.
Rejected.

C. No screen: count a staff login before 10:15 as attendance. No PIN and no
tap, which is not what the owner asked; employees without a login could never
be present; a login from home would count. Rejected.

### How an absence comes to exist

**Stored when the day closes, by whichever attendance request comes first
after the last time. (Chosen, Claude's call.)** Attendance requests begin by
closing the days that are due (an admin request once its PIN is accepted); the
work is idempotent and usually one small query. Days stay as recorded when
rules, PINs or employees change later.

Worked out on every read from "no record means absent": no writes, but
changing the off day or removing a PIN would silently rewrite past months.
Rejected.

A scheduled command: needs the host's cron, which has failed before, or the
fallback that runs behind customer page loads. Rejected.

### Where sign-in is allowed — the owner's choice

A PIN proves who is signing in, not where they are. An employee with a website
login could sign in from home at 10:14.

A1. Only on devices the admin has approved (Claude's recommendation; not
chosen). The admin opens the Attendance screen once on each shop computer or
tablet, types the admin PIN and presses "Approve this device". Sign-in works
only there. A cleared browser needs approving again.

**A2. On any phone or computer where a staff member is signed in. (Chosen by
the owner.)** Nothing to set up; sign-in from home is possible.

It is one switch in the settings (`devices_only`), so the choice is only the
starting position: the switch starts off, and the approved-devices list is
built all the same so the owner can turn it on later.

## Design

### Screens

**Attendance board** (`/admin/attendance`, permission `attendance`). Shows the
server's date and time, today's state, and one row per tracked employee the
signed-in account may see.

```
Attendance    Tue 10 Nov 2026    9:52 AM    Sign-in closes 10:15 AM

Rahim       Present  9:41 AM
Karim       Not signed in                  [ Sign in ]
Sumaiya     Not signed in                  [ Sign in ]
Jannat      Locked, 12 min left (2 wrong PINs)

                                           [ Admin ]
```

- **Sign in** opens a PIN pad for that employee: the name, a masked numeric
  box, large number keys (it must work on a touch till and a phone). A correct
  PIN records Present at the server's time and the row changes at once. A wrong
  PIN says how many tries are left; the second locks the row.
- Other states of the screen: before opening ("Sign-in opens 6:00 AM"), after
  the last time (unsigned rows read Absent, no buttons), off day ("Monday, off
  day"), closed day ("Closed: Eid"), device not approved ("This device is not
  approved for attendance. An admin can approve it with the PIN."; rows stay
  visible, buttons hidden).
- The clock on the page runs from the server's time (offset measured at load),
  not from the device.

**Admin area** (button "Admin" on the board; asks for the admin PIN). Four tabs:

1. **Month** (opens on the current month, month switcher, branch filter,
   Excel export).

   ```
   November 2026   1  2  3  4  5  6  7  8  9  10 ...   P   A   L
   Rahim           P  -  P  P  A  P  P  P  -  P        7   1   0
   Karim           P  -  A  P  P  L  P  P  -  .        5   1   1
   ```

   `P` present, `A` absent, `L` leave, `-` off day, `H` closed day, `.` not
   yet decided today, blank = not tracked that day. A mark set or changed by
   the admin is visibly different from a PIN sign-in (builder's choice of
   marker) and shows who, when and the note. Tapping a box opens Present /
   Absent / Leave / Clear and a note; saving it is the owner's "absent to
   present".
2. **PINs**: every employee this login may see, with "Set PIN", "Change PIN",
   "Remove PIN" and "Unlock". A PIN is shown only while the admin types it.
3. **Settings**: weekly off day(s), opening time, last time, tries allowed,
   lock minutes, "sign-in only on approved devices" with the list of approved
   devices (name, approved by, last used, Remove) and "Approve this device",
   special days (a date marked Closed with a note, or Working to open on an
   off day), change admin PIN.
4. **History**: newest first; time, account, device, what happened, employee,
   details; filters for employee and for wrong tries. When wrong admin-PIN
   tries happened since the last successful opening, the admin area says so
   when it opens.

The admin PIN is held in the page's memory only, sent with every admin request
and checked by the server every time (the project's existing pattern). The
admin area locks itself when the page is left, after 5 idle minutes, and on any
PIN error.

### Rules

**Time.** One helper (suggested `App\Support\AttendanceClock`) returns "now" in
`Asia/Dhaka`; the zone is a constant, not a setting. Every date and time this
feature stores, compares or shows comes from it. Dates and times are stored as
Dhaka wall-clock values (`date` as `Y-m-d`, sign-in time as `H:i:s`, event time
as `Y-m-d H:i:s`) and never cast through the app timezone, so a wrong
`TIMEZONE` in `.env` cannot shift attendance. Shown as 12-hour time.

**Kinds of day.** For a date: an admin "special day" row decides if there is
one (Closed or Working); otherwise the weekly rule does (weekday in `off_days`
means off, else working). Weekdays are ISO numbers, Monday = 1.

**Sign-in window.** On a working day, from `opens_at` (06:00) through
`last_time` (10:15) inclusive: 10:15:59 is accepted, 10:16:00 is refused.

**Who is tracked.** An active employee (`User::employees()`, status active)
who has an attendance PIN. Tracking starts on the day the PIN is first set if
that is before that day's last time, otherwise the next day (`tracked_from`).
Removing the PIN stops tracking; records already made stay. Deactivated or
deleted employees drop off the board and get no further absences; their past
records stay and still show in past months.

**Who sees whom.** Every list of employees (board, month, PINs, history) goes
through `BranchAccess::current()` and `User::worksAt()`, as the cash page does,
and every request that names an `employee_id` (sign-in, mark, unlock, employee
PIN) refuses an employee outside the signed-in account's branches.
`EnsureBranchAccess` does not look at `employee_id`, so the service checks it.
The admin PIN does not widen this (Claude's call): a branch-limited login that
knows the PIN manages its own branch's employees only; the owner's own login,
which has every branch, manages everyone. The rules, the approved devices and
the admin PIN are shop-wide. History rows about no particular employee
(settings, devices, admin PIN tries) show to every PIN holder. The month's
branch filter is sent as `outlet_id`, so `EnsureBranchAccess` guards it.

**Sign-in, in this order** (`POST`, body `employee_id`, `pin`):
1. Days that are due are closed (below).
2. `devices_only` on and this browser is not an approved device: refused, 403.
3. The employee is not tracked or not visible to this account: refused.
4. The employee is already Present today: the existing record is returned
   ("already signed in at 9:41") without looking at the PIN or the clock, so a
   retry after a lost connection never reads "closed".
5. Today is not a working day, or now is outside the window: refused, 409, with
   the reason.
6. The admin has marked the employee Absent or Leave for today: refused, 409.
7. The employee's PIN is locked: refused, 429, with the minutes left.
8. Wrong PIN: the failure is saved, then refused, 422, with tries left; at the
   limit the lock starts and the answer is 429.
9. Correct PIN: tries reset; Present is stored with the time, the device and
   the signed-in account; the event is logged; the row is returned.

Two requests at once cannot make two records: `(user_id, date)` is unique and
the loser returns the existing record.

**Tries and locks.** One rule for both kinds of PIN, two settings:
`max_tries` (2) and `lock_minutes` (15). Wrong tries are counted in a row; the
count returns to zero on a correct PIN, when a lock ends, on an admin unlock,
and at the start of a new day. At `max_tries` the PIN is locked for
`lock_minutes`.
- An **employee PIN** is locked per employee, wherever it is tried. The admin
  can unlock it at once.
- The **admin PIN** is locked per signed-in account, so a cashier guessing on
  the till cannot lock the owner's own login.
- Attendance tries are counted in their own table and never touch
  `cash_pin_failures`.

**Closing a day.** The board, a sign-in, and every admin request whose PIN was
accepted begin by closing what is due, oldest first, starting after the last
closed date (or at the earliest `tracked_from` when nothing is closed yet;
nothing to do while no employee has a PIN):
- A date before today, or today once now is past the last time on a working
  day, is due.
- Closing writes the day's kind into `attendance_days` with `closed_at`, and
  for a working day adds an Absent record (source "auto") for every employee
  tracked on that date who has no record.
- Unique keys make it safe to run twice or from two requests at once.
- Today's kind stays live until it closes.
- Saving settings, a special day or an employee's PIN is an attendance request
  like any other: the days that are due are closed first, under the rules and
  the PINs as they were, and only then is the change saved.
- Closing looks at employees as they are when the day is closed (active, and
  tracked from on or before that date). If nobody opens Attendance for some
  days, an employee deactivated in between gets no absences for those days.
  Accepted.

**Changing rules and days.**
- Settings apply from the moment they are saved and never touch earlier days.
  If the change reopens today (a later last time, or today becomes off or
  closed), today's automatic absences are removed and today is open again.
- Marking a past date Closed or Off removes that date's automatic absences
  only; records made by PIN or by the admin stay.
- Marking a past off or closed date Working gives every tracked employee
  without a record an Absent for it; the screen warns before saving.
- A special day on a future date simply waits.

**Admin marks.** Present, Absent, Leave or Clear, with an optional note, on any
past date or today; on a future date only Leave (planned leave) and Clear. A
record the admin set has source "admin" and is never removed or changed by the
automatic rules. Clear deletes the record.

**PINs.** 4 to 8 digits. The admin PIN is `51920` until changed (no row means
the default); changing it needs the current one. An employee PIN equal to the
admin PIN is refused. All are stored as bcrypt hashes. If the admin PIN is
forgotten, one artisan command on the server puts it back to the default
(Claude's call; the owner has SSH for deploys).

### Data

Six tables plus one settings group. Names are suggestions; the shape is the
design.

| Table | Holds | Columns that matter |
|---|---|---|
| `attendance_pins` | one row per tracked employee, and row `user_id = 0` for the admin PIN once it is changed (as `CashPinService::METHOD_PIN_ROW` does) | `user_id` unique, `pin_hash`, `tracked_from` date null, `set_by` |
| `attendance_locks` | the try counter for one PIN and one subject | `scope` (employee / admin), `subject_id` (employee id, or the signed-in account id for the admin PIN), `failed_tries`, `failed_on` date, `locked_until`; unique `(scope, subject_id)` |
| `attendances` | one record per employee per day | `user_id`, `date`, `status` (1 present, 2 absent, 3 leave), `signed_in_time` null, `source` (1 pin, 2 admin, 3 auto), `device_id` null, `recorded_by`, `note` null; unique `(user_id, date)`; index `date` |
| `attendance_days` | a date's kind, once closed or once the admin set it | `date` unique, `kind` (1 working, 2 off, 3 closed), `note` null, `by_admin` bool, `closed_at` null, `set_by` null |
| `attendance_devices` | approved browsers | `name`, `token_hash` unique, `created_by`, `last_used_at`, `revoked_at` null |
| `attendance_events` | the history | `happened_at`, `actor_id`, `employee_id` null, `action`, `details` json null, `device_id` null, `ip` |

Settings group `attendance` (through the `Settings` facade, defaults in code so
no settings migration is needed): `off_days` "1", `opens_at` "06:00",
`last_time` "10:15", `max_tries` "2", `lock_minutes` "15", `devices_only` "0"
(the owner's choice; "1" turns approved devices on).

Events to log: sign-in, wrong PIN, lock, unlock, mark (old and new value,
note), clear, PIN set, PIN removed, settings changed (old and new), special
day changed, device approved, device removed, admin area opened, wrong admin
PIN, admin PIN locked, admin PIN changed. Never a PIN.

No foreign-key constraints: users are soft-deleted and their records must
stay, and row 0 of `attendance_pins` is not a user.

### API

All under `api/admin/attendance/`, inside the existing admin group, in one
controller (suggested `App\Http\Controllers\Admin\AttendanceController`) that
implements `HasMiddleware` with `permission:attendance` on every method. A
dedicated exception carries the status (422 wrong PIN, 429 locked, 409 not
allowed now, 403 device), as `CashException` does. No route parameters; ids and
dates travel in the body.

| Route | Does |
|---|---|
| `GET board` | server time, today's kind and window, device state, employees with today's state, this account's admin-PIN lock |
| `POST sign-in` | the steps above |
| `POST admin/open` | checks the PIN; returns settings, employees with PIN and lock state, devices, wrong-try notice |
| `POST admin/month` | the sheet for `month` (`Y-m`) and optional `outlet_id` |
| `POST admin/mark` | Present / Absent / Leave / Clear for one employee and date |
| `POST admin/unlock` | ends an employee's lock |
| `POST admin/employee-pin` | set, change or remove an employee's PIN |
| `POST admin/settings` | saves the rules |
| `POST admin/day` | sets or removes a special day |
| `POST admin/device` | approves this browser; `POST admin/device/remove` revokes one |
| `POST admin/pin` | changes the admin PIN |
| `POST admin/history` | a page of events |
| `POST admin/export` | the month as an Excel file |

Every `admin/*` request carries `pin` in the body. The PIN is checked before
anything else: when it is wrong or locked, the try is counted and logged and
nothing else happens (no closing, no change). Once it is accepted, due days are
closed, then the request does its work. Admin requests work from any device:
the owner corrects attendance from home.

Throttles: `sign-in` gets one named bucket and the `admin/*` routes another, on
top of the group's. A numbered throttle is keyed on the signed-in account, and
on a shared till every employee signs in under the same account, so the
sign-in bucket must be roomy enough for the whole shop signing in within a few
minutes, wrong tries included. The lock, not the throttle, is what stops
guessing.

The export is a plain Maatwebsite class beside the others (`app/Http/Exports`,
namespace `App\Exports`). The formula-safe binder is the project-wide default
(`App\Support\SafeExcelValueBinder`, set in `AppServiceProvider`), so the class
must **not** implement `WithCustomValueBinder`: `CustomerFollowUpExport` does,
and by extending Maatwebsite's own binder it loses that protection for every
column but one. `ExportFormulaInjectionTest` exercises no real export class, so
this export gets its own test with an employee name and a note that start with
`=`. Every existing export route is a GET; this one is a POST because it
carries the PIN.

### Approved devices

A cookie `suglow_attendance_device` holding `<id>.<random secret>`; only the
secret's sha256 is stored. HttpOnly, SameSite=Lax, Secure as `LoginLock` sets
it, path `/api/admin/attendance`, 400 days, issued again on use when it is
more than about a month old (browsers cap cookie life near 400 days). Read
raw from the request as `LoginLock` does. Approving needs the admin PIN typed
on that device; removing works from anywhere. With `devices_only` off the
cookie is ignored.

If a shop device loses its approval while the owner is away (a cleared
browser), nobody can sign in on it. The owner can switch `devices_only` off
from their own phone for that morning, or put the day right afterwards with
the PIN. The plan shown to the owner says so.

Someone with a website login has to be signed in on the device for the board
to open at all; employees without a login depend on that.

### Permission, menu, page

- Permission `attendance`, added by a data-patch migration and granted to
  **every existing role except Customer** (Claude's call: the screen shows only
  names and today's state, and it must open under whatever account the shop
  computer is signed in with; the owner can untick it per role). The
  cash-calculation migration is the model for creating the permission (keep
  its `forgetCachedPermissions()` call), but it grants by fixed role ids, so
  the loop over roles is new code. Mirrored in `PermissionTableSeeder` and
  `RolePermissionTableSeeder`: the Manager and POS Operator lists, and a new
  block for the Stuff role (role 5 has none today) so a fresh install matches a
  migrated one; Admin already takes every permission. Signed-in browsers pick
  it up through the existing access refresh.
- Menu row "Attendance" (`language` `attendance`, `url` `attendance`) under the
  same parent as Employees with a priority that puts it directly below
  Employees, `type` `MenuType::BACKEND`; mirrored in `MenuTableSeeder`. Model:
  `2026_10_29_000003_add_customer_searches_menu.php` (it sets `type`; the
  cash-calculation one does not), with `CustomerSearchesMenuTest` as the test
  template. The icon must be a glyph that exists in the icon font.
- Route `/admin/attendance` in a new `router/modules/attendanceRoutes.js`
  (lazy component, `permissionUrl: "attendance"`, `breadcrumb: "attendance"`).
- An "Attendance" button in the Employees list header, shown to accounts that
  hold the permission.

### Keeping it away from customers

1. No storefront route, link, component, store module or request.
2. The API exists only under `api/admin/attendance/`; customers and guests are
   refused by the `staff` gate and the permission.
3. Wording lives in an admin-only text module beside the page (English and
   Bengali, as `cashCalculationText.js`). **No key is added to
   `languages/*.json`.** The sidebar and breadcrumb label `menu.attendance` is
   merged into i18n by a small module inside the admin chunk. Trap: merge only
   into a locale that is already loaded (`en` always; another locale after it
   becomes active). Merging into a locale that is not loaded yet makes
   `loadLocale()` think it is loaded and the whole admin loses its language.
4. No Vuex module in `store/index.js`; the page keeps its own state with a
   small HTTP helper like `cashHttp.js`.
5. The single addition to the file customers download is the route entry in
   the router's page list (path, name, permission, lazy import), the same as
   every admin page: about 0.1 kB compressed, no request, nothing shown. Making
   that lazy too would cost more bytes of loader than it saves.
6. Attendance requests must not empty the storefront cache.
   `FlushPublicResponses` skips requests under `api/admin/attendance/`; the
   routes keep the middleware, so `PublicResponseCacheTest` stays as it is, and
   a new test proves a sign-in leaves a cached catalogue response a HIT.
7. No scheduled command and no `ScheduleFallback` task.
8. The `attendance` settings never appear in a public settings response.

### Errors the user sees

Short, and in the language the admin panel is showing. Admin API routes set no
locale (`localization` is on the `auth` and `profile` groups only) and the cash
PIN messages exist in English only, so the server does not word these. It
answers with the status, a reason code and the numbers (tries left, minutes
left, the time), plus a plain English `message` as a fallback, and the page
words it from its own text module. Tests assert status and code, not text.

The reasons: wrong PIN with tries left; locked with minutes left; sign-in not
open yet; sign-in closed, ask the admin; off day; closed day; device not
approved; already signed in at a time; marked Absent or Leave by the admin;
employee not found here. A lost connection on sign-in says so and lets the
employee try again; a repeat cannot double-record.

## Testing

PHPUnit feature tests (templates: `CashCalculationTest`, `StockZeroSwitchTest`,
`PosBranchAccessTest`), time fixed with `Carbon::setTestNow`:

- Sign-in: success stores Present with the Dhaka time; 10:15:59 accepted and
  10:16:00 refused; before opening refused; Monday refused; closed day refused;
  untracked, inactive and other-branch employees refused; second sign-in
  returns the first; an admin Leave blocks sign-in.
- Time: with the app timezone set to UTC the date and the window still follow
  Dhaka (a sign-in at 04:10 UTC is 10:10 and accepted; the Dhaka date rolls
  over at 18:00 UTC).
- Tries: a wrong PIN is saved although the request fails; the second locks;
  a locked employee is refused with a correct PIN; the lock ends after the
  minutes; a correct PIN, an unlock and a new day reset the count; changing
  `max_tries` and `lock_minutes` takes effect; attendance failures add nothing
  to `cash_pin_failures`.
- Admin PIN: default works until changed; wrong twice locks that account only;
  every `admin/*` route refuses a missing or wrong PIN and changes nothing but
  the try count and the history; changing the PIN needs the current one; an
  employee PIN equal to the admin PIN is refused.
- Closing: absences are written once for a past working day and for today
  after the last time; nothing on an off or closed day; idempotent; an employee
  who gets a PIN after the last time is not absent that day; a later settings
  change leaves closed days untouched; moving the last time later reopens
  today; marking a past day Closed removes only automatic absences.
- Marks: absent to present, present to absent, leave, clear, future leave only;
  each writes an event with old and new values.
- Branches: a branch-limited account with the correct admin PIN cannot list,
  mark, unlock or set a PIN for an employee of another branch.
- Export: the month's file carries the same marks and totals as the sheet; an
  employee name and a note starting with `=` are written as text.
- Devices: with the switch on, sign-in without the cookie is 403 and with it
  works; a revoked device is refused; with the switch off no cookie is needed;
  admin routes never need the cookie.
- Access: a customer token and a guest get 401/403 on every attendance route;
  a role without the permission gets 403; the data-patch migration is
  idempotent and skips an unseeded database.
- Customers: a successful sign-in leaves the public cache a HIT; the public
  settings response has no attendance key; no PIN or hash appears in any
  response or event.
- The existing suite stays green (`AdminAccessTest`, `RouteActionsTest`,
  `ThrottleBucketsTest`, `PublicResponseCacheTest`, `ExportFormulaInjectionTest`).

JS tests (`node --test tests/js`): `languages/*.json` contain no attendance
key; `store/index.js` and the storefront entry import nothing from the
attendance folder; the route module's component is a lazy import;
`adminMenuRoutes.test.js` passes with the new menu url; the label module never
merges into a locale that is not loaded; the screens use no `d-block`, no
native date input and no blank Iconly glyph (extend `adminSectionsAudit`).

In a real browser (the project's mocked-API harness): the board on a phone
width and on the till width, the PIN pad by touch, the admin area's four tabs,
the month grid scrolling with a fixed name column.

## Release

Two migrations (tables; permission and menu data patch). No new package, no
cron change, no `.env` change. Hand-off as usual, with
`php artisan migrate --force` after a phpMyAdmin export, and post-deploy
checks: `api/admin/attendance/board` answers 401 with
`Accept: application/json` (deployed and routes cached); the sidebar shows
Attendance for the owner; the storefront bundle has no attendance wording.

After the deploy the owner: opens Attendance, opens the admin area with the
PIN, sets each employee's PIN, and (with approved devices on) approves each
shop device once.

## Rider, not attendance (approved with the plan)

Found while checking the export rules above. `CustomerFollowUpExport` extends
Maatwebsite's `DefaultValueBinder` and implements `WithCustomValueBinder`, so
its Name column (typed by the customer) and its Last note column bypass
`SafeExcelValueBinder`: a customer name starting with `=` would reach the
owner's Excel as a live formula. Read from the code, not run. The fix is to
extend `SafeExcelValueBinder` instead (its `bindValue` declares `: bool`, so
the override must too) and to add a test on the real class. The owner was told
about it together with the plan and approved without asking to leave it out,
so it is built.

## Claude's calls, in one place

1. Its own Attendance screen and permission, opened from the Employees page.
2. The attendance PIN is separate from the cash PIN although both start at
   51920; changing one does not change the other. If cashiers know the cash
   page's 51920, the owner should change the attendance PIN on day one.
3. The 2-try rule applies to employee PINs as well as the admin PIN.
4. After 2 wrong tries the lock lasts 15 minutes (both numbers editable); the
   admin can unlock an employee at once.
5. Sign-in opens at 06:00 (editable), so nobody signs in at midnight for the
   next day.
6. After 10:15 means absent; there is no "late".
7. A third mark, Leave, and "special days" (Closed, or Working on an off day),
   so holidays and approved leave do not show as absences.
8. An employee is tracked from the day the admin gives them a PIN.
9. Whoever knows the admin PIN and can open the screen is the admin; there is
   no extra role check.
10. History of every change and wrong try; Excel export of the month.
11. Absences are written when the day closes, without cron.
12. The admin area locks itself after 5 idle minutes (fixed).
13. A forgotten admin PIN is reset from the server by one command.
14. The admin PIN does not override branch limits: a branch-limited login
    manages its own branch's employees; the owner's login manages everyone.
15. A refusal carries a reason code and the numbers; the page words it in
    English and Bengali, because admin routes set no language.

## Left to the builder

File, class and route names within the shapes above; response field names; the
layout inside the sketches; the marker for admin-set marks; the icon; how the
time-of-day boxes are built without native pickers; whether the admin area is
one component or several; how far back the first catch-up of closing goes
(never before the earliest `tracked_from`); throttle numbers for the named
buckets; the exact wording, in English and Bengali.
