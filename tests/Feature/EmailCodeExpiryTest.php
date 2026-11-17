<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OtpType;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Email codes were never aged out at the verify step: the row flipped to
 * verified and a proof was handed out however old the code was. The phone
 * path has always checked. Only the later steps refused, so an abandoned
 * reset still advanced the screen - and register() stamps email_verified_at
 * from nothing but a verified row.
 */
class EmailCodeExpiryTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'rima@example.com';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.api_key' => 'test-key']);
        Settings::group('otp')->set(['otp_type' => OtpType::EMAIL, 'otp_digit_limit' => 4, 'otp_expire_time' => 10]);
    }

    private function code(int $minutesAgo): void
    {
        DB::table('password_reset_tokens')->insert([
            'email' => self::EMAIL, 'token' => '4821', 'created_at' => now()->subMinutes($minutesAgo),
        ]);
    }

    private function verify(): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/auth/forgot-password/verify-email', [
            'email' => self::EMAIL, 'token' => '4821',
        ], ['x-api-key' => 'test-key']);
    }

    public function test_an_email_code_past_its_expiry_is_refused(): void
    {
        $this->code(2 * 24 * 60);

        $this->verify()->assertStatus(422)->assertJsonPath('message', trans('all.message.code_is_expired'));

        $row = DB::table('password_reset_tokens')->where('email', self::EMAIL)->first();
        $this->assertSame(Ask::NO, (int) $row->is_verified);
        $this->assertNull($row->proof);
    }

    public function test_a_fresh_email_code_still_verifies(): void
    {
        $this->code(2);

        $this->verify()->assertOk()->assertJsonPath('status', true);

        $this->assertSame(Ask::YES, (int) DB::table('password_reset_tokens')->where('email', self::EMAIL)->value('is_verified'));
    }
}
