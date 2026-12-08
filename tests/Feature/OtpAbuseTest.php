<?php

namespace Tests\Feature;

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
 * The OTP endpoints a stranger can reach: guessing a code through the guest
 * claim, and making the shop send SMS or email to numbers that have no
 * account.
 */
class OtpAbuseTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '1712345678';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.api_key'                 => 'test-key',
            'services.meta_pixel.token'   => null,
            'services.tiktok_pixel.token' => null,
        ]);
        Http::fake();
        Event::fake([SendSmsCode::class, SendEmailCode::class]);

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Settings::group('otp')->set(['otp_type' => OtpType::SMS, 'otp_digit_limit' => 4, 'otp_expire_time' => 10]);
    }

    private function guest(): User
    {
        $guest = User::create([
            'name' => 'Nusrat', 'username' => 'nusrat' . uniqid(), 'phone' => self::PHONE, 'country_code' => '+880',
            'is_guest' => Ask::YES, 'status' => Status::ACTIVE, 'password' => bcrypt('x'),
        ]);
        $guest->assignRole(EnumRole::CUSTOMER);

        return $guest;
    }

    private function code(string $token, string $countryCode = '+880'): void
    {
        DB::table('otps')->insert(['phone' => self::PHONE, 'code' => $countryCode, 'token' => $token, 'created_at' => now()]);
    }

    private function claim(string $token, string $ip): \Illuminate\Testing\TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->withHeaders(['x-api-key' => 'test-key'])
            ->postJson('/api/auth/guest/claim', [
                'phone' => self::PHONE, 'country_code' => '+880', 'token' => $token, 'password' => 'new-secret',
            ]);
    }

    /**
     * The claim used to check the code itself and return before the
     * per-number guess counter ever ran, so only the per-IP limit stood
     * between a 4-digit code and anyone with a few hundred addresses.
     */
    public function test_wrong_claim_codes_count_against_the_number_from_any_address(): void
    {
        $guest = $this->guest();
        $this->code('4821');

        for ($i = 1; $i <= 5; $i++) {
            $this->claim('0000', '203.0.113.' . $i)
                ->assertStatus(422)
                ->assertJsonPath('message', trans('all.message.code_is_invalid'));
        }

        $this->claim('4821', '203.0.113.99')
            ->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.otp_too_many_attempts'));

        $this->assertSame(Ask::YES, (int) $guest->fresh()->is_guest);
    }

    public function test_the_right_claim_code_still_turns_the_guest_into_a_customer(): void
    {
        $guest = $this->guest();
        $this->code('4821');

        $this->claim('4821', '203.0.113.1')->assertCreated()->assertJsonStructure(['token']);

        $guest->refresh();
        $this->assertSame(Ask::NO, (int) $guest->is_guest);
        $this->assertTrue(Hash::check('new-secret', $guest->password));
        $this->assertSame(0, DB::table('otps')->count());
    }

    public function test_a_code_sent_under_another_country_code_does_not_claim(): void
    {
        $guest = $this->guest();
        $this->code('4821', '+1');

        $this->claim('4821', '203.0.113.1')
            ->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.code_is_invalid'));

        $this->assertSame(Ask::YES, (int) $guest->fresh()->is_guest);
    }

    public function test_the_reset_screens_resend_refuses_a_number_without_an_account(): void
    {
        $this->guest();

        // A guest row is not an account: there is no password to reset.
        foreach ([self::PHONE, '1999999999'] as $phone) {
            $this->withHeaders(['x-api-key' => 'test-key'])
                ->postJson('/api/auth/forgot-password/otp-phone', ['phone' => $phone, 'country_code' => '+880'])
                ->assertStatus(422);
        }

        Event::assertNotDispatched(SendSmsCode::class);
        $this->assertSame(0, DB::table('otps')->count());
    }

    public function test_the_reset_screens_resend_still_reaches_a_registered_number(): void
    {
        $user = User::create([
            'name' => 'Rima', 'username' => 'rima', 'email' => 'rima@example.com', 'password' => bcrypt('secret123'),
            'phone' => '1711111111', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $user->assignRole(EnumRole::CUSTOMER);

        $this->withHeaders(['x-api-key' => 'test-key'])
            ->postJson('/api/auth/forgot-password/otp-phone', ['phone' => '1711111111', 'country_code' => '+880'])
            ->assertOk();

        Event::assertDispatchedTimes(SendSmsCode::class, 1);
    }

    public function test_the_reset_screens_email_resend_refuses_an_unknown_address(): void
    {
        $this->withHeaders(['x-api-key' => 'test-key'])
            ->postJson('/api/auth/forgot-password/otp-email', ['email' => 'stranger@example.com'])
            ->assertStatus(422);

        Event::assertNotDispatched(SendEmailCode::class);
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
    }
}
