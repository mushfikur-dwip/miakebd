<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\OtpType;
use App\Enums\PaymentStatus;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Events\SendEmailCode;
use App\Events\SendSmsCode;
use App\Models\Order;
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
 * Signing up with a phone number that already had a guest-checkout account
 * "upgraded" that guest row: the new email and password were written onto
 * it and its order history came along. With phone verification switched off
 * nothing proved the number was the signer's, so anyone who knew a customer's
 * number could take their guest account and read their orders. A guest row is
 * only merged into a signup when the number was proven by code.
 */
class GuestSignupTakeoverTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '1712345678';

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
        Settings::group('site')->set(['site_phone_verification' => Activity::DISABLE, 'site_email_verification' => Activity::DISABLE]);
    }

    private function guestWithAnOrder(): User
    {
        $guest = User::create([
            'name' => 'Nusrat', 'username' => 'nusrat' . uniqid(), 'phone' => self::PHONE, 'country_code' => '+880',
            'is_guest' => Ask::YES, 'status' => Status::ACTIVE, 'password' => bcrypt('x'),
        ]);
        $guest->assignRole(EnumRole::CUSTOMER);

        Order::create([
            'user_id' => $guest->id, 'order_type' => OrderType::DELIVERY, 'subtotal' => 1000, 'total' => 1120,
            'discount' => 0, 'tax' => 0, 'shipping_charge' => 120, 'status' => OrderStatus::PENDING,
            'payment_status' => PaymentStatus::UNPAID, 'source' => 5, 'payment_method' => 1, 'active' => Ask::YES,
            'order_datetime' => now(),
        ]);

        return $guest;
    }

    private function register(array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(['x-api-key' => 'test-key'])->postJson('/api/auth/signup/register', $extra + [
            'name' => 'Someone Else', 'email' => 'thief@example.com', 'phone' => self::PHONE, 'country_code' => '+880',
            'password' => 'thief-pass',
        ]);
    }

    public function test_a_signup_with_a_guests_number_does_not_take_over_the_guest_account(): void
    {
        $guest = $this->guestWithAnOrder();

        $this->register()->assertOk();

        $guest->refresh();
        $this->assertSame(Ask::YES, (int) $guest->is_guest, 'the guest row is left as it was');
        $this->assertFalse(Hash::check('thief-pass', $guest->password));
        $this->assertSame((int) $guest->id, (int) Order::sole()->user_id, 'the orders stay with the guest');

        $account = User::notGuest()->where('email', 'thief@example.com')->sole();
        $this->assertNotSame((int) $guest->id, (int) $account->id, 'the signup gets an account of its own');
    }

    public function test_a_number_proven_by_code_still_upgrades_the_guest_account(): void
    {
        Settings::group('site')->set(['site_phone_verification' => Activity::ENABLE]);
        $guest = $this->guestWithAnOrder();
        DB::table('otps')->insert(['phone' => self::PHONE, 'code' => '+880', 'token' => '4821', 'created_at' => now()]);

        $proof = $this->withHeaders(['x-api-key' => 'test-key'])
            ->postJson('/api/auth/signup/verify-phone', ['phone' => self::PHONE, 'country_code' => '+880', 'token' => '4821'])
            ->assertOk()->json('proof');

        $this->register(['name' => 'Nusrat', 'email' => 'nusrat@example.com', 'password' => 'secret123', 'proof' => $proof])->assertOk();

        $guest->refresh();
        $this->assertSame(Ask::NO, (int) $guest->is_guest);
        $this->assertSame('nusrat@example.com', $guest->email);
        $this->assertTrue(Hash::check('secret123', $guest->password));
        $this->assertSame((int) $guest->id, (int) Order::sole()->user_id);
        $this->assertSame(1, User::count(), 'no second account');
    }
}
