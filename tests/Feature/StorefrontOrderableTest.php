<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OrderType;
use App\Enums\Role as EnumRole;
use App\Enums\ShippingMethod;
use App\Enums\Status;
use App\Models\Address;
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
 * The storefront hides a product the moment an admin deactivates or deletes
 * it, but checkout never asked: a cart saved earlier, a kept link or a
 * hand-made request still placed the order. Checkout refuses those lines now.
 *
 * A refused checkout rolls back more than its own work under RefreshDatabase
 * (see the failed-request memory), so each refusal is its test's last request.
 */
class StorefrontOrderableTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;
    private Product $product;
    private Address $address;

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

        $this->customer = User::create([
            'name' => 'Rima', 'username' => 'rima', 'email' => 'rima@example.com', 'password' => bcrypt('secret123'),
            'phone' => '01711111111', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $this->customer->assignRole(EnumRole::CUSTOMER);
        Sanctum::actingAs($this->customer);

        $this->address = Address::create([
            'user_id' => $this->customer->id, 'full_name' => 'Rima', 'phone' => '01711111111', 'country_code' => '+880',
            'country' => 'Bangladesh', 'state' => 'Dhaka', 'address' => 'House 1',
        ]);

        $this->product = Product::create([
            'name' => 'Serum', 'slug' => 'serum', 'sku' => 'SERUM1', 'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES,
            'buying_price' => 100, 'selling_price' => 500, 'variation_price' => 500, 'maximum_purchase_quantity' => 100,
        ]);
        Stock::create([
            'product_id' => $this->product->id, 'outlet_id' => null, 'model_type' => Product::class,
            'model_id' => $this->product->id, 'item_type' => Product::class, 'item_id' => $this->product->id,
            'quantity' => 500, 'status' => Status::ACTIVE,
        ]);
    }

    private function order(): \Illuminate\Testing\TestResponse
    {
        $line = [
            'product_id' => $this->product->id, 'variation_id' => 0, 'variation_names' => '', 'sku' => 'SERUM1',
            'price' => 500, 'quantity' => 2, 'discount' => 0, 'total_tax' => 0, 'subtotal' => 1000, 'total' => 1000,
            'taxes' => [], 'price_source' => 'catalogue',
        ];

        return $this->postJson('/api/frontend/order', [
            'subtotal' => 1000, 'discount' => 0, 'tax' => 0, 'shipping_charge' => 95, 'total' => 1095,
            'order_type' => OrderType::DELIVERY, 'shipping_id' => $this->address->id, 'billing_id' => $this->address->id,
            'outlet_id' => null, 'coupon_id' => 0, 'source' => 5, 'payment_method' => 1, 'wallet_discount' => 0,
            'products' => json_encode([$line]),
        ]);
    }

    public function test_an_active_product_is_ordered_as_before(): void
    {
        $this->order()->assertCreated();
    }

    public function test_a_deactivated_product_cannot_be_ordered(): void
    {
        $this->product->update(['status' => Status::INACTIVE]);

        $this->order()->assertStatus(422)->assertJsonPath('message', trans('all.message.product_not_available'));
    }

    public function test_a_deleted_product_cannot_be_ordered(): void
    {
        $this->product->delete();

        $this->order()->assertStatus(422)->assertJsonPath('message', trans('all.message.product_not_available'));
    }
}
