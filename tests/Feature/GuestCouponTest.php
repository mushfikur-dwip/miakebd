<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\DiscountType;
use App\Enums\OrderType;
use App\Enums\Role as EnumRole;
use App\Enums\ShippingMethod;
use App\Enums\Status;
use App\Models\Address;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderArea;
use App\Models\Product;
use App\Models\Stock;
use App\Models\User;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The shop's rule (2026-10-21): a guest at checkout can SEE the coupon box,
 * but a code is used only from an account - the guest creates one in one
 * click (an SMS code) and the code then applies. limit_per_user is counted per
 * user row and every guest checkout is a new row, so a guest-applied code
 * would have no limit at all.
 *
 * The storefront only shows the way; these pin the server, which is what
 * actually refuses.
 */
class GuestCouponTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;
    private Coupon $coupon;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Settings::group('shipping_setup')->set([
            'shipping_setup_method'                 => ShippingMethod::AREA_WISE,
            'shipping_setup_flat_rate_wise_cost'    => 130,
            'shipping_setup_area_wise_default_cost' => 120,
        ]);
        OrderArea::create(['country' => 'Bangladesh', 'state' => 'Dhaka', 'shipping_cost' => 95, 'status' => Status::ACTIVE]);

        $this->product = Product::create([
            'name' => 'Lip oil', 'slug' => 'lip-oil', 'sku' => 'LIP1', 'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES,
            'buying_price' => 100, 'selling_price' => 500, 'variation_price' => 500, 'maximum_purchase_quantity' => 100,
        ]);
        Stock::create([
            'product_id' => $this->product->id, 'outlet_id' => null, 'model_type' => Product::class,
            'model_id' => $this->product->id, 'item_type' => Product::class, 'item_id' => $this->product->id,
            'quantity' => 500, 'status' => Status::ACTIVE,
        ]);

        $this->coupon = Coupon::create([
            'name' => 'First purchase', 'code' => 'SUGLOW', 'discount' => 10, 'discount_type' => DiscountType::PERCENTAGE,
            'minimum_order' => 0, 'maximum_discount' => 1000, 'limit_per_user' => 1,
            'start_date' => now()->subDay(), 'end_date' => now()->addDay(),
        ]);
    }

    private function user(bool $guest): User
    {
        $user = User::create([
            'name' => 'Nusrat', 'username' => 'nusrat' . uniqid(), 'email' => $guest ? null : 'nusrat@example.com',
            'password' => bcrypt('secret123'), 'phone' => '1712345678', 'country_code' => '+880',
            'is_guest' => $guest ? Ask::YES : Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $user->assignRole(EnumRole::CUSTOMER);

        return $user;
    }

    private function check(): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/frontend/coupon/coupon-checking', ['code' => 'SUGLOW', 'total' => 1000]);
    }

    public function test_a_guest_cannot_apply_a_coupon(): void
    {
        Sanctum::actingAs($this->user(true));

        $response = $this->check();

        $response->assertStatus(422);
        $this->assertStringContainsString(trans('all.message.coupon_requires_account'), $response->getContent());
    }

    // The box is only the storefront's side; a crafted order must not get
    // round it either.
    public function test_a_guest_order_cannot_carry_a_coupon(): void
    {
        $guest = $this->user(true);
        $address = Address::create([
            'user_id' => $guest->id, 'full_name' => 'Nusrat', 'phone' => '1712345678', 'country_code' => '+880',
            'country' => 'Bangladesh', 'state' => 'Dhaka', 'address' => 'House 1',
        ]);
        Sanctum::actingAs($guest);

        $this->postJson('/api/frontend/order', [
            'subtotal' => 1000, 'discount' => 100, 'tax' => 0, 'shipping_charge' => 95, 'total' => 995,
            'order_type' => OrderType::DELIVERY, 'shipping_id' => $address->id, 'billing_id' => $address->id,
            'outlet_id' => null, 'coupon_id' => $this->coupon->id, 'source' => 5, 'payment_method' => 1,
            'wallet_discount' => 0,
            'products' => json_encode([[
                'product_id' => $this->product->id, 'variation_id' => 0, 'variation_names' => '', 'sku' => 'LIP1',
                'price' => 500, 'quantity' => 2, 'discount' => 0, 'total_tax' => 0, 'subtotal' => 1000,
                'total' => 1000, 'taxes' => [], 'price_source' => 'catalogue',
            ]]),
        ])->assertStatus(422)->assertJsonValidationErrors('coupon_id');

        $this->assertSame(0, Order::count());
    }

    // What the guest gets once the one-click account exists.
    public function test_the_same_customer_with_an_account_can_apply_it(): void
    {
        Sanctum::actingAs($this->user(false));

        $this->check()->assertOk()->assertJsonPath('data.code', 'SUGLOW');
    }
}
