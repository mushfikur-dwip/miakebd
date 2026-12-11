<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\DiscountType;
use App\Enums\Status;
use App\Models\Coupon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * GET frontend/coupon is asked on every cart visit of a shopper who has no
 * session yet - the coupon box is mounted for them now so they can see what is
 * on offer - and the answer reads no user at all: Coupon::all() filtered by
 * today's date, formatted with the shop's own currency settings. The same words
 * for every anonymous visitor, so it is cached for a minute like the rest of
 * the catalogue, and NOT shared: a signed-in customer's request goes to the
 * database and is never stored.
 */
class CouponListCacheTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);

        Coupon::create([
            'name' => 'First purchase', 'code' => 'SUGLOW', 'discount' => 10,
            'discount_type' => DiscountType::PERCENTAGE, 'minimum_order' => 0,
            'maximum_discount' => 1000, 'limit_per_user' => 1,
            'start_date' => now()->subDay(), 'end_date' => now()->addDay(),
        ]);
    }

    private function coupons(array $headers = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($headers)->getJson('/api/frontend/coupon');
    }

    public function test_a_second_anonymous_cart_visit_is_served_without_the_database(): void
    {
        $this->coupons()->assertOk()->assertHeader('X-Cache', 'MISS');

        DB::enableQueryLog();
        $second = $this->coupons()->assertOk()->assertHeader('X-Cache', 'HIT');

        $this->assertCount(0, DB::getQueryLog());
        $this->assertStringContainsString('SUGLOW', $second->getContent());
    }

    /** A signed-in customer's list may differ, so their request is never stored. */
    public function test_a_request_with_a_bearer_token_is_never_stored(): void
    {
        $customer = User::create([
            'name' => 'Rima', 'username' => 'rima', 'phone' => '1711111111', 'country_code' => '+880',
            'is_guest' => Ask::NO, 'status' => Status::ACTIVE, 'password' => bcrypt('secret123'),
        ]);
        $headers = ['Authorization' => 'Bearer ' . $customer->createToken('auth_token')->plainTextToken];

        $signedIn = $this->coupons($headers)->assertOk();
        $this->assertFalse($signedIn->headers->has('X-Cache'), 'not read from and not written to the cache');

        // withHeaders() keeps the Authorization header for the rest of the
        // test, and the next visitor is a different browser.
        $this->flushHeaders();

        $this->coupons()->assertOk()->assertHeader('X-Cache', 'MISS', 'the signed-in answer was not stored');
    }
}
