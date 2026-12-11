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
 * The shop floor: the rules, the clock, the Shift in tap, late fines and the board.
 *
 * 2026-11-10 is a Tuesday; Monday is the weekly off day.
 */
class AttendanceSignInTest extends AttendanceTestCase
{
    public function test_the_rules_start_with_the_owners_defaults(): void
    {
        $rules = AttendanceRules::load();

        $this->assertSame([1], $rules->offDays);
        $this->assertSame(['06:00', '10:15', '12:30', 2, 15, false, 2], [$rules->opensAt, $rules->lastTime, $rules->closesAt, $rules->maxTries, $rules->lockMinutes, $rules->devicesOnly, $rules->finePerMinute]);
        $this->assertTrue($rules->isOffDay('2026-11-09'));   // Monday
        $this->assertFalse($rules->isOffDay('2026-11-10'));
    }

    public function test_the_window_includes_the_whole_last_minute(): void
    {
        $rules = AttendanceRules::load();
        $at    = fn(string $time) => $rules->windowState(Carbon::parse("2026-11-10 {$time}", 'Asia/Dhaka'));

        $this->assertSame(
            ['before', 'open', 'open', 'late', 'late', 'after'],
            [$at('05:59:59'), $at('06:00:00'), $at('10:15:59'), $at('10:16:00'), $at('12:30:59'), $at('12:31:00')]
        );
        // An own last time later than 12:30 is never closed before it.
        $this->assertSame('open', $rules->windowState(Carbon::parse('2026-11-10 13:00:00', 'Asia/Dhaka'), '14:00'));
        $this->assertSame('after', $rules->windowState(Carbon::parse('2026-11-10 14:01:00', 'Asia/Dhaka'), '14:00'));
    }

    public function test_the_clock_is_dhaka_whatever_the_app_timezone(): void
    {
        date_default_timezone_set('UTC');
        Carbon::setTestNow(Carbon::parse('2026-11-10 18:30:00', 'UTC'));

        $this->assertSame('2026-11-11 00:30:00', AttendanceClock::now()->format('Y-m-d H:i:s'));
    }

    // -------------------------------------------------- PINs, tries, locks

