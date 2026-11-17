<?php

namespace Tests\Feature;

use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\Attendance;
use App\Models\AttendanceDay;
use App\Models\AttendanceEvent;
use App\Models\AttendancePin;
use App\Models\User;
use App\Services\Attendance\AttendancePinService;
use App\Support\AttendanceClock;
use App\Support\AttendanceRules;
use Dipokhalder\Settings\Facades\Settings;

/**
 * Closing the days, and everything behind the admin PIN: the month sheet,
 * corrections, employee PINs, the rules, special days and the history.
 *
 * 2026-11-10 is a Tuesday; 11-09 and 11-16 are Mondays, the weekly off day.
 */
class AttendanceAdminTest extends AttendanceTestCase
{
    private function rules(): AttendanceRules
    {
        return AttendanceRules::load();
    }

    private function close(): void
    {
        $this->days()->closeDue($this->rules(), AttendanceClock::now());
    }

    // ------------------------------------------------- day kinds and closing

    public function test_after_the_last_time_unsigned_employees_are_absent(): void
    {
        $this->at('2026-11-10 10:16:00');

        $this->days()->closeDue(AttendanceRules::load(), AttendanceClock::now());

        $this->assertDatabaseHas('attendances', ['user_id' => $this->rima->id, 'date' => '2026-11-10', 'status' => Attendance::ABSENT, 'source' => Attendance::SOURCE_AUTO]);
        $this->assertDatabaseHas('attendance_days', ['date' => '2026-11-10', 'kind' => AttendanceDay::WORKING]);
    }

    public function test_nothing_closes_before_the_last_time(): void
    {
        $this->at('2026-11-10 10:15:59');

        $this->close();

        $this->assertDatabaseCount('attendances', 0);
    }

    public function test_closing_catches_up_missed_days_and_skips_the_off_day(): void
    {
        $this->at('2026-11-17 12:00:00');

        $this->close();

        foreach (['2026-11-10', '2026-11-11', '2026-11-12', '2026-11-13', '2026-11-14', '2026-11-15', '2026-11-17'] as $date) {
            $this->assertDatabaseHas('attendances', ['user_id' => $this->rima->id, 'date' => $date, 'status' => Attendance::ABSENT]);
        }

        // Monday carries no attendance and no absence.
        $this->assertDatabaseMissing('attendances', ['user_id' => $this->rima->id, 'date' => '2026-11-16']);
        $this->assertDatabaseHas('attendance_days', ['date' => '2026-11-16', 'kind' => AttendanceDay::OFF]);
    }

    public function test_closing_twice_writes_nothing_new(): void
    {
        $this->at('2026-11-17 12:00:00');
        $this->close();

        $before = [Attendance::count(), AttendanceDay::count()];
        $this->close();

        $this->assertSame($before, [Attendance::count(), AttendanceDay::count()]);
    }

    public function test_closing_keeps_signed_in_and_admin_marked_rows(): void
    {
        $this->at('2026-11-10 09:00:00');

        Attendance::create([
            'user_id' => $this->rima->id, 'date' => '2026-11-10', 'status' => Attendance::PRESENT,
            'signed_in_time' => '09:00:00', 'source' => Attendance::SOURCE_PIN,
            'recorded_by' => $this->owner->id, 'recorded_at' => '2026-11-10 09:00:00',
        ]);
        Attendance::create([
            'user_id' => $this->sumi->id, 'date' => '2026-11-10', 'status' => Attendance::LEAVE,
            'source' => Attendance::SOURCE_ADMIN, 'recorded_by' => $this->owner->id,
            'recorded_at' => '2026-11-10 09:00:00', 'note' => 'Approved leave',
        ]);

        $this->at('2026-11-10 10:16:00');
        $this->close();

        $this->assertDatabaseHas('attendances', ['user_id' => $this->rima->id, 'date' => '2026-11-10', 'status' => Attendance::PRESENT, 'signed_in_time' => '09:00:00', 'source' => Attendance::SOURCE_PIN]);
        $this->assertDatabaseHas('attendances', ['user_id' => $this->sumi->id, 'date' => '2026-11-10', 'status' => Attendance::LEAVE, 'source' => Attendance::SOURCE_ADMIN, 'note' => 'Approved leave']);
        $this->assertSame(2, Attendance::count());
    }

    public function test_a_pin_given_after_the_last_time_is_tracked_from_tomorrow(): void
    {
        $this->at('2026-11-10 11:00:00');
        $jamal = $this->user('Jamal', EnumRole::STUFF);

        $this->pins()->setEmployeePin($jamal->id, '7777', $this->owner->id, $this->rules(), AttendanceClock::now());

        $this->assertDatabaseHas('attendance_pins', ['user_id' => $jamal->id, 'tracked_from' => '2026-11-11']);

        $this->close();

        $this->assertDatabaseMissing('attendances', ['user_id' => $jamal->id, 'date' => '2026-11-10']);
        $this->assertDatabaseHas('attendances', ['user_id' => $this->rima->id, 'date' => '2026-11-10']);
    }

