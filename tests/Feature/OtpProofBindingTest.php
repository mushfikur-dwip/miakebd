<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\OtpType;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Events\SendEmailCode;
use App\Events\SendSmsCode;
use App\Models\User;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Verifying a code used to flip one flag on the number's row, and the steps
 * after it - the signup's register and login-verify, the password reset -
 * looked only at that flag. So between the owner verifying and the row being
 * consumed, any other session that knew the phone number (or email) could
 * register the account under its own password, take the login token, or set
 * a new password. The verify step now hands the verifying browser a one-time
 * proof, every later step demands it, and the last step consumes it.
 */
class OtpProofBindingTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '1712345678';
    private const EMAIL = 'rima@example.com';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.api_key' => 'test-key', 'services.meta_pixel.token' => null, 'services.tiktok_pixel.token' => null]);
        Http::fake();
        Event::fake([SendSmsCode::class, SendEmailCode::class]);

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Settings::group('otp')->set(['otp_type' => OtpType::SMS, 'otp_digit_limit' => 4, 'otp_expire_time' => 10]);
        Settings::group('site')->set(['site_phone_verification' => Activity::ENABLE, 'site_email_verification' => Activity::ENABLE]);
    }

    private function api(): static
    {
        // The test app keeps a guard's resolved user between requests.
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['x-api-key' => 'test-key']);
    }

    private function customer(): User
    {
        $user = User::create([
            'name' => 'Rima', 'username' => 'rima', 'email' => self::EMAIL, 'password' => bcrypt('secret123'),
            'phone' => self::PHONE, 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $user->assignRole(EnumRole::CUSTOMER);

        return $user;
    }

    /** The SMS code, as otpPhone() stores it. */
    private function smsCode(string $code = '4821'): void
    {
        DB::table('otps')->insert(['phone' => self::PHONE, 'code' => '+880', 'token' => $code, 'created_at' => now()]);
    }

    private function emailCode(string $code = '4821'): void
    {
        DB::table('password_reset_tokens')->insert(['email' => self::EMAIL, 'token' => $code, 'created_at' => now()]);
    }

    private function phone(array $extra = []): array
    {
        return $extra + ['phone' => self::PHONE, 'country_code' => '+880'];
    }

    /** The owner types the code on the verify screen and gets the proof back. */
    private function verify(string $url, array $payload): string
    {
        $proof = $this->api()->postJson($url, $payload)->assertOk()->json('proof');

        $this->assertIsString($proof, 'the verify step hands out a proof');
        $this->assertGreaterThanOrEqual(32, strlen($proof));

        return $proof;
    }

    private function loginVerify(array $payload): \Illuminate\Testing\TestResponse
    {
        return $this->api()->postJson('/api/auth/signup/login-verify', $payload);
    }

    private function reset(array $payload): \Illuminate\Testing\TestResponse
    {
        return $this->api()->postJson('/api/auth/forgot-password/reset-password', $payload + [
            'password' => 'brand-new-1', 'password_confirmation' => 'brand-new-1',
        ]);
    }

    // ---- signup -------------------------------------------------------------

    public function test_another_session_cannot_take_the_login_token_after_the_owner_verifies(): void
    {
        $this->customer();
        $this->smsCode();
        $proof = $this->verify('/api/auth/signup/verify-phone', $this->phone(['token' => '4821']));

        // Knows the number, holds no proof.
        $this->loginVerify($this->phone())->assertStatus(422);
        $this->loginVerify($this->phone(['proof' => 'a-guess']))->assertStatus(422);

        // The browser that typed the code.
        $this->loginVerify($this->phone(['proof' => $proof]))->assertCreated()->assertJsonStructure(['token']);
    }

    public function test_the_proof_logs_in_once(): void
    {
        $this->customer();
        $this->smsCode();
        $proof = $this->verify('/api/auth/signup/verify-phone', $this->phone(['token' => '4821']));

        $this->loginVerify($this->phone(['proof' => $proof]))->assertCreated();
        $this->loginVerify($this->phone(['proof' => $proof]))->assertStatus(422);

        $this->assertSame(0, DB::table('otps')->count());
    }

    public function test_registering_the_account_needs_the_proof_as_well(): void
    {
        $this->smsCode();
        $proof  = $this->verify('/api/auth/signup/verify-phone', $this->phone(['token' => '4821']));
        $signup = $this->phone(['name' => 'Rima', 'email' => self::EMAIL, 'password' => 'secret123']);

        // Someone racing the owner between verify and register.
        $this->api()->postJson('/api/auth/signup/register', array_replace($signup, ['email' => 'thief@example.com', 'password' => 'thief-pass']))
            ->assertStatus(422);
        $this->assertSame(0, User::count());

        $this->api()->postJson('/api/auth/signup/register', $signup + ['proof' => $proof])->assertOk();
        $this->assertTrue(Hash::check('secret123', User::where('email', self::EMAIL)->sole()->password));

        // The proof is still good for the login that follows registration.
        $this->loginVerify($this->phone(['proof' => $proof]))->assertCreated();
    }

    public function test_the_email_code_is_bound_the_same_way(): void
    {
        $this->customer();
        $this->emailCode();
        $proof = $this->verify('/api/auth/signup/verify-email', ['email' => self::EMAIL, 'token' => '4821']);

        $this->loginVerify(['email' => self::EMAIL])->assertStatus(422);
        $this->loginVerify(['email' => self::EMAIL, 'proof' => $proof])->assertCreated();
        $this->loginVerify(['email' => self::EMAIL, 'proof' => $proof])->assertStatus(422);
    }

    // ---- password reset -----------------------------------------------------

    public function test_a_password_reset_needs_the_proof_from_this_browsers_verification(): void
    {
        $user = $this->customer();
        $this->smsCode();
        $proof = $this->verify('/api/auth/forgot-password/verify-phone', $this->phone(['token' => '4821']));

        $this->reset($this->phone())->assertStatus(422);
        $this->reset($this->phone(['proof' => 'a-guess']))->assertStatus(422);
        $this->assertTrue(Hash::check('secret123', $user->fresh()->password));

        $this->reset($this->phone(['proof' => $proof]))->assertCreated();
        $this->assertTrue(Hash::check('brand-new-1', $user->fresh()->password));

        // Consumed: the same proof cannot reset the password again.
        $this->reset($this->phone(['proof' => $proof, 'password' => 'another-1', 'password_confirmation' => 'another-1']))
            ->assertStatus(422);
        $this->assertTrue(Hash::check('brand-new-1', $user->fresh()->password));
    }

    public function test_an_email_password_reset_needs_the_proof_too(): void
    {
        $user = $this->customer();
        $this->emailCode();
        $proof = $this->verify('/api/auth/forgot-password/verify-email', ['email' => self::EMAIL, 'token' => '4821']);

        $this->reset(['email' => self::EMAIL])->assertStatus(422);
        $this->assertTrue(Hash::check('secret123', $user->fresh()->password));

        $this->reset(['email' => self::EMAIL, 'proof' => $proof])->assertCreated();
        $this->assertTrue(Hash::check('brand-new-1', $user->fresh()->password));
    }
}
