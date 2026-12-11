<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Role as EnumRole;
use App\Models\Attendance;
use App\Models\AttendanceEvent;
use App\Models\User;
use App\Services\Attendance\AttendanceDeviceService;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * The owner's request of 2026-11-13: "when an employee signs in, let me know
 * via a Telegram alert". 2026-11-13 is a Friday.
 */
class AttendanceTelegramTest extends AttendanceTestCase
{
    private const SETTINGS = [
        'off_days' => [1], 'opens_at' => '06:00', 'last_time' => '10:15',
        'max_tries' => 2, 'lock_minutes' => 15, 'devices_only' => false,
    ];

    private function telegram(int $status = Ask::YES): void
    {
        Settings::group('telegram')->set([
            'telegram_status' => $status, 'telegram_bot_token' => 'TEST-TOKEN', 'telegram_chat_id' => '-100123',
        ]);
    }

    private function tap(User $employee)
    {
        return $this->postJson('/api/admin/attendance/sign-in', ['employee_id' => $employee->id]);
    }

    /** @return string[] the text of every Telegram message sent so far */
    private function sent(): array
    {
        return collect(Http::recorded())
            ->filter(fn(array $pair) => str_contains($pair[0]->url(), 'api.telegram.org'))
            ->map(fn(array $pair) => (string) $pair[0]['text'])
            ->values()
            ->all();
    }

    public function test_a_sign_in_tells_the_shop_chat_who_when_where_and_from_which_login(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true], 200)]);
        $this->telegram();
        $this->rima->outlets()->sync([$this->outlet('Rangpur Main')->id]);

        $this->at('2026-11-13 09:05:30');
        $this->signIn($this->owner);

        // On an approved till, so the device is named as well.
        $approve = $this->adminPost('admin/device', ['name' => 'Shop till'])->assertOk();
        $cookie  = collect($approve->headers->getCookies())->first(fn($one) => $one->getName() === AttendanceDeviceService::COOKIE);
        $this->withCredentials()->withUnencryptedCookie(AttendanceDeviceService::COOKIE, (string) $cookie->getValue());

        $this->tap($this->rima)->assertOk()->assertJsonPath('data.already', false);

        $this->assertCount(1, $this->sent());
        $this->assertSame(implode("\n", [
            '<b>Rima shifted in</b>',
            'Time: 9:05 AM, Fri 13 Nov 2026',
            'Branch: Rangpur Main',
            'Login used: Owner',
            'Device: Shop till',
        ]), $this->sent()[0]);

        Http::assertSent(fn($request) => str_ends_with($request->url(), '/botTEST-TOKEN/sendMessage')
            && $request['chat_id'] === '-100123'
            && $request['parse_mode'] === 'HTML');
    }

    public function test_only_a_sign_in_accepted_now_sends_a_message(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true], 200)]);
        $this->telegram();
        $jamal = $this->user('Jamal', EnumRole::STUFF);
        $this->givePin($jamal, '2468', '2026-11-13');

        $this->at('2026-11-13 09:00:00');
        $this->signIn($this->owner);

        // Before the opening time.
        $this->at('2026-11-13 05:00:00');
        $this->tap($this->rima)->assertStatus(409);
        $this->assertSame([], $this->sent());
        $this->at('2026-11-13 09:00:00');

        // The sign-in, then a retry that reads it back.
        $this->tap($this->rima)->assertOk();
        $this->tap($this->rima)->assertOk()->assertJsonPath('data.already', true);

        // The admin's own Present, and the employee tapping after it.
        $this->adminPost('admin/mark', ['employee_id' => $this->sumi->id, 'date' => '2026-11-13', 'status' => 'present'])->assertOk();
        $this->tap($this->sumi)->assertOk()->assertJsonPath('data.already', true);

        $this->assertCount(1, $this->sent());
        $this->assertStringStartsWith('<b>Rima shifted in</b>', $this->sent()[0]);
        $this->assertStringNotContainsString('Late', $this->sent()[0]);

        // Late: the message says by how much and the fine.
        $this->at('2026-11-13 10:40:00');
        $this->tap($jamal)->assertOk();
        $this->assertCount(2, $this->sent());
        $this->assertStringContainsString("Late: 25 min, fine Tk 50", $this->sent()[1]);
    }

    public function test_the_attendance_settings_can_turn_the_messages_off_and_on(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true], 200)]);
        $this->telegram();
        $this->at('2026-11-13 09:00:00');
        $this->signIn($this->owner);

        $this->adminPost('admin/open')->assertOk()->assertJsonPath('data.settings.telegram_sign_in', true);

        $this->adminPost('admin/settings', self::SETTINGS + ['telegram_sign_in' => false])->assertOk()
            ->assertJsonPath('data.settings.telegram_sign_in', false);
        $this->tap($this->rima)->assertOk();
        $this->assertSame([], $this->sent());

        // A page from before this change sends no switch: what is saved stays.
        $this->adminPost('admin/settings', ['last_time' => '10:30'] + self::SETTINGS)->assertOk()
            ->assertJsonPath('data.settings.telegram_sign_in', false);

        $change = AttendanceEvent::where('action', 'settings_changed')->orderBy('id')->first();
        $this->assertSame(['telegram_sign_in' => true], $change->details['from']);
        $this->assertSame(['telegram_sign_in' => false], $change->details['to']);

        $this->adminPost('admin/settings', self::SETTINGS + ['telegram_sign_in' => true])->assertOk();
        $this->tap($this->sumi)->assertOk();
        $this->assertCount(1, $this->sent());
        $this->assertStringStartsWith('<b>Sumi shifted in</b>', $this->sent()[0]);
    }

    public function test_telegram_being_off_or_down_never_stops_a_sign_in(): void
    {
        $calls = 0;
        Http::fake(['api.telegram.org/*' => function () use (&$calls) {
            $calls++;
            if ($calls === 1) {
                throw new ConnectionException('Telegram is down');
            }

            return Http::response(['ok' => false, 'description' => 'Bad Request: chat not found'], 400);
        }]);
        $jamal = $this->user('Jamal', EnumRole::STUFF);
        $this->givePin($jamal, '2468', '2026-11-13');

        $this->at('2026-11-13 09:00:00');
        $this->signIn($this->owner);

        // Telegram switched off for the whole shop (Settings -> Telegram).
        $this->telegram(Ask::NO);
        $this->tap($this->rima)->assertOk();
        Http::assertNothingSent();

        // On, but the connection fails, then Telegram refuses the message.
        $this->telegram();
        $this->tap($this->sumi)->assertOk()->assertJsonPath('data.employee.state', 'present');
        $this->tap($jamal)->assertOk()->assertJsonPath('data.employee.state', 'present');

        $this->assertSame(2, $calls);
        foreach ([$this->rima, $this->sumi, $jamal] as $employee) {
            $this->assertDatabaseHas('attendances', ['user_id' => $employee->id, 'date' => '2026-11-13', 'status' => Attendance::PRESENT]);
        }
    }
}
