<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\OtpType;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Events\SendSmsCode;
use App\Mail\StaffLoginCode;
use App\Models\User;
use App\Services\SmsManagerService;
use App\Support\AuthCookie;
use App\Support\LoginLock;
use App\Support\StaffLoginOtp;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Staff sign-ins from a browser that has not signed in before need a code
 * sent to the account's phone or email (App\Support\StaffLoginOtp). Customers
 * are never asked; a remembered device is not asked again.
 */
class StaffLoginOtpTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        config(['app.api_key' => 'test-key']);
        // JSON test requests send no cookies unless asked to.
        $this->withCredentials();
        Settings::group('otp')->set(['otp_type' => OtpType::SMS, 'otp_digit_limit' => 4, 'otp_expire_time' => 10]);

        $this->admin = User::create([
            'name' => 'Owner', 'username' => 'owner', 'email' => 'owner@example.com', 'password' => bcrypt('Str0ng-pass'),
            'phone' => '1711111111', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $this->admin->assignRole(EnumRole::ADMIN);

        $this->customer = User::create([
            'name' => 'Rima', 'username' => 'rima', 'email' => 'rima@example.com', 'password' => bcrypt('secret123'),
            'phone' => '1722222222', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $this->customer->assignRole(EnumRole::CUSTOMER);

        Event::fake([SendSmsCode::class]);
        Mail::fake();
    }

    /** An SMS gateway that reports itself switched on, without a real gateway row. */
    private function smsGatewayOn(bool $on = true): void
    {
        $this->app->instance(SmsManagerService::class, new class($on) extends SmsManagerService {
            public function __construct(private bool $on)
            {
            }

            public function gateway(...$args): static
            {
                return $this;
            }

            public function status()
            {
                return $this->on;
            }
        });
    }

    private function login(string $email, string $password, array $headers = []): TestResponse
    {
        $this->freshGuards();

        return $this->postJson('/api/auth/login', ['email' => $email, 'password' => $password], $headers + ['x-api-key' => 'test-key']);
    }

    /** The test app keeps guard users between requests; real requests start from nothing. */
    private function freshGuards(): void
    {
        $this->app['auth']->guard('web')->logout();
        $this->app['auth']->forgetGuards();
    }

    private function codeOf(string $challenge): string
    {
        return Cache::get('staff-login-otp:' . $challenge)['code'];
    }

    private function cookieValue(TestResponse $response, string $name): ?string
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name) {
                return $cookie->getValue();
            }
        }

        return null;
    }

    public function test_a_staff_login_from_a_new_device_gets_a_challenge_not_a_token(): void
    {
        $this->smsGatewayOn();

        $response = $this->login('owner@example.com', 'Str0ng-pass')->assertStatus(202)
            ->assertJsonPath('mfa_required', true)
            ->assertJsonPath('via', 'sms')
            ->assertJsonPath('destination', '•••• 1111');

        $this->assertNull($response->json('token'));
        $this->assertSame(0, PersonalAccessToken::count(), 'no token exists before the code is answered');

        $challenge = $response->json('challenge');
        Event::assertDispatched(SendSmsCode::class, fn($event) => $event->info['phone'] === '1711111111' && $event->info['token'] === $this->codeOf($challenge));
    }

    public function test_the_right_code_signs_in_and_remembers_the_device(): void
    {
        $this->smsGatewayOn();
        $challenge = $this->login('owner@example.com', 'Str0ng-pass')->json('challenge');

        $signedIn = $this->postJson('/api/auth/login/otp', ['challenge' => $challenge, 'token' => $this->codeOf($challenge)], [
            'x-api-key' => 'test-key', AuthCookie::HEADER => '1',
        ])->assertCreated()->assertJsonPath('user.name', 'Owner');

        $token = PersonalAccessToken::first();
        $this->assertSame('staff_token', $token->name);
        $this->assertNotNull($this->cookieValue($signedIn, AuthCookie::NAME));

        // The challenge is spent.
        $this->assertNull(Cache::get('staff-login-otp:' . $challenge));
        $this->postJson('/api/auth/login/otp', ['challenge' => $challenge, 'token' => '000000'], ['x-api-key' => 'test-key'])
            ->assertStatus(422);

        // Same browser next time: password alone.
        $device = $this->cookieValue($signedIn, LoginLock::COOKIE);
        $this->assertNotNull($device);
        $this->withUnencryptedCookie(LoginLock::COOKIE, $device)->login('owner@example.com', 'Str0ng-pass')->assertCreated();
    }

    public function test_five_wrong_codes_end_the_challenge(): void
    {
        $this->smsGatewayOn();
        $challenge = $this->login('owner@example.com', 'Str0ng-pass')->json('challenge');
        $code      = $this->codeOf($challenge);

        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/auth/login/otp', ['challenge' => $challenge, 'token' => '000000'], ['x-api-key' => 'test-key'])->assertStatus(422);
        }
        $this->postJson('/api/auth/login/otp', ['challenge' => $challenge, 'token' => '000000'], ['x-api-key' => 'test-key'])->assertStatus(429);

        // Even the right code is useless now.
        $this->postJson('/api/auth/login/otp', ['challenge' => $challenge, 'token' => $code], ['x-api-key' => 'test-key'])->assertStatus(422);
        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_a_wrong_password_never_sends_a_code(): void
    {
        $this->smsGatewayOn();

        $this->login('owner@example.com', 'wrong-pass')->assertStatus(400);

        Event::assertNotDispatched(SendSmsCode::class);
    }

    public function test_customers_are_not_asked(): void
    {
        $this->smsGatewayOn();

        $this->login('rima@example.com', 'secret123')->assertCreated();

        Event::assertNotDispatched(SendSmsCode::class);
    }

    public function test_the_switch_in_site_settings_turns_it_off(): void
    {
        $this->smsGatewayOn();
        Settings::group('site')->set([StaffLoginOtp::SETTING => Activity::DISABLE]);

        $this->login('owner@example.com', 'Str0ng-pass')->assertCreated();

        $this->artisan('security:mfa', ['state' => 'on'])->assertSuccessful();
        $this->login('owner@example.com', 'Str0ng-pass')->assertStatus(202);
    }

    public function test_without_an_sms_gateway_the_code_goes_by_email(): void
    {
        $this->smsGatewayOn(false);

        $response = $this->login('owner@example.com', 'Str0ng-pass')->assertStatus(202)
            ->assertJsonPath('via', 'email')
            ->assertJsonPath('destination', 'o•••@example.com');

        $code = $this->codeOf($response->json('challenge'));
        Mail::assertSent(StaffLoginCode::class, fn(StaffLoginCode $mail) => $mail->code === $code && $mail->hasTo('owner@example.com'));
        Event::assertNotDispatched(SendSmsCode::class);
    }

    public function test_with_no_way_to_send_a_code_the_password_stands_alone(): void
    {
        $this->smsGatewayOn(false);
        $this->admin->update(['email' => null]);

        $this->freshGuards();
        $this->postJson('/api/auth/login', ['phone' => '1711111111', 'country_code' => '+880', 'password' => 'Str0ng-pass'], ['x-api-key' => 'test-key'])
            ->assertCreated();
    }

    public function test_the_code_can_be_sent_again_a_few_times(): void
    {
        $this->smsGatewayOn();
        $challenge = $this->login('owner@example.com', 'Str0ng-pass')->json('challenge');

        $this->postJson('/api/auth/login/otp/resend', ['challenge' => $challenge], ['x-api-key' => 'test-key'])->assertOk();
        $this->postJson('/api/auth/login/otp/resend', ['challenge' => $challenge], ['x-api-key' => 'test-key'])->assertOk();
        // Three sends in all (the first login counts); OtpSendLimit also caps SMS per number.
        $this->postJson('/api/auth/login/otp/resend', ['challenge' => $challenge], ['x-api-key' => 'test-key'])->assertStatus(429);

        Event::assertDispatchedTimes(SendSmsCode::class, 3);
    }

    public function test_an_expired_challenge_is_refused(): void
    {
        $this->smsGatewayOn();
        $challenge = $this->login('owner@example.com', 'Str0ng-pass')->json('challenge');
        $code      = $this->codeOf($challenge);

        $this->travel(11)->minutes();

        $this->postJson('/api/auth/login/otp', ['challenge' => $challenge, 'token' => $code], ['x-api-key' => 'test-key'])->assertStatus(422);
        $this->postJson('/api/auth/login/otp', ['challenge' => 'not-a-challenge', 'token' => $code], ['x-api-key' => 'test-key'])->assertStatus(422);
    }

    public function test_a_default_password_is_let_in_but_flagged(): void
    {
        $this->smsGatewayOn();
        $this->admin->update(['password' => bcrypt('123456')]);

        $challenge = $this->login('owner@example.com', '123456')->assertStatus(202)->json('challenge');

        $this->postJson('/api/auth/login/otp', ['challenge' => $challenge, 'token' => $this->codeOf($challenge)], ['x-api-key' => 'test-key'])
            ->assertCreated()
            ->assertJsonPath('weak_password', true);

        $this->login('rima@example.com', 'secret123')->assertCreated()->assertJsonPath('weak_password', false);
    }
}