    public function test_a_long_gap_is_caught_up_in_one_call(): void
    {
        // Nobody opens Attendance for six weeks: 10 Nov - 20 Dec is 41 dates,
        // five of them Mondays.
        $this->at('2026-12-20 12:00:00');

        $this->close();

        $this->assertSame(41, AttendanceDay::count());
        $this->assertSame(36, Attendance::where('user_id', $this->rima->id)->count());
    }

    public function test_only_active_employees_get_absences(): void
    {
        $this->sumi->update(['status' => Status::INACTIVE]);
        $this->at('2026-11-10 10:16:00');

        $this->close();

        $this->assertDatabaseHas('attendances', ['user_id' => $this->rima->id, 'date' => '2026-11-10']);
        $this->assertDatabaseMissing('attendances', ['user_id' => $this->sumi->id]);
    }

    public function test_marking_a_past_working_day_closed_removes_only_automatic_absences(): void
    {
        $this->at('2026-11-11 09:00:00');
        $this->close();

        // Sumi's absence on the 10th was the admin's own word, not the website's.
        Attendance::where('user_id', $this->sumi->id)->where('date', '2026-11-10')
            ->update(['source' => Attendance::SOURCE_ADMIN, 'recorded_by' => $this->owner->id]);

        $this->days()->setSpecialDay('2026-11-10', AttendanceDay::CLOSED, 'Eid', $this->owner->id, $this->rules(), AttendanceClock::now());

        $this->assertDatabaseMissing('attendances', ['user_id' => $this->rima->id, 'date' => '2026-11-10']);
        $this->assertDatabaseHas('attendances', ['user_id' => $this->sumi->id, 'date' => '2026-11-10', 'source' => Attendance::SOURCE_ADMIN]);
    }

    public function test_marking_a_past_off_day_working_gives_absences(): void
    {
        $this->at('2026-11-17 12:00:00');
        $this->close();
        $this->assertDatabaseMissing('attendances', ['user_id' => $this->rima->id, 'date' => '2026-11-16']);

        $this->days()->setSpecialDay('2026-11-16', AttendanceDay::WORKING, 'Stock take', $this->owner->id, $this->rules(), AttendanceClock::now());

        $this->assertDatabaseHas('attendances', ['user_id' => $this->rima->id, 'date' => '2026-11-16', 'status' => Attendance::ABSENT, 'source' => Attendance::SOURCE_AUTO]);
        $this->assertDatabaseHas('attendance_days', ['date' => '2026-11-16', 'kind' => AttendanceDay::WORKING, 'by_admin' => true]);
    }

    public function test_a_later_last_time_reopens_today(): void
    {
        $this->at('2026-11-10 10:16:00');
        $this->close();
        $this->assertDatabaseHas('attendances', ['user_id' => $this->rima->id, 'date' => '2026-11-10', 'source' => Attendance::SOURCE_AUTO]);

        $later = new AttendanceRules([1], '06:00', '11:00', 2, 15, false);
        $this->at('2026-11-10 10:30:00');

        $this->days()->reopenToday($later, AttendanceClock::now());

        $this->assertDatabaseCount('attendances', 0);
        $this->assertDatabaseMissing('attendance_days', ['date' => '2026-11-10']);
    }

    public function test_removing_a_special_day_falls_back_to_the_weekly_rule(): void
    {
        $this->at('2026-11-10 09:00:00');
        $rules = $this->rules();

        $this->days()->setSpecialDay('2026-11-16', AttendanceDay::WORKING, 'Stock take', $this->owner->id, $rules, AttendanceClock::now());
        $this->assertSame('working', AttendanceDay::KINDS[$this->days()->liveKind('2026-11-16', $rules)['kind']]);

        $this->days()->setSpecialDay('2026-11-16', null, null, $this->owner->id, $rules, AttendanceClock::now());

        $this->assertSame('off', AttendanceDay::KINDS[$this->days()->liveKind('2026-11-16', $rules)['kind']]);
        $this->assertDatabaseMissing('attendance_days', ['date' => '2026-11-16']);
    }

    // ------------------------------------------------------- the admin area

    /** Two branches, with Rima and Sumi at RAMC and Nadia at Prime. */
    private function twoBranches(): array
    {
        $ramc  = $this->outlet('RAMC');
        $prime = $this->outlet('Prime');
        $this->rima->outlets()->sync([$ramc->id]);
        $this->sumi->outlets()->sync([$ramc->id]);
        $nadia = $this->user('Nadia', EnumRole::STUFF, [$prime]);
        $this->givePin($nadia, '2468', '2026-11-10');

        return [$ramc, $prime, $nadia, $this->user('RAMC manager', EnumRole::MANAGER, [$ramc])];
    }

    private function signInRequest(User $employee, string $pin)
    {
        return $this->postJson('/api/admin/attendance/sign-in', ['employee_id' => $employee->id, 'pin' => $pin]);
    }

