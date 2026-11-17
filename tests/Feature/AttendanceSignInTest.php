<?php

namespace Tests\Feature;

use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\Attendance;
use App\Models\AttendanceDay;
use App\Models\AttendanceEvent;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\Attendance\AttendanceDeviceService;
use App\Services\Attendance\AttendancePinService;
use App\Support\AttendanceClock;
use App\Support\AttendanceRules;
use Carbon\Carbon;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Support\Facades\DB;

/**
 * The shop floor: the rules, the clock, the PIN pad and the board.
 *
 * 2026-11-10 is a Tuesday; Monday is the weekly off day.
 */
class AttendanceSignInTest extends AttendanceTestCase
{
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
        $at    = fn(string $time) => $rules->windowState(Carbon::parse("2026-11-10 {$time}", 'Asia/Dhaka'));

        $this->assertSame(['before', 'open', 'open', 'after'], [$at('05:59:59'), $at('06:00:00'), $at('10:15:59'), $at('10:16:00')]);
    }

    public function test_the_clock_is_dhaka_whatever_the_app_timezone(): void
    {
        date_default_timezone_set('UTC');
        Carbon::setTestNow(Carbon::parse('2026-11-10 18:30:00', 'UTC'));

        $this->assertSame('2026-11-11 00:30:00', AttendanceClock::now()->format('Y-m-d H:i:s'));
    }

    // -------------------------------------------------- PINs, tries, locks

    /** One wrong try of $employee's PIN, as [reason, status, data] or null. */
    private function tryEmployee(User $employee, mixed $pin): ?array
    {
        return $this->refusal(fn() => $this->pins()->checkEmployee(
            $employee->id,
            $pin,
            $this->owner->id,
            AttendanceRules::load(),
            AttendanceClock::now()
        ));
    }

    private function tryAdmin(mixed $pin, ?int $accountId = null): ?array
    {
        return $this->refusal(fn() => $this->pins()->checkAdmin(
            $pin,
            $accountId ?? $this->owner->id,
            AttendanceRules::load(),
            AttendanceClock::now()
        ));
    }

    public function test_a_wrong_pin_says_how_many_tries_are_left_and_the_second_locks(): void
    {
        $this->at('2026-11-10 09:00:00');
        $try = fn(string $pin) => $this->tryEmployee($this->rima, $pin);

        $this->assertSame(['wrong_pin', 422, ['tries_left' => 1]], $try('0000'));
        $this->assertSame(['locked', 429, ['minutes_left' => 15]], $try('0000'));
        $this->assertSame(['locked', 429, ['minutes_left' => 15]], $try('4321'));     // right PIN, still locked
        $this->at('2026-11-10 09:15:00');
        $this->assertNull($try('4321'));                                               // lock over
        $this->assertSame(['wrong_pin', 422, ['tries_left' => 1]], $try('0000'));     // count restarted
    }

    public function test_tries_restart_on_a_new_day_and_one_lock_leaves_others_alone(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->assertSame(['wrong_pin', 422, ['tries_left' => 1]], $this->tryEmployee($this->rima, '0000'));

        // A new Dhaka date, so yesterday's single wrong try is forgotten.
        $this->at('2026-11-11 09:00:00');
        $this->assertSame(['wrong_pin', 422, ['tries_left' => 1]], $this->tryEmployee($this->rima, '0000'));
        $this->assertSame(['locked', 429, ['minutes_left' => 15]], $this->tryEmployee($this->rima, '0000'));

        // Rima's lock is hers alone: Sumi still signs in with 8765.
        $this->assertNull($this->tryEmployee($this->sumi, '8765'));
    }

    public function test_a_pin_is_compared_only_while_its_lock_row_is_held(): void
    {
        // "2 tries" has to hold against guesses sent in the same instant.
        // Each try therefore takes this PIN's row in attendance_locks inside a
        // transaction first, and only then reads the hash - so a second guess
        // waits for the first to be counted. sqlite cannot show the waiting,
        // but it can show the order the statements run in.
        $this->at('2026-11-10 09:00:00');

        $outside = DB::transactionLevel();
        $seen    = [];
        DB::listen(function ($query) use (&$seen) {
            $seen[] = ['sql' => $query->sql, 'level' => DB::transactionLevel()];
        });

        $this->assertSame(['wrong_pin', 422, ['tries_left' => 1]], $this->tryEmployee($this->rima, '0000'));

        $find = fn(callable $test) => collect($seen)->search(fn(array $query) => $test($query['sql']));

        $made    = $find(fn(string $sql) => str_starts_with($sql, 'insert') && str_contains($sql, 'attendance_locks'));
        $held    = $find(fn(string $sql) => str_starts_with($sql, 'select *') && str_contains($sql, 'attendance_locks'));
        $read    = $find(fn(string $sql) => str_contains($sql, 'pin_hash'));
        $counted = $find(fn(string $sql) => str_starts_with($sql, 'update') && str_contains($sql, 'attendance_locks'));
        $logged  = $find(fn(string $sql) => str_starts_with($sql, 'insert') && str_contains($sql, 'attendance_events'));

        foreach (['made' => $made, 'held' => $held, 'read' => $read, 'counted' => $counted, 'logged' => $logged] as $step => $position) {
            $this->assertIsInt($position, "the {$step} step never ran");
        }

        $this->assertSame([$made, $held, $read, $counted, $logged], collect([$made, $held, $read, $counted, $logged])->sort()->values()->all());

        // The row to queue behind is made before the transaction; it is held,
        // the hash is read and the try is counted inside it; and the history
        // row is written after it has committed, before anything is thrown.
        $this->assertSame($outside, $seen[$made]['level']);
        $this->assertSame([$outside + 1, $outside + 1, $outside + 1], [$seen[$held]['level'], $seen[$read]['level'], $seen[$counted]['level']]);
        $this->assertSame($outside, $seen[$logged]['level']);
    }

    public function test_a_correct_pin_wipes_the_count_and_leaves_no_row(): void
    {
        $this->at('2026-11-10 09:00:00');

        $this->assertSame(['wrong_pin', 422, ['tries_left' => 1]], $this->tryEmployee($this->rima, '0000'));
        $this->assertDatabaseCount('attendance_locks', 1);

        $this->assertNull($this->tryEmployee($this->rima, '4321'));
        $this->assertDatabaseCount('attendance_locks', 0);

        // So the next wrong PIN is the first of two again.
        $this->assertSame(['wrong_pin', 422, ['tries_left' => 1]], $this->tryEmployee($this->rima, '0000'));
    }

    public function test_a_try_during_a_lock_is_refused_without_reading_the_pin(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->tryEmployee($this->rima, '0000');
        $this->tryEmployee($this->rima, '0000');

        $hashReads = 0;
        DB::listen(function ($query) use (&$hashReads) {
            $hashReads += str_contains($query->sql, 'pin_hash') ? 1 : 0;
        });

        // Minutes are rounded up: 14 minutes and 1 second left reads 15.
        $this->at('2026-11-10 09:00:59');
        $this->assertSame(['locked', 429, ['minutes_left' => 15]], $this->tryEmployee($this->rima, '4321'));
        $this->at('2026-11-10 09:14:59');
        $this->assertSame(['locked', 429, ['minutes_left' => 1]], $this->tryEmployee($this->rima, '4321'));

        $this->assertSame(0, $hashReads, 'a locked PIN is not compared at all');
        $this->assertSame(2, (int) DB::table('attendance_locks')->value('failed_tries'), 'and a try during the lock is not counted');
    }

    public function test_the_default_admin_pin_works_until_it_is_changed(): void
    {
        $this->at('2026-11-10 09:00:00');

        $this->assertNull($this->tryAdmin('51920'));

        $this->pins()->changeAdminPin('246810');
        $this->assertSame(['admin_wrong_pin', 422, ['tries_left' => 1]], $this->tryAdmin('51920'));
        $this->assertNull($this->tryAdmin('246810'));

        $this->pins()->resetAdminPin();
        $this->assertNull($this->tryAdmin('51920'));
        $this->assertTrue($this->pins()->usingDefaultAdminPin());
    }

    public function test_typing_the_starting_pin_in_again_goes_back_to_it(): void
    {
        $this->at('2026-11-10 09:00:00');

        $this->pins()->changeAdminPin('246810');
        $this->assertFalse($this->pins()->usingDefaultAdminPin());

        // No stored row is what "still the starting PIN" means, so the page
        // goes on warning about it.
        $this->pins()->changeAdminPin('51920');
        $this->assertTrue($this->pins()->usingDefaultAdminPin());
        $this->assertDatabaseMissing('attendance_pins', ['user_id' => AttendancePinService::ADMIN_ROW]);
        $this->assertNull($this->tryAdmin('51920'));
        $this->assertSame(['admin_wrong_pin', 422, ['tries_left' => 1]], $this->tryAdmin('246810'));
    }

    public function test_the_admin_lock_belongs_to_one_account(): void
    {
        $this->at('2026-11-10 09:00:00');
        $manager = $this->user('Manager', EnumRole::MANAGER);

        $this->assertSame(['admin_wrong_pin', 422, ['tries_left' => 1]], $this->tryAdmin('11111'));
        $this->assertSame(['admin_locked', 429, ['minutes_left' => 15]], $this->tryAdmin('11111'));
        $this->assertSame(['admin_locked', 429, ['minutes_left' => 15]], $this->tryAdmin('51920'));

        // A cashier guessing on the till cannot lock the owner's own login out.
        $this->assertNull($this->tryAdmin('51920', $manager->id));
    }

    public function test_a_missing_admin_pin_is_refused_without_counting(): void
    {
        $this->at('2026-11-10 09:00:00');

        foreach ([null, '', []] as $pin) {
            $this->assertSame(['admin_pin_required', 422, []], $this->tryAdmin($pin));
        }

        $this->assertDatabaseCount('attendance_locks', 0);
    }

    public function test_a_pin_is_compared_exactly_as_typed(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->givePin($this->rima, '0420', '2026-11-10');

        $this->assertNull($this->tryEmployee($this->rima, '0420'));
        $this->assertSame(['wrong_pin', 422, ['tries_left' => 1]], $this->tryEmployee($this->rima, 420));

        $this->pins()->unlock(AttendancePinService::SCOPE_EMPLOYEE, $this->rima->id);
        $this->assertSame(['wrong_pin', 422, ['tries_left' => 1]], $this->tryEmployee($this->rima, '420'));
    }

    public function test_a_junk_pin_is_a_wrong_try_not_an_error(): void
    {
        $this->at('2026-11-10 09:00:00');

        foreach (['abcd', str_repeat('9', 200), ['1']] as $pin) {
            $refusal = $this->tryEmployee($this->rima, $pin);

            $this->assertNotNull($refusal);
            $this->assertContains($refusal[0], ['wrong_pin', 'locked']);
        }

        // Nothing was hashed and nothing was broken: her own PIN still works.
        $this->pins()->unlock(AttendancePinService::SCOPE_EMPLOYEE, $this->rima->id);
        $this->assertNull($this->tryEmployee($this->rima, '4321'));
    }

    public function test_pin_rules_for_setting_one(): void
    {
        $this->at('2026-11-10 09:00:00');
        $set = fn(mixed $pin) => $this->refusal(fn() => $this->pins()->setEmployeePin(
            $this->sumi->id,
            $pin,
            $this->owner->id,
            AttendanceRules::load(),
            AttendanceClock::now()
        ));

        $this->assertSame(['pin_format', 422, ['min' => 4, 'max' => 8]], $set('123'));
        $this->assertSame(['pin_format', 422, ['min' => 4, 'max' => 8]], $set('123456789'));
        $this->assertSame(['pin_matches_admin', 422, []], $set('51920'));
        $this->assertNull($set('5678'));

        $change = fn(mixed $pin) => $this->refusal(fn() => $this->pins()->changeAdminPin($pin));

        $this->assertSame(['pin_matches_employee', 422, []], $change('4321'));
        $this->assertSame(['pin_format', 422, ['min' => 4, 'max' => 8]], $change('12'));
    }

    public function test_no_event_carries_a_pin(): void
    {
        $this->at('2026-11-10 09:00:00');

        $this->tryEmployee($this->rima, '0000');
        $this->tryEmployee($this->rima, '0000');
        $this->tryAdmin('51920');
        $this->tryAdmin('11111');
        $this->tryAdmin('11111');
        $this->refusal(fn() => $this->pins()->setEmployeePin($this->sumi->id, '5678', $this->owner->id, AttendanceRules::load(), AttendanceClock::now()));

        $this->assertGreaterThan(0, AttendanceEvent::count());
        foreach (AttendanceEvent::all() as $event) {
            $row = json_encode($event->getAttributes());
            foreach (['4321', '0000', '51920', '8765', '5678', '11111'] as $secret) {
                $this->assertStringNotContainsString($secret, (string) $row);
            }
        }
    }

    // --------------------------------------------- the board and sign-in API

    private function tap(User $employee, mixed $pin)
    {
        return $this->postJson('/api/admin/attendance/sign-in', ['employee_id' => $employee->id, 'pin' => $pin]);
    }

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

    public function test_signing_in_twice_returns_the_first_record_without_checking_the_pin(): void
    {
        $this->at('2026-11-10 09:05:30');
        $this->signIn($this->owner);
        $this->tap($this->rima, '4321')->assertOk()->assertJsonPath('data.already', false);

        // A retry after a lost connection, hours later and with any PIN at
        // all, reads back the record that is already there.
        $this->at('2026-11-10 11:00:00');
        $this->tap($this->rima, '0000')
            ->assertOk()
            ->assertJsonPath('data.already', true)
            ->assertJsonPath('data.employee.time', '09:05:30');

        $this->assertDatabaseCount('attendance_locks', 0);
    }

    public function test_sign_in_is_refused_outside_the_window_and_on_days_off(): void
    {
        $this->signIn($this->owner);

        $this->at('2026-11-10 05:59:59');
        $this->tap($this->rima, '4321')->assertStatus(409)
            ->assertJsonPath('reason', 'not_open_yet')->assertJsonPath('data.opens_at', '06:00');

        $this->at('2026-11-10 10:16:00');
        $this->tap($this->rima, '4321')->assertStatus(409)
            ->assertJsonPath('reason', 'closed_for_today')->assertJsonPath('data.last_time', '10:15');

        $this->at('2026-11-16 09:00:00');                      // Monday
        $this->tap($this->rima, '4321')->assertStatus(409)
            ->assertJsonPath('reason', 'off_day')->assertJsonPath('data.weekday', 1);

        $this->days()->setSpecialDay('2026-11-17', AttendanceDay::CLOSED, 'Eid', $this->owner->id, AttendanceRules::load(), AttendanceClock::now());
        $this->at('2026-11-17 09:00:00');
        $this->tap($this->rima, '4321')->assertStatus(409)
            ->assertJsonPath('reason', 'closed_day')->assertJsonPath('data.note', 'Eid');

        // A Monday the shop opens all the same.
        $this->days()->setSpecialDay('2026-11-23', AttendanceDay::WORKING, 'Stock take', $this->owner->id, AttendanceRules::load(), AttendanceClock::now());
        $this->at('2026-11-23 09:00:00');
        $this->tap($this->rima, '4321')->assertOk()->assertJsonPath('data.employee.state', 'present');
    }

    public function test_utc_morning_is_dhaka_morning(): void
    {
        date_default_timezone_set('UTC');
        $this->signIn($this->owner);

        Carbon::setTestNow(Carbon::parse('2026-11-10 04:10:00', 'UTC'));
        $this->tap($this->rima, '4321')->assertOk()->assertJsonPath('data.employee.time', '10:10:00');

        // 18:30 UTC is already tomorrow in Dhaka.
        Carbon::setTestNow(Carbon::parse('2026-11-10 18:30:00', 'UTC'));
        $this->getJson('/api/admin/attendance/board')->assertOk()->assertJsonPath('data.date', '2026-11-11');
    }

    public function test_wrong_pins_over_http_count_and_lock(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);

        $this->tap($this->rima, '0000')->assertStatus(422)
            ->assertJsonPath('reason', 'wrong_pin')->assertJsonPath('data.tries_left', 1);
        $this->tap($this->rima, '0000')->assertStatus(429)
            ->assertJsonPath('reason', 'locked')->assertJsonPath('data.minutes_left', 15);
        $this->tap($this->rima, '4321')->assertStatus(429)->assertJsonPath('reason', 'locked');

        $this->assertDatabaseCount('cash_pin_failures', 0);
    }

    public function test_an_admin_mark_of_absent_or_leave_blocks_sign_in(): void
    {
        $this->at('2026-11-10 09:00:00');
        Attendance::create([
            'user_id' => $this->rima->id, 'date' => '2026-11-10', 'status' => Attendance::LEAVE,
            'source' => Attendance::SOURCE_ADMIN, 'recorded_by' => $this->owner->id,
            'recorded_at' => '2026-11-10 08:00:00', 'note' => 'Approved leave',
        ]);
        $this->signIn($this->owner);

        $this->tap($this->rima, '4321')->assertStatus(409)
            ->assertJsonPath('reason', 'marked_by_admin')->assertJsonPath('data.state', 'leave');
    }

    public function test_an_employee_without_a_pin_inactive_or_from_another_branch_is_not_found(): void
    {
        $ramc  = $this->outlet('RAMC');
        $prime = $this->outlet('Prime');
        $jamal = $this->user('Jamal', EnumRole::STUFF);               // no PIN
        $nadia = $this->user('Nadia', EnumRole::STUFF, [$prime]);
        $this->givePin($nadia, '2468', '2026-11-10');
        $this->rima->outlets()->sync([$ramc->id]);
        $this->sumi->update(['status' => Status::INACTIVE]);
        $ramcManager = $this->user('RAMC manager', EnumRole::MANAGER, [$ramc]);

        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);
        $this->tap($jamal, '4321')->assertStatus(404)->assertJsonPath('reason', 'employee_not_found');
        $this->tap($this->sumi, '8765')->assertStatus(404)->assertJsonPath('reason', 'employee_not_found');
        // The owner's own account is never an attendance employee.
        $this->tap($this->owner, '4321')->assertStatus(404)->assertJsonPath('reason', 'employee_not_found');

        $this->signIn($ramcManager);
        $this->tap($nadia, '2468')->assertStatus(404)->assertJsonPath('reason', 'employee_not_found');
    }

    public function test_the_board_lists_the_accounts_tracked_employees_and_no_secrets(): void
    {
        $ramc  = $this->outlet('RAMC');
        $prime = $this->outlet('Prime');
        $this->rima->outlets()->sync([$ramc->id]);
        $this->sumi->outlets()->sync([$ramc->id]);
        $nadia = $this->user('Nadia', EnumRole::STUFF, [$prime]);
        $this->givePin($nadia, '2468', '2026-11-10');
        $primeManager = $this->user('Prime manager', EnumRole::MANAGER, [$prime]);

        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);
        $board = $this->getJson('/api/admin/attendance/board')->assertOk();

        $this->assertSame(['Nadia', 'Rima', 'Sumi'], array_column($board->json('data.employees'), 'name'));
        $this->assertSame('waiting', $board->json('data.employees.0.state'));
        $this->assertSame('working', $board->json('data.day.kind'));
        $this->assertSame('open', $board->json('data.window.state'));
        $this->assertStringNotContainsString('pin_hash', $board->getContent());
        $this->assertStringNotContainsString('4321', $board->getContent());

        $this->signIn($primeManager);
        $board = $this->getJson('/api/admin/attendance/board')->assertOk();
        $this->assertSame(['Nadia'], array_column($board->json('data.employees'), 'name'));
    }

    public function test_a_refused_sign_in_does_not_use_up_the_device_cookies_renewal(): void
    {
        // Found by the independent review. The device row used to be stamped
        // "cookie issued today" before the checks ran; a refusal carries no
        // cookie back, so the browser kept its old one while the row said it
        // had been renewed - and one wrong PIN a month meant a till in daily
        // use was never renewed and lost its approval after 400 days.
        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);

        $approve = $this->adminPost('admin/device', ['name' => 'Till'])->assertOk();
        $cookie  = collect($approve->headers->getCookies())
            ->first(fn($cookie) => $cookie->getName() === AttendanceDeviceService::COOKIE);
        $this->withCredentials()->withUnencryptedCookie(AttendanceDeviceService::COOKIE, (string) $cookie->getValue());

        $issued = fn() => DB::table('attendance_devices')->value('cookie_issued_at');
        $sent   = fn($response) => collect($response->headers->getCookies())
            ->contains(fn($one) => $one->getName() === AttendanceDeviceService::COOKIE);
        DB::table('attendance_devices')->update(['cookie_issued_at' => '2026-09-01 09:00:00', 'last_used_at' => null]);

        $refused = $this->tap($this->rima, '0000')->assertStatus(422);
        $this->assertFalse($sent($refused));
        $this->assertSame('2026-09-01 09:00:00', $issued(), 'a refusal must not count as a renewal');
        $this->assertNull(DB::table('attendance_devices')->value('last_used_at'), 'nor as a use of the device');

        // The sign-in that goes through renews it, and hands the cookie back.
        $accepted = $this->tap($this->rima, '4321')->assertOk();
        $this->assertTrue($sent($accepted));
        $this->assertSame('2026-11-10 09:00:00', $issued());
        $this->assertSame('2026-11-10 09:00:00', DB::table('attendance_devices')->value('last_used_at'));
    }

    public function test_with_devices_only_an_unapproved_browser_is_refused(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);
        Settings::group(AttendanceRules::GROUP)->set(['devices_only' => '1']);

        $this->tap($this->rima, '4321')->assertStatus(403)->assertJsonPath('reason', 'device_not_approved');

        $approve = $this->adminPost('admin/device', ['name' => 'Till'])->assertOk();
        $cookie  = collect($approve->headers->getCookies())
            ->first(fn($cookie) => $cookie->getName() === AttendanceDeviceService::COOKIE);
        $this->assertNotNull($cookie);

        $this->withCredentials()->withUnencryptedCookie(AttendanceDeviceService::COOKIE, (string) $cookie->getValue());
        $this->tap($this->rima, '4321')->assertOk()->assertJsonPath('data.employee.state', 'present');

        $deviceId = $approve->json('data.devices.0.id');
        $this->adminPost('admin/device/remove', ['device_id' => $deviceId])->assertOk();

        $this->tap($this->sumi, '8765')->assertStatus(403)->assertJsonPath('reason', 'device_not_approved');
    }

    public function test_with_devices_only_off_the_cookie_is_ignored(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);

        $this->tap($this->rima, '4321')->assertOk();

        $this->withCredentials()->withUnencryptedCookie(AttendanceDeviceService::COOKIE, '9.nonsense');
        $this->tap($this->sumi, '8765')->assertOk();
    }

    public function test_a_sign_in_leaves_the_public_cache_alone(): void
    {
        ProductCategory::create(['name' => 'Skin Care', 'slug' => 'skin-care', 'status' => Status::ACTIVE]);
        $catalogue = fn() => $this->getJson('/api/frontend/product-category?paginate=0&status=5');

        $catalogue()->assertOk()->assertHeader('X-Cache', 'MISS');
        $catalogue()->assertOk()->assertHeader('X-Cache', 'HIT');

        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);
        $this->tap($this->rima, '4321')->assertOk();

        $catalogue()->assertOk()->assertHeader('X-Cache', 'HIT');
    }

    public function test_missing_fields_are_a_validation_error(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);

        $this->postJson('/api/admin/attendance/sign-in', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['employee_id', 'pin']);
    }
}
