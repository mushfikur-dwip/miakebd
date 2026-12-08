<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\OtpType;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Events\SendSmsCode;
use App\Models\User;
use App\Support\LoginLock;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The owner's limits of 2026-10-22, which follow the phone number or the
 * account rather than only the IP address:
 *
 * - SMS codes: 3 per number in 15 minutes, 8 per number in a day, whichever
 *   screen asks for them (signup, guest checkout, forgot-password).
 * - Wrong passwords: 10 per account from one address, 50 per account from
 *   all addresses, in 15 minutes. A browser that has signed into the account
 *   before skips both and has its own 10, so nobody can lock the owner out
 *   of their usual device. A password reset clears the owner's counts.
 */
class AccountAbuseLimitsTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER_IP    = '198.51.100.7';
    private const ATTACKER_IP = '203.0.113.200';

    private User $rima;
    private int $ip = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.api_key'                 => 'test-key',
            'services.meta_pixel.token'   => null,
            'services.tiktok_pixel.token' => null,
        ]);
        Http::fake();
        Event::fake([SendSmsCode::class]);

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Settings::group('otp')->set(['otp_type' => OtpType::SMS, 'otp_digit_limit' => 4, 'otp_expire_time' => 10]);
        Settings::group('site')->set(['site_phone_verification' => Activity::ENABLE]);

        $this->rima = User::create([
            'name' => 'Rima', 'username' => 'rima', 'email' => 'rima@example.com', 'password' => bcrypt('secret123'),
            'phone' => '1711111111', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $this->rima->assignRole(EnumRole::CUSTOMER);
    }

    /** Each call from a new address, so only the per-number limits are in play. */
    private function api(): self
    {
        $this->ip++;

        return $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.' . $this->ip])
            ->withHeaders(['x-api-key' => 'test-key']);
    }

    private function signupCode(string $phone, string $countryCode = '+880'): TestResponse
    {
        return $this->api()->postJson('/api/auth/signup/otp-phone', ['phone' => $phone, 'country_code' => $countryCode]);
    }

    private function loginFrom(string $ip, array $credentials, ?string $device = null): TestResponse
    {
        // Nothing carries over between calls unless passed in: a browser
        // without the cookie, or with exactly this one. The sign-in too - in a
        // test the app and its session store outlive the request (on the live
        // API no session survives), and the route throttle would then count
        // by that user instead of by address.
        $this->unencryptedCookies = [];
        $this->withCredentials = false;
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        $request = $this->withServerVariables(['REMOTE_ADDR' => $ip])->withHeaders(['x-api-key' => 'test-key']);
        if ($device !== null) {
            $request = $request->withCredentials()->withUnencryptedCookie(LoginLock::COOKIE, $device);
        }

        return $request->postJson('/api/auth/login', $credentials);
    }

    private function wrongFrom(string $ip, int $times, array $who = ['email' => 'rima@example.com'], ?string $device = null): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->loginFrom($ip, $who + ['password' => 'guess-' . $i], $device)->assertStatus(400);
        }
    }

    /** One wrong password from each of $count different addresses. */
    private function spreadWrong(int $count, array $who = ['email' => 'rima@example.com']): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->loginFrom('10.20.' . intdiv($i, 250) . '.' . ($i % 250 + 1), $who + ['password' => 'guess-' . $i])->assertStatus(400);
        }
    }

    private function rightFrom(string $ip, ?string $device = null): TestResponse
    {
        return $this->loginFrom($ip, ['email' => 'rima@example.com', 'password' => 'secret123'], $device);
    }

    private function assertLocked(TestResponse $response): void
    {
        // Our lock, not the route's per-minute limit (that one says "Too Many Attempts.").
        $response->assertStatus(429)->assertHeader('Retry-After');

        $expected = preg_quote(trans('all.message.login_too_many_attempts', ['minutes' => 'MINUTES']), '/');
        $this->assertMatchesRegularExpression('/^' . str_replace('MINUTES', '1?[0-9]', $expected) . '$/', (string) $response->json('errors.validation'));
    }

    /** Signs in once from the owner's browser and returns its device cookie. */
    private function ownersDevice(): string
    {
        $cookie = $this->rightFrom(self::OWNER_IP)->assertCreated()->getCookie(LoginLock::COOKIE, false);
        $this->assertNotNull($cookie);

        return $cookie->getValue();
    }

    // ---- SMS codes -------------------------------------------------------

    public function test_a_number_gets_three_codes_in_fifteen_minutes(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->signupCode('1712345678')->assertOk();
        }
        $lastCode = DB::table('otps')->where('phone', '1712345678')->value('token');

        $this->signupCode('1712345678')
            ->assertStatus(429)
            ->assertJsonPath('message', trans('all.message.otp_send_limit', ['minutes' => 15]));

        Event::assertDispatchedTimes(SendSmsCode::class, 3);
        // The refusal leaves the code already sent in place.
        $this->assertSame($lastCode, DB::table('otps')->where('phone', '1712345678')->value('token'));
    }

    public function test_writing_the_number_differently_does_not_reset_the_allowance(): void
    {
        $this->signupCode('01712345678')->assertOk();
        $this->signupCode('1712345678', '880')->assertOk();
        $this->signupCode('8801712345678')->assertOk();

        $this->signupCode('+880 1712-345678', '+880')->assertStatus(429);
    }

    public function test_another_number_is_not_affected(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->signupCode('1712345678')->assertOk();
        }

        $this->signupCode('1812345678')->assertOk();
    }

    public function test_every_screen_that_sends_a_code_shares_the_allowance(): void
    {
        // A guest row on Rima's number, as guest checkout leaves behind.
        User::create([
            'name' => 'Rima', 'username' => 'rima-guest', 'phone' => '1711111111', 'country_code' => '+880',
            'is_guest' => Ask::YES, 'status' => Status::ACTIVE, 'password' => bcrypt('x'),
        ]);
        $number = ['phone' => '1711111111', 'country_code' => '+880'];

        $this->api()->postJson('/api/auth/forgot-password', $number)->assertOk();
        $this->api()->postJson('/api/auth/forgot-password/otp-phone', $number)->assertOk();
        $this->api()->postJson('/api/auth/signup/otp-phone', $number)->assertOk();

        $this->api()->postJson('/api/auth/guest/send-otp', $number)
            ->assertStatus(429)
            ->assertJsonPath('message', trans('all.message.otp_send_limit', ['minutes' => 15]));

        // The forgot-password screen reads errors.validation, not message.
        $this->api()->postJson('/api/auth/forgot-password', $number)
            ->assertStatus(429)
            ->assertJsonPath('errors.validation', trans('all.message.otp_send_limit', ['minutes' => 15]));

        Event::assertDispatchedTimes(SendSmsCode::class, 3);
    }

    public function test_the_allowance_comes_back_after_fifteen_minutes(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->signupCode('1712345678')->assertOk();
        }

        $this->travel(16)->minutes();

        $this->signupCode('1712345678')->assertOk();
    }

    public function test_a_number_gets_at_most_eight_codes_a_day(): void
    {
        foreach ([3, 3, 2] as $batch) {
            for ($i = 0; $i < $batch; $i++) {
                $this->signupCode('1712345678')->assertOk();
            }
            $this->travel(16)->minutes();
        }

        $this->signupCode('1712345678')
            ->assertStatus(429)
            ->assertJsonPath('message', trans('all.message.otp_send_daily_limit', ['hours' => 24]));

        $this->travel(1)->days();

        $this->signupCode('1712345678')->assertOk();
        Event::assertDispatchedTimes(SendSmsCode::class, 9);
    }

    // ---- Wrong passwords: per address --------------------------------------

    public function test_ten_wrong_passwords_lock_that_address_out_of_the_account(): void
    {
        $this->wrongFrom(self::ATTACKER_IP, 10);
        $this->travel(61)->seconds(); // past the route's own 10-a-minute

        $this->assertLocked($this->rightFrom(self::ATTACKER_IP));
        $this->assertSame(0, $this->rima->tokens()->count());

        // The owner, somewhere else, is not affected.
        $this->rightFrom(self::OWNER_IP)->assertCreated();
    }

    public function test_nine_wrong_passwords_do_not_lock(): void
    {
        $this->wrongFrom(self::OWNER_IP, 9);

        $this->rightFrom(self::OWNER_IP)->assertCreated();
    }

    public function test_the_lock_lifts_after_fifteen_minutes(): void
    {
        $this->wrongFrom(self::OWNER_IP, 10);

        $this->travel(16)->minutes();

        $this->rightFrom(self::OWNER_IP)->assertCreated();
    }

    public function test_a_correct_password_clears_the_addresses_count(): void
    {
        $this->wrongFrom(self::OWNER_IP, 9);
        $this->rightFrom(self::OWNER_IP)->assertCreated();
        $this->travel(61)->seconds();

        $this->wrongFrom(self::OWNER_IP, 9);
        $this->rightFrom(self::OWNER_IP)->assertCreated();
    }

    public function test_the_email_is_one_account_whatever_its_case(): void
    {
        $this->wrongFrom(self::OWNER_IP, 5, ['email' => 'RIMA@example.com']);
        $this->travel(61)->seconds();
        $this->wrongFrom(self::OWNER_IP, 5, ['email' => 'rima@example.com']);
        $this->travel(61)->seconds();

        $this->assertLocked($this->rightFrom(self::OWNER_IP));
    }

    public function test_phone_logins_count_every_way_of_writing_the_number(): void
    {
        $this->wrongFrom(self::OWNER_IP, 5, ['phone' => '01711111111', 'country_code' => '+880']);
        $this->travel(61)->seconds();
        $this->wrongFrom(self::OWNER_IP, 5, ['phone' => '1711111111', 'country_code' => '880']);
        $this->travel(61)->seconds();

        $this->assertLocked($this->loginFrom(self::OWNER_IP, ['phone' => '1711111111', 'country_code' => '+880', 'password' => 'secret123']));
    }

    // ---- Wrong passwords: the whole account ---------------------------------

    public function test_fifty_wrong_passwords_from_many_addresses_lock_the_account(): void
    {
        $this->spreadWrong(50);

        $this->assertLocked($this->rightFrom(self::OWNER_IP));
    }

    public function test_forty_nine_spread_wrong_passwords_do_not_lock_the_account(): void
    {
        $this->spreadWrong(49);

        $this->rightFrom(self::OWNER_IP)->assertCreated();
    }

    public function test_the_lock_is_per_account(): void
    {
        $other = User::create([
            'name' => 'Tania', 'username' => 'tania', 'email' => 'tania@example.com', 'password' => bcrypt('secret456'),
            'phone' => '1722222222', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $other->assignRole(EnumRole::CUSTOMER);

        $this->spreadWrong(50);

        $this->loginFrom(self::OWNER_IP, ['email' => 'tania@example.com', 'password' => 'secret456'])->assertCreated();
    }

    // ---- Trusted devices ----------------------------------------------------

    public function test_the_owners_usual_browser_signs_in_during_an_attack(): void
    {
        $device = $this->ownersDevice();
        $this->travel(61)->seconds();

        // One guesser shares the owner's carrier IP, many others join in:
        // that address and the whole account are locked.
        $this->wrongFrom(self::OWNER_IP, 10);
        $this->spreadWrong(40);
        $this->travel(61)->seconds();

        $this->assertLocked($this->rightFrom(self::OWNER_IP));
        $this->rightFrom(self::OWNER_IP, $device)->assertCreated();
    }

    public function test_a_trusted_browser_still_has_its_own_limit(): void
    {
        $device = $this->ownersDevice();

        $this->wrongFrom(self::OWNER_IP, 9, device: $device);
        $this->travel(61)->seconds();
        $this->wrongFrom(self::OWNER_IP, 1, device: $device);
        $this->travel(61)->seconds();

        $this->assertLocked($this->rightFrom(self::OWNER_IP, $device));
    }

    public function test_a_tampered_device_cookie_is_not_trusted(): void
    {
        $device = $this->ownersDevice();
        [$payload, $signature] = explode('.', $device);
        $forged = $payload . '.' . str_repeat('0', strlen($signature));

        $this->spreadWrong(50);

        $this->assertLocked($this->rightFrom(self::OWNER_IP, $forged));
        $this->assertLocked($this->rightFrom(self::OWNER_IP, 'not-a-cookie'));
    }

    public function test_a_browser_is_trusted_only_for_accounts_it_signed_into(): void
    {
        $device = $this->ownersDevice();
        $other = User::create([
            'name' => 'Tania', 'username' => 'tania', 'email' => 'tania@example.com', 'password' => bcrypt('secret456'),
            'phone' => '1722222222', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $other->assignRole(EnumRole::CUSTOMER);

        $this->spreadWrong(50, ['email' => 'tania@example.com']);

        $this->assertLocked($this->loginFrom(self::OWNER_IP, ['email' => 'tania@example.com', 'password' => 'secret456'], $device));
    }

    public function test_the_trust_covers_the_phone_too_and_lasts_ninety_days(): void
    {
        $response = $this->rightFrom(self::OWNER_IP)->assertCreated();
        $cookie   = $response->getCookie(LoginLock::COOKIE, false);

        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('/api/auth', $cookie->getPath());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertEqualsWithDelta(now()->addDays(90)->getTimestamp(), $cookie->getExpiresTime(), 60);

        // Signed in by email; the same browser is trusted when the number is typed.
        $this->spreadWrong(50, ['phone' => '1711111111', 'country_code' => '+880']);
        $this->loginFrom(self::OWNER_IP, ['phone' => '1711111111', 'country_code' => '+880', 'password' => 'secret123'], $cookie->getValue())
            ->assertCreated();

        $this->travel(91)->days();
        $this->spreadWrong(50, ['phone' => '1711111111', 'country_code' => '+880']);
        $this->assertLocked($this->loginFrom(self::OWNER_IP, ['phone' => '1711111111', 'country_code' => '+880', 'password' => 'secret123'], $cookie->getValue()));
    }

    // ---- Password reset -----------------------------------------------------

    public function test_a_password_reset_unlocks_the_owner_but_not_the_guessers(): void
    {
        // 10 + 10 + 30: the account is locked as a whole, and both addresses.
        $this->wrongFrom(self::ATTACKER_IP, 10);
        $this->wrongFrom(self::OWNER_IP, 10);
        $this->spreadWrong(30);
        $this->travel(61)->seconds();
        $this->assertLocked($this->rightFrom('192.0.2.1'));

        // As verify-phone leaves the row: verified, carrying the hash of the
        // proof it handed the owner's browser (OtpProofBindingTest).
        DB::table('otps')->insert([
            'phone' => '1711111111', 'code' => '+880', 'token' => '4821', 'is_verified' => Ask::YES, 'created_at' => now(),
            'proof' => \App\Support\OtpProof::hash('owner-proof'),
        ]);
        $reset = $this->withServerVariables(['REMOTE_ADDR' => self::OWNER_IP])->withHeaders(['x-api-key' => 'test-key'])
            ->postJson('/api/auth/forgot-password/reset-password', [
                'phone' => '1711111111', 'country_code' => '+880', 'proof' => 'owner-proof',
                'password' => 'brand-new-1', 'password_confirmation' => 'brand-new-1',
            ])->assertCreated();
        $this->assertNotNull($reset->getCookie(LoginLock::COOKIE, false));

        $this->loginFrom(self::OWNER_IP, ['email' => 'rima@example.com', 'password' => 'brand-new-1'])->assertCreated();
        $this->assertLocked($this->loginFrom(self::ATTACKER_IP, ['email' => 'rima@example.com', 'password' => 'brand-new-1']));
    }
}
