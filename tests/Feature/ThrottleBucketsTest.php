<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OtpType;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Events\SendSmsCode;
use App\Models\User;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Laravel keys a numbered throttle ('throttle:10,1') on the visitor alone -
 * their IP, or their user id once signed in - with nothing from the route. So
 * every unnamed limit on the site shared one counter, confirmed on the live
 * site on 2026-10-20: /api/refresh-token and /api/auth/login counted down
 * 9, 8, 7, 6 together. The tracking calls a shopper fires while browsing spent
 * the 10 a minute meant for placing an order, and an OTP request was counted
 * twice (once by its group's limit, once by its own).
 */
class ThrottleBucketsTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.api_key'                  => 'test-key',
            'services.meta_pixel.token'    => null,
            'services.tiktok_pixel.token'  => null,
        ]);
        Http::fake();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Settings::group('otp')->set(['otp_type' => OtpType::SMS, 'otp_digit_limit' => 4, 'otp_expire_time' => 10]);

        $this->customer = User::create([
            'name' => 'Rima', 'username' => 'rima', 'email' => 'rima@example.com', 'password' => bcrypt('secret123'),
            'phone' => '1711111111', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $this->customer->assignRole(EnumRole::CUSTOMER);
    }

    public function test_every_numbered_throttle_names_its_own_bucket(): void
    {
        $limitsByBucket = [];

        foreach (Route::getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $middleware) {
                if (!is_string($middleware) || !str_starts_with($middleware, 'throttle:')) {
                    continue;
                }

                $where = implode('|', $route->methods()) . ' /' . $route->uri();
                $args  = explode(',', substr($middleware, strlen('throttle:')));

                if (count($args) === 1) {
                    $this->assertNotNull(RateLimiter::limiter($args[0]), "{$where}: '{$middleware}' names no defined limiter.");
                    continue;
                }

                $this->assertCount(3, $args, "{$where}: '{$middleware}' has no bucket name, so it shares one counter with every other unnamed limit.");

                $bucket = trim($args[2]);
                $limits = $args[0] . ',' . $args[1];
                $this->assertNotSame('', $bucket, "{$where}: '{$middleware}' has an empty bucket name.");

                // One name, one limit. A name reused with different numbers
                // would be two limits sharing a counter again.
                $this->assertSame($limits, $limitsByBucket[$bucket] ??= $limits, "Bucket '{$bucket}' is used with two different limits.");
            }
        }

        $this->assertNotEmpty($limitsByBucket);
    }

    public function test_the_abuse_prone_endpoints_are_throttled(): void
    {
        $expected = [
            'POST api/auth/login', 'POST api/auth/signup/otp-phone', 'POST api/auth/signup/verify-phone',
            'POST api/auth/signup/register', 'POST api/auth/forgot-password/otp-phone',
            'POST api/auth/forgot-password/verify-phone', 'POST api/auth/forgot-password/reset-password',
            'POST api/auth/guest/start', 'POST api/auth/guest/send-otp', 'POST api/auth/guest/claim',
            'POST api/refresh-token', 'PUT api/profile/change-password', 'POST api/profile/change-image',
            'POST api/profile', 'POST api/frontend/order', 'POST api/frontend/coupon/coupon-checking',
            'POST api/frontend/address', 'POST api/frontend/subscriber', 'POST api/frontend/track',
            'POST api/frontend/product-review', 'POST api/frontend/rate/{order}/{token}', 'GET api/admin/dashboard/total-sales',
        ];

        foreach ($expected as $endpoint) {
            [$method, $uri] = explode(' ', $endpoint);
            $route = Route::getRoutes()->match(\Illuminate\Http\Request::create('/' . $uri, $method));

            $throttles = array_filter($route->gatherMiddleware(), fn($m) => is_string($m) && str_starts_with($m, 'throttle:'));
            $this->assertNotEmpty($throttles, "{$endpoint} has no rate limit.");
        }
    }

    public function test_browsing_does_not_spend_a_signed_in_shoppers_order_budget(): void
    {
        Sanctum::actingAs($this->customer);

        // A shopper looking at a dozen products and adding a few to the cart
        // within a minute: each fires a tracking call.
        for ($i = 0; $i < 15; $i++) {
            $this->assertNotSame(429, $this->postJson('/api/frontend/track', [])->status());
        }

        // Refused for the empty body, not for the browsing above.
        $this->postJson('/api/frontend/order', [])->assertStatus(422);
        $this->assertNotSame(429, $this->postJson('/api/frontend/coupon/coupon-checking', [])->status());
    }

    public function test_browsing_does_not_lock_a_visitor_out_of_logging_in(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $this->assertNotSame(429, $this->postJson('/api/frontend/track', [])->status());
        }

        $this->withHeaders(['x-api-key' => 'test-key'])
            ->postJson('/api/auth/login', ['email' => 'rima@example.com', 'password' => 'wrong-password'])
            ->assertStatus(400);
    }

    public function test_an_otp_request_counts_once_against_its_limit(): void
    {
        Event::fake([SendSmsCode::class]);

        // The route allows 5 a minute. Counted twice, the third was refused.
        for ($i = 0; $i < 5; $i++) {
            $this->withHeaders(['x-api-key' => 'test-key'])
                ->postJson('/api/auth/signup/otp-phone', ['phone' => '171200000' . $i, 'country_code' => '+880'])
                ->assertOk();
        }

        $this->withHeaders(['x-api-key' => 'test-key'])
            ->postJson('/api/auth/signup/otp-phone', ['phone' => '1712000009', 'country_code' => '+880'])
            ->assertStatus(429);
    }

    public function test_the_limits_still_apply_within_their_own_bucket(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->withHeaders(['x-api-key' => 'test-key'])
                ->postJson('/api/auth/login', ['email' => 'rima@example.com', 'password' => 'wrong-password'])
                ->assertStatus(400);
        }

        $this->withHeaders(['x-api-key' => 'test-key'])
            ->postJson('/api/auth/login', ['email' => 'rima@example.com', 'password' => 'secret123'])
            ->assertStatus(429);
    }

    public function test_changing_the_password_is_throttled_per_account(): void
    {
        Sanctum::actingAs($this->customer);

        for ($i = 0; $i < 5; $i++) {
            $this->putJson('/api/profile/change-password', [
                'old_password' => 'guess-' . $i, 'new_password' => 'taken-over', 'confirm_password' => 'taken-over',
            ], ['x-api-key' => 'test-key'])->assertStatus(422);
        }

        $this->putJson('/api/profile/change-password', [
            'old_password' => 'secret123', 'new_password' => 'taken-over', 'confirm_password' => 'taken-over',
        ], ['x-api-key' => 'test-key'])->assertStatus(429);

        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('secret123', $this->customer->fresh()->password));
    }
}
