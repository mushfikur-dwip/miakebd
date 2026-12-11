<?php

namespace Tests\Feature;

use App\Enums\OtpType;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Five wrong codes is all one phone number gets, whatever address they come
 * from - the route throttles are per IP and a code is only four digits. The
 * counter was keyed on the phone field exactly as typed, though, while every
 * other limiter in the shop keys on the normalised number: writing the same
 * number another way (a leading zero, the country code in the field) bought
 * a fresh five guesses. The key now goes through OtpSendLimit::destination,
 * the way the SMS allowance already does.
 */
class OtpVerifyAttemptKeyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.api_key' => 'test-key']);
        Settings::group('otp')->set(['otp_type' => OtpType::SMS, 'otp_digit_limit' => 4, 'otp_expire_time' => 10]);

        DB::table('otps')->insert(['phone' => '1712345678', 'code' => '+880', 'token' => '4821', 'created_at' => now()]);
    }

    private function verify(string $phone, string $token, string $ip): \Illuminate\Testing\TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/auth/forgot-password/verify-phone', [
                'phone' => $phone, 'country_code' => '+880', 'token' => $token,
            ], ['x-api-key' => 'test-key']);
    }

    public function test_the_same_number_written_another_way_shares_the_five_guesses(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->verify('1712345678', '0000', '203.0.113.' . $i)
                ->assertStatus(422)
                ->assertJsonPath('message', trans('all.message.code_is_invalid'));
        }

        $this->verify('01712345678', '0000', '203.0.113.90')
            ->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.otp_too_many_attempts'));

        $this->verify('8801712345678', '0000', '203.0.113.91')
            ->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.otp_too_many_attempts'));
    }

    /** A different number keeps its own five guesses. */
    public function test_another_number_is_not_caught_by_it(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->verify('1712345678', '0000', '203.0.113.' . $i)->assertStatus(422);
        }

        $this->verify('1799999999', '0000', '203.0.113.92')
            ->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.code_is_invalid'));
    }

    /** The right code still verifies, and the counter is cleared by it. */
    public function test_the_right_code_still_verifies(): void
    {
        $this->verify('1712345678', '0000', '203.0.113.1')->assertStatus(422);

        $this->verify('1712345678', '4821', '203.0.113.2')->assertOk()->assertJsonPath('status', true);
    }
}