    private function settingsBody(array $overrides = []): array
    {
        return array_merge([
            'off_days'     => [1],
            'opens_at'     => '06:00',
            'last_time'    => '10:15',
            'max_tries'    => 2,
            'lock_minutes' => 15,
            'devices_only' => false,
        ], $overrides);
    }

    public function test_the_default_pin_opens_the_admin_area(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);

        $this->adminPost('admin/open')->assertOk()
            ->assertJsonPath('data.default_pin', true)->assertJsonPath('data.settings.last_time', '10:15')
            ->assertJsonPath('data.settings.off_days', [1])->assertJsonPath('data.wrong_tries.count', 0);

        $this->assertDatabaseHas('attendance_events', ['action' => 'admin_opened', 'actor_id' => $this->owner->id]);
    }

    public function test_a_wrong_admin_pin_counts_locks_and_does_no_work(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);
        $mark = ['employee_id' => $this->rima->id, 'date' => '2026-11-10', 'status' => 'present'];

        $this->adminPost('admin/mark', $mark, '11111')->assertStatus(422)
            ->assertJsonPath('reason', 'admin_wrong_pin')->assertJsonPath('data.tries_left', 1);
        $this->assertDatabaseCount('attendances', 0);

        // Past the last time, so closing would be due - a refused PIN must not
        // do even that.
        $this->at('2026-11-10 10:20:00');
        $this->adminPost('admin/mark', $mark, '11111')->assertStatus(429)->assertJsonPath('reason', 'admin_locked');
        $this->assertDatabaseCount('attendance_days', 0);
        $this->assertDatabaseCount('attendances', 0);

        $this->adminPost('admin/mark', $mark)->assertStatus(429)->assertJsonPath('reason', 'admin_locked');

        $this->at('2026-11-10 10:35:00');
        $this->adminPost('admin/open')->assertOk()->assertJsonPath('data.wrong_tries.count', 2);
    }

    public function test_a_request_without_a_pin_is_refused_before_validation(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);

        $this->adminPost('admin/settings', [], null)->assertStatus(422)
            ->assertJsonPath('reason', 'admin_pin_required');

        $this->assertDatabaseCount('attendance_locks', 0);
    }

    public function test_changing_the_admin_pin_over_http(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);

        $this->adminPost('admin/pin', ['new_pin' => '246810'])->assertOk()->assertJsonPath('data.changed', true);
        $this->adminPost('admin/open')->assertStatus(422)->assertJsonPath('reason', 'admin_wrong_pin');
        $this->adminPost('admin/open', [], '246810')->assertOk()->assertJsonPath('data.default_pin', false);
        $this->adminPost('admin/pin', ['new_pin' => '12'], '246810')->assertStatus(422)->assertJsonPath('reason', 'pin_format');

        $this->assertDatabaseHas('attendance_events', ['action' => 'admin_pin_changed', 'actor_id' => $this->owner->id]);
    }

    // ------------------------------------- an employee's own last time
    // The owner's request of 2026-11-13: beside the PIN, a last sign-in time
    // for that one employee, after which they cannot sign in.

    private function boardRow(User $employee): array
    {
        return collect($this->getJson('/api/admin/attendance/board')->assertOk()->json('data.employees'))
            ->firstWhere('id', $employee->id);
    }

    private function ownTime(User $employee, ?string $time)
    {
        return $this->adminPost('admin/employee-pin', ['employee_id' => $employee->id, 'action' => 'time', 'last_time' => $time]);
    }

    public function test_an_employee_can_have_a_last_time_of_their_own(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);

        $state = collect($this->ownTime($this->rima, '09:30')->assertOk()->json('data.employees'));
        $this->assertSame('09:30', $state->firstWhere('id', $this->rima->id)['last_time']);
        $this->assertNull($state->firstWhere('id', $this->sumi->id)['last_time']);

        $rima = $this->boardRow($this->rima);
        $sumi = $this->boardRow($this->sumi);
        $this->assertSame(['09:30', true, 'open'], [$rima['last_time'], $rima['own_time'], $rima['window']]);
        $this->assertSame(['10:15', false, 'open'], [$sumi['last_time'], $sumi['own_time'], $sumi['window']]);

        // The whole 09:30 minute is hers. At 09:31 she is too late and Absent;
        // Sumi, on the shop's time, still signs in.
        $this->at('2026-11-10 09:30:59');
        $this->assertSame('open', $this->boardRow($this->rima)['window']);
        $this->at('2026-11-10 09:31:00');
        $this->signInRequest($this->rima, '4321')->assertStatus(409)
            ->assertJsonPath('reason', 'closed_for_today')
            ->assertJsonPath('data.last_time', '09:30');
        $rima = $this->boardRow($this->rima);
        $this->assertSame(['absent', 'after'], [$rima['state'], $rima['window']]);
        $this->signInRequest($this->sumi, '8765')->assertOk();

        // The day itself stays open for the others and closes at the shop's time.
        $this->assertDatabaseMissing('attendance_days', ['date' => '2026-11-10']);
        $this->at('2026-11-10 10:16:00');
        $this->boardRow($this->sumi);
        $this->assertNotNull(AttendanceDay::where('date', '2026-11-10')->value('closed_at'));

        $this->assertSame(['from' => null, 'to' => '09:30'], AttendanceEvent::where('action', 'time_set')->first()->details);
    }

    public function test_a_later_time_of_their_own_keeps_one_employee_open_after_the_shop_has_closed(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);
        $this->ownTime($this->sumi, '14:00')->assertOk();

        $this->at('2026-11-10 10:20:00');
        $this->assertSame('absent', $this->boardRow($this->rima)['state']);
        $sumi = $this->boardRow($this->sumi);
        $this->assertSame(['waiting', 'open', '14:00'], [$sumi['state'], $sumi['window'], $sumi['last_time']]);
        $this->assertNull(AttendanceDay::where('date', '2026-11-10')->value('closed_at'), 'the day stays open for her');

        $this->at('2026-11-10 14:00:59');
        $this->signInRequest($this->sumi, '8765')->assertOk()->assertJsonPath('data.employee.time', '14:00:59');

        $this->at('2026-11-10 14:01:00');
        $this->boardRow($this->sumi);
        $this->assertNotNull(AttendanceDay::where('date', '2026-11-10')->value('closed_at'));
        $this->assertDatabaseHas('attendances', ['user_id' => $this->sumi->id, 'date' => '2026-11-10', 'status' => Attendance::PRESENT]);
    }

    public function test_a_late_employee_who_never_came_is_absent_even_if_nobody_looked_again_that_day(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);
        $this->ownTime($this->sumi, '14:00')->assertOk();

        // Last looked at 10:20, when only Rima was due...
        $this->at('2026-11-10 10:20:00');
        $this->boardRow($this->rima);
        $this->assertDatabaseMissing('attendances', ['user_id' => $this->sumi->id, 'date' => '2026-11-10']);

        // ...and next opened the morning after.
        $this->at('2026-11-11 08:00:00');
        $this->boardRow($this->rima);
        $this->assertDatabaseHas('attendances', ['user_id' => $this->sumi->id, 'date' => '2026-11-10', 'status' => Attendance::ABSENT]);
        $this->assertDatabaseHas('attendances', ['user_id' => $this->rima->id, 'date' => '2026-11-10', 'status' => Attendance::ABSENT]);
        $this->assertDatabaseMissing('attendances', ['date' => '2026-11-11']);
    }

    public function test_giving_a_later_time_takes_todays_automatic_absence_back(): void
    {
        $this->at('2026-11-10 10:20:00');
        $this->signIn($this->owner);
        $this->assertSame('absent', $this->boardRow($this->rima)['state']);
        $this->assertNotNull(AttendanceDay::where('date', '2026-11-10')->value('closed_at'));

        $this->ownTime($this->rima, '11:00')->assertOk();
        $rima = $this->boardRow($this->rima);
        $this->assertSame(['waiting', 'open'], [$rima['state'], $rima['window']]);
        $this->assertSame('absent', $this->boardRow($this->sumi)['state'], 'Sumi is on the shop time, so her absence stands');
        $this->signInRequest($this->rima, '4321')->assertOk();

        // Back on the shop's time, which has passed: she signed in, so nothing is taken from her.
        $this->ownTime($this->rima, null)->assertOk();
        $this->assertSame('present', $this->boardRow($this->rima)['state']);
    }

    public function test_an_own_time_has_rules_of_its_own(): void
    {
        $this->at('2026-11-10 09:00:00');
        $jamal = $this->user('Jamal', EnumRole::STUFF);
        $this->signIn($this->owner);

        // Not at or before the opening time, not a word, not left out, and not
        // for somebody who has no PIN yet.
        $this->ownTime($this->rima, '06:00')->assertStatus(422)
            ->assertJsonPath('reason', 'time_before_opening')->assertJsonPath('data.opens_at', '06:00');
        $this->ownTime($this->rima, 'noon')->assertStatus(422)->assertJsonMissingPath('reason');
        $this->adminPost('admin/employee-pin', ['employee_id' => $this->rima->id, 'action' => 'time'])
            ->assertStatus(422)->assertJsonMissingPath('reason');
        $this->ownTime($jamal, '12:00')->assertStatus(422)->assertJsonPath('reason', 'pin_needed_first');
        $this->assertNull(AttendancePin::where('user_id', $this->rima->id)->value('last_time'));

        // And the opening time cannot be moved past somebody's own time.
        $this->ownTime($this->rima, '07:00')->assertOk();
        $this->adminPost('admin/settings', $this->settingsBody(['opens_at' => '08:00']))->assertStatus(422)
            ->assertJsonPath('reason', 'opens_after_employee_time')
            ->assertJsonPath('data.employee', 'Rima')
            ->assertJsonPath('data.last_time', '07:00');
    }

    public function test_a_pin_and_a_time_of_their_own_are_given_together(): void
    {
        // 11:00 is after the shop's last time but not after the 14:00 this
        // employee is given with the PIN: counted from today, and can sign in.
        $this->at('2026-11-10 11:00:00');
        $jamal = $this->user('Jamal', EnumRole::STUFF);
        $this->signIn($this->owner);

        $state = $this->adminPost('admin/employee-pin', ['employee_id' => $jamal->id, 'action' => 'set', 'new_pin' => '7777', 'last_time' => '14:00'])->assertOk();
        $row   = collect($state->json('data.employees'))->firstWhere('id', $jamal->id);
        $this->assertSame([true, '2026-11-10', '14:00'], [$row['has_pin'], $row['tracked_from'], $row['last_time']]);
        $this->signInRequest($jamal, '7777')->assertOk();

        // A PIN change that says nothing about the time leaves the time alone...
        $this->adminPost('admin/employee-pin', ['employee_id' => $jamal->id, 'action' => 'set', 'new_pin' => '8888'])->assertOk();
        $this->assertSame('14:00', AttendancePin::where('user_id', $jamal->id)->value('last_time'));

        // ...and one that says "the shop's time" clears it.
        $this->adminPost('admin/employee-pin', ['employee_id' => $jamal->id, 'action' => 'set', 'new_pin' => '9999', 'last_time' => null])->assertOk();
        $this->assertNull(AttendancePin::where('user_id', $jamal->id)->value('last_time'));
    }

    public function test_a_new_pin_works_at_once_even_if_the_old_one_was_locked(): void
    {
        // Found by the independent review. Rima's PIN is guessed wrong twice
        // and locked. The owner's instinct is to give her a new PIN, not to
        // press Unlock - and the new PIN used to be refused for the rest of
        // the fifteen minutes.
        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);
        $this->signInRequest($this->rima, '0000')->assertStatus(422);
        $this->signInRequest($this->rima, '0000')->assertStatus(429)->assertJsonPath('reason', 'locked');

        $state = $this->adminPost('admin/employee-pin', ['employee_id' => $this->rima->id, 'action' => 'set', 'new_pin' => '5555'])->assertOk();
        $this->assertFalse(collect($state->json('data.employees'))->firstWhere('id', $this->rima->id)['locked']);
        $this->signInRequest($this->rima, '5555')->assertOk()->assertJsonPath('data.employee.state', 'present');

        // The same when the PIN is taken away and given again.
        $this->signInRequest($this->sumi, '0000')->assertStatus(422);
        $this->signInRequest($this->sumi, '0000')->assertStatus(429);
        $state = $this->adminPost('admin/employee-pin', ['employee_id' => $this->sumi->id, 'action' => 'remove'])->assertOk();
        $row   = collect($state->json('data.employees'))->firstWhere('id', $this->sumi->id);
        $this->assertSame([false, false], [$row['has_pin'], $row['locked']], 'no PIN, so nothing left to be locked');

        $this->adminPost('admin/employee-pin', ['employee_id' => $this->sumi->id, 'action' => 'set', 'new_pin' => '6666'])->assertOk();
        $this->signInRequest($this->sumi, '6666')->assertOk()->assertJsonPath('data.employee.state', 'present');
        $this->assertDatabaseCount('attendance_locks', 0);
    }

    public function test_a_lock_row_that_vanished_is_put_back_and_held(): void
    {
        // Found by the independent review. A correct PIN on another device, or
        // an admin unlock, can remove the row between a try's two statements.
        // The try must then put it back and hold it - a plain create() there
        // met a second request doing the same and failed on the unique key,
        // which MySQL answers as a database error instead of a wrong PIN.
        $this->at('2026-11-10 09:00:00');
        $pins = $this->pins();

        $held = new \ReflectionMethod($pins, 'heldRow');
        $key  = ['scope' => AttendancePinService::SCOPE_EMPLOYEE, 'subject_id' => $this->rima->id];
        $this->assertDatabaseCount('attendance_locks', 0);

        $row = $held->invoke($pins, $key);
        $this->assertSame([0, null], [(int) $row->failed_tries, $row->locked_until]);
        $this->assertDatabaseCount('attendance_locks', 1);

        // Asked again with the row already there, it is the same row: no
        // second insert, so no duplicate key to trip over.
        $again = $held->invoke($pins, $key);
        $this->assertSame($row->id, $again->id);
        $this->assertDatabaseCount('attendance_locks', 1);
    }

    public function test_setting_and_removing_an_employee_pin(): void
    {
        $this->at('2026-11-10 09:00:00');
        $jamal = $this->user('Jamal', EnumRole::STUFF);
        $this->signIn($this->owner);

        $state = $this->adminPost('admin/employee-pin', ['employee_id' => $jamal->id, 'action' => 'set', 'new_pin' => '7777'])->assertOk();
        $row   = collect($state->json('data.employees'))->firstWhere('id', $jamal->id);
        $this->assertTrue($row['has_pin']);
        $this->assertSame('2026-11-10', $row['tracked_from']);

        $board = $this->getJson('/api/admin/attendance/board')->assertOk();
        $this->assertContains('Jamal', array_column($board->json('data.employees'), 'name'));

        $this->adminPost('admin/employee-pin', ['employee_id' => $jamal->id, 'action' => 'set', 'new_pin' => '51920'])
            ->assertStatus(422)->assertJsonPath('reason', 'pin_matches_admin');

        $this->signInRequest($jamal, '7777')->assertOk();
        $this->adminPost('admin/employee-pin', ['employee_id' => $jamal->id, 'action' => 'remove'])->assertOk();

        $board = $this->getJson('/api/admin/attendance/board')->assertOk();
        $this->assertNotContains('Jamal', array_column($board->json('data.employees'), 'name'));
        $this->assertDatabaseHas('attendances', ['user_id' => $jamal->id, 'date' => '2026-11-10', 'status' => Attendance::PRESENT]);
    }

    public function test_unlock_clears_an_employee_lock(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);

        $this->signInRequest($this->rima, '0000')->assertStatus(422);
        $this->signInRequest($this->rima, '0000')->assertStatus(429);

        $state = $this->adminPost('admin/unlock', ['employee_id' => $this->rima->id])->assertOk();
        $row   = collect($state->json('data.employees'))->firstWhere('id', $this->rima->id);
        $this->assertFalse($row['locked']);

        $this->signInRequest($this->rima, '4321')->assertOk();
        $this->assertDatabaseHas('attendance_events', ['action' => 'unlock', 'employee_id' => $this->rima->id]);
    }

    public function test_a_later_last_time_lets_staff_sign_in_again_today(): void
    {
        $this->at('2026-11-10 10:30:00');
        $this->signIn($this->owner);
        $this->adminPost('admin/open')->assertOk();
        $this->assertDatabaseHas('attendances', ['user_id' => $this->rima->id, 'date' => '2026-11-10', 'source' => Attendance::SOURCE_AUTO]);

        $this->adminPost('admin/settings', $this->settingsBody(['last_time' => '11:00']))->assertOk();

        $board = $this->getJson('/api/admin/attendance/board')->assertOk();
        $this->assertSame('waiting', collect($board->json('data.employees'))->firstWhere('id', $this->rima->id)['state']);

        $this->at('2026-11-10 10:45:00');
        $this->signInRequest($this->rima, '4321')->assertOk();

        $event = AttendanceEvent::where('action', 'settings_changed')->first();
        $this->assertSame([['last_time' => '10:15'], ['last_time' => '11:00']], [$event->details['from'], $event->details['to']]);
    }

    public function test_an_opening_time_after_the_last_time_is_refused(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);

        $this->adminPost('admin/settings', $this->settingsBody(['opens_at' => '11:00']))
            ->assertStatus(422)->assertJsonPath('reason', 'invalid_window');

        $this->assertSame('06:00', AttendanceRules::load()->opensAt);
    }

    public function test_special_days_over_http(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);

        $state = $this->adminPost('admin/day', ['date' => '2026-11-12', 'kind' => 'closed', 'note' => 'Eid'])->assertOk();
        $this->assertSame([['date' => '2026-11-12', 'kind' => 'closed', 'note' => 'Eid']], $state->json('data.special_days'));

        $this->at('2026-11-12 09:00:00');
        $this->signInRequest($this->rima, '4321')->assertStatus(409)
            ->assertJsonPath('reason', 'closed_day')->assertJsonPath('data.note', 'Eid');

        $state = $this->adminPost('admin/day', ['date' => '2026-11-12', 'kind' => null])->assertOk();
        $this->assertSame([], $state->json('data.special_days'));
    }

    public function test_a_branch_manager_cannot_reach_another_branchs_employee(): void
    {
        [, $prime, $nadia, $ramcManager] = $this->twoBranches();

        $this->at('2026-11-10 09:00:00');
        $this->signIn($ramcManager);

        $this->adminPost('admin/mark', ['employee_id' => $nadia->id, 'date' => '2026-11-10', 'status' => 'present'])
            ->assertStatus(404)->assertJsonPath('reason', 'employee_not_found');
        $this->adminPost('admin/unlock', ['employee_id' => $nadia->id])->assertStatus(404);
        $this->adminPost('admin/employee-pin', ['employee_id' => $nadia->id, 'action' => 'remove'])->assertStatus(404);

        // outlet_id is what EnsureBranchAccess guards, so the month filter is 403.
        $this->adminPost('admin/month', ['month' => '2026-11', 'outlet_id' => $prime->id])->assertStatus(403);
    }

    public function test_history_is_newest_first_filters_wrong_tries_and_hides_other_branches(): void
    {
        [, , $nadia, $ramcManager] = $this->twoBranches();

        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);
        $this->signInRequest($this->rima, '0000')->assertStatus(422);
        $this->at('2026-11-10 09:01:00');
        $this->signInRequest($nadia, '2468')->assertOk();
        $this->at('2026-11-10 09:02:00');
        $this->signInRequest($this->rima, '4321')->assertOk();

        $events = $this->adminPost('admin/history')->assertOk()->json('data.events');
        $this->assertSame('sign_in', $events[0]['action']);
        $this->assertSame('Rima', $events[0]['employee']);
        $this->assertContains('wrong_pin', array_column($events, 'action'));

        $wrong = $this->adminPost('admin/history', ['wrong_only' => true])->assertOk()->json('data.events');
        $this->assertSame(['wrong_pin'], array_values(array_unique(array_column($wrong, 'action'))));

        $this->signIn($ramcManager);
        $names = array_column($this->adminPost('admin/history')->assertOk()->json('data.events'), 'employee');
        $this->assertNotContains('Nadia', $names);
        $this->assertContains('Rima', $names);
    }

    public function test_the_admin_area_works_from_an_unapproved_device(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);
        Settings::group(AttendanceRules::GROUP)->set(['devices_only' => '1']);

        $this->adminPost('admin/open')->assertOk()->assertJsonPath('data.settings.devices_only', true);
    }

    // ------------------------------------------- month sheet, marks, export

    /** A record written straight into the table, as a past day would hold it. */
    private function record(User $employee, string $date, int $status, int $source, array $extra = []): Attendance
    {
        return Attendance::create(array_merge([
            'user_id'     => $employee->id,
            'date'        => $date,
            'status'      => $status,
            'source'      => $source,
            'recorded_by' => $this->owner->id,
            'recorded_at' => $date . ' 10:00:00',
        ], $extra));
    }

    private function cellOf(array $sheet, int $employeeId, string $date): string
    {
        $index = array_search($date, array_column($sheet['days'], 'date'), true);
        $row   = collect($sheet['rows'])->firstWhere('id', $employeeId);

        return $row['cells'][$index];
    }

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

    public function test_the_month_sheet_marks_each_kind_of_day(): void
    {
        $this->at('2026-11-13 09:00:00');
        $this->signIn($this->owner);

        $this->days()->setSpecialDay('2026-11-05', AttendanceDay::CLOSED, 'Puja', $this->owner->id, $this->rules(), AttendanceClock::now());
        $this->record($this->rima, '2026-11-10', Attendance::PRESENT, Attendance::SOURCE_PIN, ['signed_in_time' => '09:05:00']);
        $this->record($this->rima, '2026-11-11', Attendance::ABSENT, Attendance::SOURCE_AUTO);
        $this->record($this->rima, '2026-11-12', Attendance::LEAVE, Attendance::SOURCE_ADMIN, ['note' => 'Family']);

        $sheet = $this->adminPost('admin/month', ['month' => '2026-11'])->assertOk()->json('data');

        $this->assertSame('2026-11', $sheet['month']);
        $this->assertSame('2026-11-13', $sheet['today']);
        $this->assertCount(30, $sheet['days']);

        $cells = array_map(
            fn(string $date) => $this->cellOf($sheet, $this->rima->id, $date),
            ['2026-11-09', '2026-11-10', '2026-11-11', '2026-11-12', '2026-11-13']
        );
        $this->assertSame(['-', 'P', 'A', 'L', '.'], $cells);
        $this->assertSame('', $this->cellOf($sheet, $this->rima->id, '2026-11-14'));
        $this->assertSame('H', $this->cellOf($sheet, $this->rima->id, '2026-11-05'));

        $row = collect($sheet['rows'])->firstWhere('id', $this->rima->id);
        $this->assertSame(['present' => 1, 'absent' => 1, 'leave' => 1], $row['totals']);

        $details = $row['details']['2026-11-12'];
        $this->assertSame(['admin', 'Family', 'Owner'], [$details['source'], $details['note'], $details['by']]);
    }

    public function test_clear_deletes_the_record(): void
    {
        $this->at('2026-11-11 09:00:00');
        $this->signIn($this->owner);
        $this->adminPost('admin/open')->assertOk();
        $this->assertDatabaseHas('attendances', ['user_id' => $this->rima->id, 'date' => '2026-11-10']);

        $this->adminPost('admin/mark', ['employee_id' => $this->rima->id, 'date' => '2026-11-10', 'status' => 'clear'])->assertOk();

        $this->assertDatabaseMissing('attendances', ['user_id' => $this->rima->id, 'date' => '2026-11-10']);
        $this->assertDatabaseHas('attendance_events', ['action' => 'clear', 'employee_id' => $this->rima->id]);
    }

    public function test_a_future_date_takes_only_leave_or_clear(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);

        $this->adminPost('admin/mark', ['employee_id' => $this->rima->id, 'date' => '2026-11-20', 'status' => 'present'])
            ->assertStatus(422)->assertJsonPath('reason', 'future_mark');

        $this->adminPost('admin/mark', ['employee_id' => $this->rima->id, 'date' => '2026-11-20', 'status' => 'leave'])->assertOk();

        // Closing that day later leaves the planned leave alone.
        $this->at('2026-11-21 12:00:00');
        $this->adminPost('admin/open')->assertOk();

        $this->assertDatabaseHas('attendances', ['user_id' => $this->rima->id, 'date' => '2026-11-20',
            'status' => Attendance::LEAVE, 'source' => Attendance::SOURCE_ADMIN]);
    }

    public function test_an_automatic_rule_never_touches_an_admin_mark(): void
    {
        $this->at('2026-11-11 09:00:00');
        $this->signIn($this->owner);

        $this->adminPost('admin/mark', ['employee_id' => $this->rima->id, 'date' => '2026-11-10', 'status' => 'absent', 'note' => 'No show'])->assertOk();
        $this->adminPost('admin/day', ['date' => '2026-11-10', 'kind' => 'closed', 'note' => 'Eid'])->assertOk();

        $this->assertDatabaseHas('attendances', ['user_id' => $this->rima->id, 'date' => '2026-11-10',
            'status' => Attendance::ABSENT, 'source' => Attendance::SOURCE_ADMIN, 'note' => 'No show']);
        $this->assertDatabaseMissing('attendances', ['user_id' => $this->sumi->id, 'date' => '2026-11-10']);
    }

    public function test_a_deactivated_or_deleted_employee_keeps_past_marks(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);
        $this->signInRequest($this->sumi, '8765')->assertOk();

        $this->at('2026-11-11 09:00:00');
        $this->sumi->update(['status' => Status::INACTIVE]);
        $this->adminPost('admin/open')->assertOk();

        $this->at('2026-11-12 09:00:00');
        $this->sumi->delete();
        $this->adminPost('admin/open')->assertOk();

        $sheet = $this->adminPost('admin/month', ['month' => '2026-11'])->assertOk()->json('data');
        $row   = collect($sheet['rows'])->firstWhere('id', $this->sumi->id);

        $this->assertNotNull($row);
        $this->assertFalse($row['active']);
        $this->assertSame('P', $this->cellOf($sheet, $this->sumi->id, '2026-11-10'));
        $this->assertDatabaseMissing('attendances', ['user_id' => $this->sumi->id, 'date' => '2026-11-11']);

        $this->signInRequest($this->sumi, '8765')->assertStatus(404)->assertJsonPath('reason', 'employee_not_found');
    }

    public function test_a_bad_month_is_a_validation_error_and_an_empty_month_is_empty(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);

        $this->adminPost('admin/month', ['month' => '2026-13'])->assertStatus(422)->assertJsonValidationErrors(['month']);
        $this->adminPost('admin/month', ['month' => 'abc'])->assertStatus(422)->assertJsonValidationErrors(['month']);

        $sheet = $this->adminPost('admin/month', ['month' => '2027-02'])->assertOk()->json('data');

        $this->assertCount(28, $sheet['days']);
        $this->assertNotEmpty($sheet['rows']);
        foreach ($sheet['rows'] as $row) {
            $this->assertSame([], array_values(array_diff(array_unique($row['cells']), ['', '-'])));
        }
    }

    public function test_the_export_is_formula_safe(): void
    {
        $this->at('2026-11-13 09:00:00');
        $this->rima->update(['name' => '=HYPERLINK("http://x","y")']);
        $this->record($this->rima, '2026-11-12', Attendance::LEAVE, Attendance::SOURCE_ADMIN, ['note' => '=1+1']);

        $sheet = $this->sheets()->month('2026-11', null, \App\Support\BranchAccess::unrestricted(), $this->rules(), AttendanceClock::now());

        $file = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($file, \Maatwebsite\Excel\Facades\Excel::raw(
            new \App\Exports\AttendanceMonthExport($sheet),
            \Maatwebsite\Excel\Excel::XLSX
        ));
        $loaded = \PhpOffice\PhpSpreadsheet\IOFactory::load($file)->getActiveSheet();
        @unlink($file);

        $found = ['name' => false, 'note' => false];
        foreach ($loaded->getRowIterator() as $sheetRow) {
            foreach ($sheetRow->getCellIterator() as $cell) {
                $value = $cell->getValue();

                if ($value === '=HYPERLINK("http://x","y")') {
                    $found['name'] = true;
                    $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING, $cell->getDataType());
                }
                if ($value === '=1+1') {
                    $found['note'] = true;
                    $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING, $cell->getDataType());
                }
            }
        }

        $this->assertSame(['name' => true, 'note' => true], $found);
    }

    public function test_the_export_downloads_over_http(): void
    {
        $this->at('2026-11-13 09:00:00');
        $this->signIn($this->owner);

        $response = $this->adminPost('admin/export', ['month' => '2026-11'])->assertOk();

        $this->assertStringContainsString('Attendance-2026-11.xlsx', (string) $response->headers->get('content-disposition'));
    }
}