    private function tryAdmin(mixed $pin, ?int $accountId = null): ?array
    {
        return $this->refusal(fn() => $this->pins()->checkAdmin(
            $pin,
            $accountId ?? $this->owner->id,
            AttendanceRules::load(),
            AttendanceClock::now()
        ));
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

    public function test_admin_pin_rules(): void
    {
        $change = fn(mixed $pin) => $this->refusal(fn() => $this->pins()->changeAdminPin($pin));

        $this->assertSame(['pin_format', 422, ['min' => 4, 'max' => 8]], $change('12'));
        $this->assertSame(['pin_format', 422, ['min' => 4, 'max' => 8]], $change('123456789'));
        // An old employee PIN no longer matters.
        $this->assertNull($change('4321'));
    }

    public function test_no_event_carries_a_pin(): void
    {
        $this->at('2026-11-10 09:00:00');

        $this->tryAdmin('51920');
        $this->tryAdmin('11111');
        $this->tryAdmin('11111');

        $this->assertGreaterThan(0, AttendanceEvent::count());
        foreach (AttendanceEvent::all() as $event) {
            $row = json_encode($event->getAttributes());
            foreach (['4321', '0000', '51920', '8765', '5678', '11111'] as $secret) {
                $this->assertStringNotContainsString($secret, (string) $row);
            }
        }
    }

    // --------------------------------------------- the board and sign-in API

    /** Shift in: a tap on the employee's row, no PIN since 2026-12-03. */
    private function tap(User $employee)
    {
        return $this->postJson('/api/admin/attendance/sign-in', ['employee_id' => $employee->id]);
    }

    public function test_a_tap_marks_the_employee_present_with_the_dhaka_time(): void
    {
        $this->at('2026-11-10 09:05:30');
        $this->signIn($this->owner);

        $this->postJson('/api/admin/attendance/sign-in', ['employee_id' => $this->rima->id])
            ->assertOk()->assertJsonPath('data.already', false)
            ->assertJsonPath('data.employee.state', 'present')->assertJsonPath('data.employee.time', '09:05:30');

        $this->assertDatabaseHas('attendances', ['user_id' => $this->rima->id, 'date' => '2026-11-10', 'signed_in_time' => '09:05:30',
            'status' => Attendance::PRESENT, 'source' => Attendance::SOURCE_PIN, 'recorded_by' => $this->owner->id]);
        $this->assertDatabaseHas('attendance_events', ['action' => 'sign_in', 'employee_id' => $this->rima->id]);
    }

    public function test_shifting_in_twice_returns_the_first_record(): void
    {
        $this->at('2026-11-10 09:05:30');
        $this->signIn($this->owner);
        $this->tap($this->rima)->assertOk()->assertJsonPath('data.already', false);

        // A retry after a lost connection, hours later (when it would be
        // late), reads back the record that is already there, with no fine.
        $this->at('2026-11-10 11:00:00');
        $this->tap($this->rima)
            ->assertOk()
            ->assertJsonPath('data.already', true)
            ->assertJsonPath('data.employee.time', '09:05:30')
            ->assertJsonPath('data.employee.fine', null);
    }

    public function test_sign_in_is_refused_outside_the_window_and_on_days_off(): void
    {
        $this->signIn($this->owner);

        $this->at('2026-11-10 05:59:59');
        $this->tap($this->rima)->assertStatus(409)
            ->assertJsonPath('reason', 'not_open_yet')->assertJsonPath('data.opens_at', '06:00');

        $this->at('2026-11-16 09:00:00');                      // Monday
        $this->tap($this->rima)->assertStatus(409)
            ->assertJsonPath('reason', 'off_day')->assertJsonPath('data.weekday', 1);

        $this->days()->setSpecialDay('2026-11-17', AttendanceDay::CLOSED, 'Eid', $this->owner->id, AttendanceRules::load(), AttendanceClock::now());
        $this->at('2026-11-17 09:00:00');
        $this->tap($this->rima)->assertStatus(409)
            ->assertJsonPath('reason', 'closed_day')->assertJsonPath('data.note', 'Eid');

        // A Monday the shop opens all the same.
        $this->days()->setSpecialDay('2026-11-23', AttendanceDay::WORKING, 'Stock take', $this->owner->id, AttendanceRules::load(), AttendanceClock::now());
        $this->at('2026-11-23 09:00:00');
        $this->tap($this->rima)->assertOk()->assertJsonPath('data.employee.state', 'present');
    }

    public function test_after_the_last_time_a_shift_in_is_late_and_fined_per_minute(): void
    {
        $this->signIn($this->owner);

        // 10:15:59 is still on time: the last minute counts whole.
        $this->at('2026-11-10 10:15:59');
        $this->tap($this->rima)->assertOk()
            ->assertJsonPath('data.employee.late_minutes', null)->assertJsonPath('data.employee.fine', null);

        // 10:16 is one minute late: 2 taka.
        $this->at('2026-11-10 10:16:00');
        $this->tap($this->sumi)->assertOk()
            ->assertJsonPath('data.employee.state', 'present')
            ->assertJsonPath('data.employee.late_minutes', 1)
            ->assertJsonPath('data.employee.fine', 2);

        // The whole 12:30 minute is still a (late) shift-in...
        $this->at('2026-11-11 12:30:30');
        $this->tap($this->rima)->assertOk()
            ->assertJsonPath('data.employee.late_minutes', 135)
            ->assertJsonPath('data.employee.fine', 270);
        $this->assertDatabaseHas('attendances', ['user_id' => $this->rima->id, 'date' => '2026-11-11', 'late_minutes' => 135, 'fine' => 270]);

        // ...12:31 is closed, and she is Absent.
        $this->at('2026-11-11 12:31:00');
        $this->tap($this->sumi)->assertStatus(409)
            ->assertJsonPath('reason', 'closed_for_today')->assertJsonPath('data.last_time', '12:30');
        $this->assertDatabaseHas('attendances', ['user_id' => $this->sumi->id, 'date' => '2026-11-11', 'status' => Attendance::ABSENT]);
        $this->assertDatabaseHas('attendance_events', ['action' => 'sign_in', 'employee_id' => $this->sumi->id]);
        $this->assertSame(['time' => '10:16:00', 'late_minutes' => 1, 'fine' => 2],
            AttendanceEvent::where('action', 'sign_in')->where('employee_id', $this->sumi->id)->first()->details);
    }

    public function test_the_fine_uses_the_employees_own_time_and_the_rate_in_force(): void
    {
        $this->signIn($this->owner);
        \App\Models\AttendancePin::where('user_id', $this->sumi->id)->update(['last_time' => '11:00']);
        $this->at('2026-11-10 09:00:00');
        $this->adminPost('admin/settings', [
            'off_days' => [1], 'opens_at' => '06:00', 'last_time' => '10:15',
            'max_tries' => 2, 'lock_minutes' => 15, 'devices_only' => false, 'fine_per_minute' => 5,
        ])->assertOk()->assertJsonPath('data.settings.fine_per_minute', 5);

        $this->at('2026-11-10 11:10:00');
        $this->tap($this->sumi)->assertOk()->assertJsonPath('data.employee.late_minutes', 10)->assertJsonPath('data.employee.fine', 50);
        $this->tap($this->rima)->assertOk()->assertJsonPath('data.employee.late_minutes', 55)->assertJsonPath('data.employee.fine', 275);

        // A rate of 0 still records the late minutes, with no fine.
        $this->adminPost('admin/settings', [
            'off_days' => [1], 'opens_at' => '06:00', 'last_time' => '10:15',
            'max_tries' => 2, 'lock_minutes' => 15, 'devices_only' => false, 'fine_per_minute' => 0,
        ])->assertOk();
        $this->at('2026-11-11 10:20:00');
        $this->tap($this->rima)->assertOk()->assertJsonPath('data.employee.late_minutes', 5)->assertJsonPath('data.employee.fine', 0);
    }

    public function test_utc_morning_is_dhaka_morning(): void
    {
        date_default_timezone_set('UTC');
        $this->signIn($this->owner);

        Carbon::setTestNow(Carbon::parse('2026-11-10 04:10:00', 'UTC'));
        $this->tap($this->rima)->assertOk()->assertJsonPath('data.employee.time', '10:10:00');

        // 18:30 UTC is already tomorrow in Dhaka.
        Carbon::setTestNow(Carbon::parse('2026-11-10 18:30:00', 'UTC'));
        $this->getJson('/api/admin/attendance/board')->assertOk()->assertJsonPath('data.date', '2026-11-11');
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

        $this->tap($this->rima)->assertStatus(409)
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
        $this->tap($jamal)->assertStatus(404)->assertJsonPath('reason', 'employee_not_found');
        $this->tap($this->sumi)->assertStatus(404)->assertJsonPath('reason', 'employee_not_found');
        // The owner's own account is never an attendance employee.
        $this->tap($this->owner)->assertStatus(404)->assertJsonPath('reason', 'employee_not_found');

        $this->signIn($ramcManager);
        $this->tap($nadia)->assertStatus(404)->assertJsonPath('reason', 'employee_not_found');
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

        $this->at('2026-11-10 05:00:00');
        $refused = $this->tap($this->rima)->assertStatus(409);
        $this->assertFalse($sent($refused));
        $this->assertSame('2026-09-01 09:00:00', $issued(), 'a refusal must not count as a renewal');
        $this->assertNull(DB::table('attendance_devices')->value('last_used_at'), 'nor as a use of the device');

        // The sign-in that goes through renews it, and hands the cookie back.
        $this->at('2026-11-10 09:00:00');
        $accepted = $this->tap($this->rima)->assertOk();
        $this->assertTrue($sent($accepted));
        $this->assertSame('2026-11-10 09:00:00', $issued());
        $this->assertSame('2026-11-10 09:00:00', DB::table('attendance_devices')->value('last_used_at'));
    }

    public function test_with_devices_only_an_unapproved_browser_is_refused(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);
        Settings::group(AttendanceRules::GROUP)->set(['devices_only' => '1']);

        $this->tap($this->rima)->assertStatus(403)->assertJsonPath('reason', 'device_not_approved');

        $approve = $this->adminPost('admin/device', ['name' => 'Till'])->assertOk();
        $cookie  = collect($approve->headers->getCookies())
            ->first(fn($cookie) => $cookie->getName() === AttendanceDeviceService::COOKIE);
        $this->assertNotNull($cookie);

        $this->withCredentials()->withUnencryptedCookie(AttendanceDeviceService::COOKIE, (string) $cookie->getValue());
        $this->tap($this->rima)->assertOk()->assertJsonPath('data.employee.state', 'present');

        $deviceId = $approve->json('data.devices.0.id');
        $this->adminPost('admin/device/remove', ['device_id' => $deviceId])->assertOk();

        $this->tap($this->sumi)->assertStatus(403)->assertJsonPath('reason', 'device_not_approved');
    }

    public function test_with_devices_only_off_the_cookie_is_ignored(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);

        $this->tap($this->rima)->assertOk();

        $this->withCredentials()->withUnencryptedCookie(AttendanceDeviceService::COOKIE, '9.nonsense');
        $this->tap($this->sumi)->assertOk();
    }

    public function test_a_sign_in_leaves_the_public_cache_alone(): void
    {
        ProductCategory::create(['name' => 'Skin Care', 'slug' => 'skin-care', 'status' => Status::ACTIVE]);
        $catalogue = fn() => $this->getJson('/api/frontend/product-category?paginate=0&status=5');

        $catalogue()->assertOk()->assertHeader('X-Cache', 'MISS');
        $catalogue()->assertOk()->assertHeader('X-Cache', 'HIT');

        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);
        $this->tap($this->rima)->assertOk();

        $catalogue()->assertOk()->assertHeader('X-Cache', 'HIT');
    }

    public function test_missing_fields_are_a_validation_error(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);

        $this->postJson('/api/admin/attendance/sign-in', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['employee_id'])
            ->assertJsonMissingValidationErrors(['pin']);
    }
}
