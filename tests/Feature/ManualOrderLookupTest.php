<?php

namespace Tests\Feature;

use App\Enums\AddressType;
use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Role as EnumRole;
use App\Enums\ShippingMethod;
use App\Enums\Source;
use App\Enums\Status;
use App\Models\Order;
use App\Models\OrderAddress;
use App\Models\OrderArea;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductAttributeOption;
use App\Models\ProductVariation;
use App\Models\Stock;
use App\Models\User;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * What the Add Order page asks the server while staff fill it in: the
 * product search (with the packing branch's stock), who a phone number
 * belongs to, and the catalogue prices plus the suggested delivery charge.
 */
class ManualOrderLookupTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $main;
    private Outlet $second;
    private Product $toner;
    private Product $wash;
    private ProductVariation $small;
    private ProductVariation $large;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        Permission::findOrCreate('online-orders', 'sanctum');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $staff = User::create([
            'name' => 'Staff', 'username' => 'staff', 'email' => 'staff@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        $staff->assignRole(EnumRole::MANAGER);
        $staff->givePermissionTo('online-orders');
        Sanctum::actingAs($staff);

        $this->main   = $this->branch('Main');
        $this->second = $this->branch('Second');

        $this->toner = Product::create([
            'name' => 'Rose Toner', 'slug' => 'rose-toner', 'sku' => 'TONER1', 'status' => Status::ACTIVE,
            'can_purchasable' => Ask::YES, 'buying_price' => 100, 'selling_price' => 150, 'variation_price' => 150,
            'discount' => 10, 'offer_start_date' => now()->subDay(), 'offer_end_date' => now()->addDay(),
        ]);
        $this->stock(Product::class, $this->toner->id, $this->toner->id, $this->main, 5);
        $this->stock(Product::class, $this->toner->id, $this->toner->id, $this->second, 9);

        $this->wash = Product::create([
            'name' => 'Body Wash', 'slug' => 'body-wash', 'sku' => 'WASH', 'status' => Status::ACTIVE,
            'can_purchasable' => Ask::YES, 'buying_price' => 100, 'selling_price' => 0, 'variation_price' => 300,
        ]);
        $size        = ProductAttribute::create(['name' => 'Size']);
        $this->small = $this->variation($size, '250ml', 300, 'WASH250');
        $this->large = $this->variation($size, '500ml', 520, 'WASH500');
        $this->stock(ProductVariation::class, $this->wash->id, $this->small->id, $this->main, 3);

        Product::create([
            'name' => 'Old Toner', 'slug' => 'old-toner', 'sku' => 'TONER0', 'status' => Status::INACTIVE,
            'can_purchasable' => Ask::YES, 'buying_price' => 100, 'selling_price' => 150, 'variation_price' => 150,
        ]);

        Settings::group('shipping_setup')->set([
            'shipping_setup_method'                 => ShippingMethod::AREA_WISE,
            'shipping_setup_flat_rate_wise_cost'    => 130,
            'shipping_setup_area_wise_default_cost' => 120,
        ]);
        OrderArea::create(['country' => 'Bangladesh', 'state' => 'Rangpur', 'shipping_cost' => 60, 'status' => Status::ACTIVE]);
    }

    private function branch(string $name): Outlet
    {
        return Outlet::create([
            'name' => $name, 'email' => strtolower($name) . '@example.test', 'phone' => '01700000000', 'city' => 'Rangpur',
            'state' => 'Rangpur', 'zip_code' => '5400', 'address' => $name . ' Road', 'status' => Status::ACTIVE,
        ]);
    }

    private function variation(ProductAttribute $attribute, string $option, float $price, string $sku): ProductVariation
    {
        return ProductVariation::create([
            'product_id' => $this->wash->id, 'product_attribute_id' => $attribute->id, 'price' => $price, 'sku' => $sku,
            'product_attribute_option_id' => ProductAttributeOption::create(['product_attribute_id' => $attribute->id, 'name' => $option])->id,
        ]);
    }

    private function stock(string $itemType, int $productId, int $itemId, Outlet $outlet, int $quantity): void
    {
        Stock::create([
            'product_id' => $productId, 'outlet_id' => $outlet->id, 'model_type' => Product::class, 'model_id' => $productId,
            'item_type' => $itemType, 'item_id' => $itemId, 'quantity' => $quantity, 'status' => Status::ACTIVE,
        ]);
    }

    private function items(string $query, ?Outlet $outlet = null): array
    {
        return $this->getJson('/api/admin/online-order/items?q=' . urlencode($query) . '&outlet_id=' . ($outlet ?? $this->main)->id)
            ->assertOk()->json('data');
    }

    public function test_a_product_is_listed_with_its_offer_price_and_the_branch_stock(): void
    {
        $item = collect($this->items('rose'))->sole();

        $this->assertSame($this->toner->id, $item['product_id']);
        $this->assertNull($item['variation_id']);
        $this->assertSame('Rose Toner', $item['name']);
        $this->assertSame('TONER1', $item['sku']);
        $this->assertEquals(135, $item['price']);
        $this->assertEquals(150, $item['old_price']);
        $this->assertSame(5, $item['stock']);
        $this->assertTrue($item['counted']);
        $this->assertTrue($item['stock_limited']);

        $this->assertSame(9, collect($this->items('rose', $this->second))->sole()['stock']);
    }

    public function test_each_sellable_variation_is_its_own_item(): void
    {
        $items = collect($this->items('wash'))->keyBy('sku');

        $this->assertSame(['WASH250', 'WASH500'], $items->keys()->sort()->values()->all());
        $this->assertSame('250ml', $items['WASH250']['variation_names']);
        $this->assertSame($this->small->id, $items['WASH250']['variation_id']);
        $this->assertEquals(300, $items['WASH250']['price']);
        $this->assertSame(3, $items['WASH250']['stock']);
        $this->assertSame(0, $items['WASH500']['stock']);
        $this->assertEquals(520, $items['WASH500']['price']);
    }

    public function test_a_scanned_sku_comes_first_and_is_flagged(): void
    {
        $items = $this->items('wash500');

        $this->assertSame('WASH500', $items[0]['sku']);
        $this->assertTrue($items[0]['exact']);
        $this->assertFalse(collect($items)->firstWhere('sku', 'WASH250')['exact']);
    }

    public function test_switched_off_products_and_an_empty_search_list_nothing(): void
    {
        $this->assertSame(['TONER1'], collect($this->items('toner'))->pluck('sku')->all());
        $this->assertSame([], $this->items(''));
    }

    public function test_a_number_typed_any_way_finds_the_same_customer(): void
    {
        $customer = User::create([
            'name' => 'Rima', 'username' => 'rima', 'phone' => '1712345678', 'country_code' => '+880',
            'is_guest' => Ask::NO, 'status' => Status::ACTIVE, 'password' => bcrypt('x'),
        ]);
        $customer->assignRole(EnumRole::CUSTOMER);

        foreach (['01712345678', '+880 1712-345678', '8801712345678', '০১৭১২৩৪৫৬৭৮'] as $typed) {
            $found = $this->getJson('/api/admin/online-order/customer?phone=' . urlencode($typed))->assertOk()->json('data.customer');
            $this->assertSame($customer->id, $found['id'] ?? null, $typed);
            $this->assertSame('Rima', $found['name']);
        }
    }

    public function test_a_known_number_brings_its_order_count_and_earlier_addresses(): void
    {
        $guest = User::create([
            'name' => 'Rima', 'username' => 'rimaguest', 'phone' => '1712345678', 'country_code' => '+880',
            'is_guest' => Ask::YES, 'status' => Status::ACTIVE, 'password' => bcrypt('x'),
        ]);
        $guest->assignRole(EnumRole::CUSTOMER);
        foreach (['House 1, Dhap', 'House 1, Dhap', 'Road 9, Jahaj Company'] as $address) {
            $order = Order::create([
                'user_id' => $guest->id, 'order_type' => OrderType::DELIVERY, 'subtotal' => 100, 'total' => 160, 'discount' => 0,
                'tax' => 0, 'shipping_charge' => 60, 'status' => OrderStatus::DELIVERED, 'payment_status' => PaymentStatus::PAID,
                'source' => Source::WEB, 'payment_method' => 1, 'active' => Ask::YES, 'order_datetime' => now(),
            ]);
            OrderAddress::create([
                'order_id' => $order->id, 'user_id' => $guest->id, 'address_type' => AddressType::SHIPPING,
                'full_name' => 'Rima Akter', 'phone' => '1712345678', 'country_code' => '+880', 'country' => 'Bangladesh',
                'state' => 'Rangpur', 'address' => $address,
            ]);
        }

        $data = $this->getJson('/api/admin/online-order/customer?phone=01712345678')->assertOk()->json('data');

        $this->assertSame(3, $data['customer']['orders']);
        $this->assertTrue($data['customer']['is_guest']);
        $this->assertSame(['Road 9, Jahaj Company', 'House 1, Dhap'], array_column($data['addresses'], 'address'));
        $this->assertSame('Rangpur', $data['addresses'][0]['state']);
    }

    public function test_an_unknown_or_half_typed_number_has_no_customer(): void
    {
        $this->assertNull($this->getJson('/api/admin/online-order/customer?phone=01999999999')->assertOk()->json('data.customer'));
        $this->assertNull($this->getJson('/api/admin/online-order/customer?phone=0171')->assertOk()->json('data.customer'));
    }

    public function test_the_quote_prices_lines_and_suggests_the_district_charge(): void
    {
        $lines = [
            ['product_id' => $this->toner->id, 'variation_id' => null, 'quantity' => 2],
            ['product_id' => $this->wash->id, 'variation_id' => $this->large->id, 'quantity' => 1],
        ];

        $quote = $this->postJson('/api/admin/online-order/quote', [
            'order_type' => OrderType::DELIVERY, 'state' => 'Rangpur', 'lines' => $lines, 'outlet_id' => $this->main->id,
        ])->assertOk()->json('data');

        $this->assertEquals(790, $quote['subtotal']); // 2 x 135 + 520
        $this->assertEquals(0, $quote['tax']);
        $this->assertEquals(60, $quote['shipping_charge']);
        $this->assertEquals([135, 520], array_column($quote['lines'], 'price'));
        // What the packing branch holds, so a branch change refreshes the lines.
        $this->assertSame([5, 0], array_column($quote['lines'], 'stock'));
        $this->assertSame([true, true], array_column($quote['lines'], 'stock_limited'));
        $this->assertSame([9, 0], array_column($this->postJson('/api/admin/online-order/quote', [
            'order_type' => OrderType::DELIVERY, 'state' => 'Rangpur', 'lines' => $lines, 'outlet_id' => $this->second->id,
        ])->json('data.lines'), 'stock'));

        $this->assertEquals(120, $this->postJson('/api/admin/online-order/quote', [
            'order_type' => OrderType::DELIVERY, 'state' => 'Sylhet', 'lines' => $lines,
        ])->json('data.shipping_charge'));
        $this->assertEquals(0, $this->postJson('/api/admin/online-order/quote', [
            'order_type' => OrderType::PICK_UP, 'lines' => $lines,
        ])->json('data.shipping_charge'));
    }

    public function test_an_empty_order_is_quoted_the_district_charge_alone(): void
    {
        $quote = $this->postJson('/api/admin/online-order/quote', [
            'order_type' => OrderType::DELIVERY, 'state' => 'Rangpur', 'lines' => [],
        ])->assertOk()->json('data');

        $this->assertEquals(0, $quote['subtotal']);
        $this->assertEquals(60, $quote['shipping_charge']);
    }

    public function test_a_product_sold_in_sizes_needs_its_size_chosen(): void
    {
        $this->postJson('/api/admin/online-order/quote', [
            'order_type' => OrderType::DELIVERY, 'state' => 'Rangpur',
            'lines'      => [['product_id' => $this->wash->id, 'variation_id' => null, 'quantity' => 1]],
        ])->assertStatus(422)->assertJsonPath('message', trans('all.message.manual_order_choose_variation', ['name' => 'Body Wash']));
    }

    public function test_branch_limited_staff_only_search_their_own_shelf(): void
    {
        $limited = User::create([
            'name' => 'Limited', 'username' => 'limited', 'email' => 'limited@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        $limited->assignRole(EnumRole::MANAGER);
        $limited->givePermissionTo('online-orders');
        $limited->outlets()->sync([$this->second->id]);
        Sanctum::actingAs($limited);

        $this->getJson('/api/admin/online-order/items?q=rose&outlet_id=' . $this->main->id)->assertForbidden();
        // No branch named: their own, never the company-wide figure.
        $this->assertSame(9, collect($this->getJson('/api/admin/online-order/items?q=rose')->assertOk()->json('data'))->sole()['stock']);
    }

    /** Thana (2026-11-15): Rangpur city is quoted its own charge; a number's earlier addresses bring their thana. */
    public function test_the_quote_follows_the_thana(): void
    {
        OrderArea::create(['country' => 'Bangladesh', 'state' => 'Rangpur', 'city' => 'Kotwali, Rangpur Sadar', 'shipping_cost' => 50, 'status' => Status::ACTIVE]);
        $lines = [['product_id' => $this->toner->id, 'variation_id' => null, 'quantity' => 1]];
        $quote = fn(array $where) => $this->postJson('/api/admin/online-order/quote', ['order_type' => OrderType::DELIVERY, 'lines' => $lines] + $where)
            ->assertOk()->json('data.shipping_charge');

        $this->assertEquals(50, $quote(['state' => 'Rangpur', 'thana' => 'Kotwali']));
        $this->assertEquals(60, $quote(['state' => 'Rangpur', 'thana' => 'Pirganj']));
        $this->assertEquals(60, $quote(['state' => 'Rangpur']));
        $this->assertEquals(120, $quote(['state' => 'Sylhet', 'thana' => 'Kotwali']));
    }

    public function test_a_previous_address_brings_its_thana(): void
    {
        $guest = User::create([
            'name' => 'Rima Akter', 'username' => 'rima' . uniqid(), 'phone' => '1798765432', 'country_code' => '+880',
            'is_guest' => Ask::YES, 'status' => Status::ACTIVE, 'password' => bcrypt('x'),
        ]);
        $guest->assignRole(EnumRole::CUSTOMER);
        \App\Models\Address::create([
            'user_id' => $guest->id, 'full_name' => 'Rima Akter', 'phone' => '1798765432', 'country_code' => '+880',
            'country' => 'Bangladesh', 'state' => 'Rangpur', 'city' => 'Tajhat', 'address' => 'House 4, Tajhat Road',
        ]);

        $addresses = $this->getJson('/api/admin/online-order/customer?phone=01798765432')->assertOk()->json('data.addresses');

        $this->assertSame([['full_name' => 'Rima Akter', 'state' => 'Rangpur', 'thana' => 'Tajhat', 'address' => 'House 4, Tajhat Road']], $addresses);
    }
}
