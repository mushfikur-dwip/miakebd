<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OtpType;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Events\SendSmsCode;
use App\Models\User;
use App\Support\LoginLock;
use App\Support\OtpProof;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Recovering a password with an SMS code marked that browser a device the
 * account signs in from, for ninety days - staff included. So one code read
 * off a staff phone switched the staff second step off for the attacker's
 * machine for good: even after the owner changed the password back, that
 * browser needed the password alone and sat in the relaxed lock bucket.
 * A code is not the same assurance as password + code, so staff accounts are
 * not remembered here. Customers still are.
 */
class StaffResetDeviceTrustTest extends TestCase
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

        Event::fake([SendSmsCode::class]);
        Mail::fake();

        $this->admin = $this->account('owner', '1711111111', EnumRole::ADMIN);
        $this->customer = $this->account('rima', '1722222222', EnumRole::CUSTOMER);
    }

    private function account(string $slug, string $phone, int $role): User
    {
        $user = User::create([
            'name' => $slug, 'username' => $slug, 'email' => $slug . '@example.com', 'password' => bcrypt('Str0ng-pass'),
            'phone' => $phone, 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $user->assignRole($role);

        return $user;
    }

    /** The row the verify-phone step leaves behind, plus the proof it handed the browser. */
    private function verifiedCode(User $user): string
    {
        $proof = OtpProof::issue();

        DB::table('otps')->insert([
            'phone'       => $user->phone,
            'code'        => $user->country_code,
            'token'       => '4821',
            'is_verified' => Ask::YES,
            OtpProof::FIELD => OtpProof::hash($proof),
            'created_at'  => now(),
        ]);

        return $proof;
    }

    private function reset(User $user, string $password): TestResponse
    {
        $this->freshGuards();

        return $this->postJson('/api/auth/forgot-password/reset-password', [
            'phone'                 => $user->phone,
            'country_code'          => $user->country_code,
            'proof'                 => $this->verifiedCode($user),
            'password'              => $password,
            'password_confirmation' => $password,
        ], ['x-api-key' => 'test-key']);
    }

    private function loginVerify(User $user): TestResponse
    {
        $this->freshGuards();

        return $this->postJson('/api/auth/signup/login-verify', [
            'phone'        => $user->phone,
            'country_code' => $user->country_code,
            'proof'        => $this->verifiedCode($user),
        ], ['x-api-key' => 'test-key']);
    }

    private function freshGuards(): void
    {
        $this->app['auth']->guard('web')->logout();
        $this->app['auth']->forgetGuards();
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

    public function test_a_staff_reset_by_code_does_not_remember_the_browser(): void
    {
        $response = $this->reset($this->admin, 'New-pass-1')->assertCreated();

        $this->assertNull($this->cookieValue($response, LoginLock::COOKIE));
    }

    public function test_the_browser_that_reset_a_staff_password_still_meets_the_code_step(): void
    {
        $device = $this->cookieValue($this->reset($this->admin, 'New-pass-1')->assertCreated(), LoginLock::COOKIE);

        $this->freshGuards();
        $this->withUnencryptedCookie(LoginLock::COOKIE, (string) $device)
            ->postJson('/api/auth/login', ['email' => 'owner@example.com', 'password' => 'New-pass-1'], ['x-api-key' => 'test-key'])
            ->assertStatus(202)
            ->assertJsonPath('mfa_required', true);
    }

    public function test_a_staff_login_verify_by_code_does_not_remember_the_browser_either(): void
    {
        $response = $this->loginVerify($this->admin)->assertCreated();

        $this->assertNull($this->cookieValue($response, LoginLock::COOKIE));
    }

    /** Shoppers are never asked for a code, so their reset still remembers the browser. */
    public function test_a_customer_reset_still_remembers_the_browser(): void
    {
        $response = $this->reset($this->customer, 'New-pass-1')->assertCreated();

        $this->assertNotNull($this->cookieValue($response, LoginLock::COOKIE));
    }
}
