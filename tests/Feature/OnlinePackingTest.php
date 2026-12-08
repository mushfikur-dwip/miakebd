<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\AddressType;
use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentGateway as PaymentGatewayId;
use App\Enums\PaymentStatus;
use App\Enums\Role as EnumRole;
use App\Enums\ShippingMethod;
use App\Enums\Source;
use App\Enums\Status;
use App\Events\SendLowStockTelegram;
use App\Events\SendOnlineOrderTelegram;
use App\Events\SendOrderGotMail;
use App\Events\SendOrderGotPush;
use App\Events\SendOrderGotSms;
use App\Events\SendOrderMail;
use App\Events\SendOrderPush;
use App\Events\SendOrderSms;
use App\Models\Address;
use App\Models\Order;
use App\Models\OrderAddress;
use App\Models\OrderArea;
use App\Models\Outlet;
use App\Models\PaymentGateway;
use App\Models\Product;
use App\Models\Stock;
use App\Models\User;
use App\Services\PaymentService;
use App\Services\StockGuard;
use App\Support\OnlinePacking;
use App\Support\PaymentLink;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Website orders take stock from a packing branch (2026-11-10).
 *
 * The owner chooses on the Stock page which branch packs the website's
 * delivery orders. When an order's stock becomes final its lines come off
 * that branch. The website still sells what the whole shop holds: a short
 * packing branch goes below zero and the line is billed beyond stock (owner:
 * "take it from RAMC anyway") until a transfer is recorded; only a shop that
 * is short altogether refuses, as before. The branch is back-office only -
 * the customer never sees it.
 */
class OnlinePackingTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $main;
    private Outlet $second;
    private Product $serum;
    private User $staff;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([SendOrderMail::class, SendOrderSms::class, SendOrderPush::class, SendOrderGotMail::class,
            SendOrderGotSms::class, SendOrderGotPush::class, SendLowStockTelegram::class, SendOnlineOrderTelegram::class]);

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        foreach (['stock', 'online-orders'] as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Settings::group('shipping_setup')->set([
            'shipping_setup_method'                 => ShippingMethod::AREA_WISE,
            'shipping_setup_flat_rate_wise_cost'    => 130,
            'shipping_setup_area_wise_default_cost' => 120,
        ]);
        Settings::group('site')->set(['site_cash_on_delivery' => Activity::ENABLE]);
        OrderArea::create(['country' => 'Bangladesh', 'state' => 'Dhaka', 'shipping_cost' => 95, 'status' => Status::ACTIVE]);
        PaymentGateway::create(['name' => 'Cash On Delivery', 'slug' => 'cashondelivery', 'status' => Activity::ENABLE]);

        $this->main   = $this->branch('Main');
        $this->second = $this->branch('Second');

        $this->serum = Product::create([
            'name' => 'Serum', 'slug' => 'serum', 'sku' => 'SERUM1', 'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES,
            'buying_price' => 100, 'selling_price' => 500, 'variation_price' => 500, 'maximum_purchase_quantity' => 100,
        ]);
        $this->shelf($this->main, 2);
        $this->shelf($this->second, 3);

        $this->staff = User::create([
            'name' => 'Staff', 'username' => 'staff', 'email' => 'staff@example.test', 'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        $this->staff->assignRole(EnumRole::MANAGER);
        $this->staff->givePermissionTo(['stock', 'online-orders']);
    }

    private function branch(string $name): Outlet
    {
        return Outlet::create([
            'name' => $name, 'email' => strtolower($name) . '@example.test', 'phone' => '01700000000', 'country_code' => '+880',
            'city' => 'Rangpur', 'state' => 'Rangpur', 'zip_code' => '5400', 'address' => $name . ' Road', 'status' => Status::ACTIVE,
        ]);
    }

    private function shelf(Outlet $outlet, int $quantity): void
    {
        Stock::create([
            'product_id' => $this->serum->id, 'outlet_id' => $outlet->id, 'model_type' => Product::class, 'model_id' => $this->serum->id,
            'item_type' => Product::class, 'item_id' => $this->serum->id, 'quantity' => $quantity, 'status' => Status::ACTIVE,
        ]);
    }

    private function held(?Outlet $outlet): int
    {
        return app(StockGuard::class)->held(Product::class, $this->serum->id, $outlet?->id);
    }

    private function pool(): int
    {
        return (int) Stock::where('item_type', Product::class)->where('item_id', $this->serum->id)
            ->where('status', Status::ACTIVE)->whereNull('outlet_id')->sum('quantity');
    }

    private function packAt(?Outlet $outlet): void
    {
        app(OnlinePacking::class)->set($outlet?->id);
    }

    private function customer(): User
    {
        $n    = ++$this->sequence;
        $user = User::create([
            'name' => 'Customer ' . $n, 'username' => 'customer' . $n, 'email' => 'customer' . $n . '@example.com',
            'password' => bcrypt('secret123'), 'phone' => '171111111' . $n, 'country_code' => '+880',
            'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $user->assignRole(EnumRole::CUSTOMER);

        return $user;
    }

    /** A checkout draft, as the storefront writes it. */
    private function draft(User $customer, int $quantity = 1, int $orderType = OrderType::DELIVERY, ?Outlet $pickUpAt = null): Order
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($customer);

        $address = Address::create([
            'user_id' => $customer->id, 'full_name' => $customer->name, 'phone' => $customer->phone, 'country_code' => '+880',
            'country' => 'Bangladesh', 'state' => 'Dhaka', 'address' => 'House 1',
        ]);
        $line = [
            'product_id' => $this->serum->id, 'variation_id' => 0, 'variation_names' => '', 'sku' => 'SERUM1',
            'price' => 500, 'quantity' => $quantity, 'discount' => 0, 'total_tax' => 0, 'subtotal' => 500 * $quantity,
            'total' => 500 * $quantity, 'taxes' => [], 'price_source' => 'catalogue',
        ];
        $delivery = $orderType === OrderType::DELIVERY;

        $id = $this->postJson('/api/frontend/order', [
            'subtotal' => 500 * $quantity, 'discount' => 0, 'tax' => 0, 'shipping_charge' => $delivery ? 95 : null,
            'total' => 500 * $quantity + ($delivery ? 95 : 0), 'order_type' => $orderType,
            'shipping_id' => $delivery ? $address->id : null, 'billing_id' => $delivery ? $address->id : null,
            'outlet_id' => $pickUpAt?->id, 'coupon_id' => 0, 'source' => Source::WEB, 'payment_method' => 1,
            'wallet_discount' => 0, 'products' => json_encode([$line]),
        ])->assertCreated()->json('data.id');

        return Order::findOrFail($id);
    }

    /** The browser opens the payment page and chooses cash on delivery. */
    private function confirm(Order $order): void
    {
        $this->get("/payment/cashondelivery/pay/{$order->id}?token=" . PaymentLink::token($order->id));

        $location = $this->post("/payment/{$order->id}/pay", ['paymentMethod' => 'cashondelivery'])->headers->get('Location');
        if ($location && str_contains($location, '/success')) {
            $this->get($location);
        }
    }

    private function lines(Order $order)
    {
        return Stock::where('model_type', Order::class)->where('model_id', $order->id)->get();
    }

    // --- the setting ----------------------------------------------------------

    public function test_the_stock_page_chooses_the_packing_branch(): void
    {
        Sanctum::actingAs($this->staff);

        $this->assertNull($this->getJson('/api/admin/stock/setup')->assertOk()->json('data.online_packing_outlet_id'));

        $this->postJson('/api/admin/stock/online-packing', ['outlet_id' => $this->main->id])
            ->assertOk()->assertJsonPath('data.online_packing_outlet_id', $this->main->id);
        $this->assertSame($this->main->id, $this->getJson('/api/admin/stock/setup')->json('data.online_packing_outlet_id'));
        $this->assertTrue($this->getJson('/api/admin/stock/setup')->json('data.stock_cannot_be_zero'), 'the switch beside it is untouched');

        $this->postJson('/api/admin/stock/online-packing', ['outlet_id' => null])
            ->assertOk()->assertJsonPath('data.online_packing_outlet_id', null);
    }

    public function test_choosing_it_needs_the_stock_permission(): void
    {
        $clerk = User::create(['name' => 'Clerk', 'username' => 'clerk', 'email' => 'clerk@example.test', 'password' => bcrypt('x'), 'status' => Status::ACTIVE]);
        $clerk->assignRole(EnumRole::MANAGER);
        Sanctum::actingAs($clerk);

        $this->postJson('/api/admin/stock/online-packing', ['outlet_id' => $this->main->id])->assertForbidden();
        $this->assertNull(app(OnlinePacking::class)->branchId());
    }

    public function test_a_closed_branch_cannot_pack(): void
    {
        $this->second->update(['status' => Status::INACTIVE]);
        Sanctum::actingAs($this->staff);

        $this->postJson('/api/admin/stock/online-packing', ['outlet_id' => $this->second->id])->assertStatus(422);
    }

    public function test_a_branch_closed_after_it_was_chosen_packs_nothing(): void
    {
        $this->packAt($this->second);
        $this->second->update(['status' => Status::INACTIVE]);

        $this->assertNull(app(OnlinePacking::class)->branchId());
    }

    // --- website orders --------------------------------------------------------

    public function test_without_a_packing_branch_website_orders_stay_on_the_whole_shop_pool(): void
    {
        $order = $this->draft($this->customer());
        $this->confirm($order);

        $this->assertSame(Ask::YES, (int) $order->fresh()->active);
        $this->assertNull($this->lines($order)->sole()->outlet_id);
        $this->assertSame([2, 3, -1], [$this->held($this->main), $this->held($this->second), $this->pool()]);
    }

    public function test_a_cash_on_delivery_order_takes_its_stock_from_the_packing_branch(): void
    {
        $this->packAt($this->main);

        $order = $this->draft($this->customer());
        $this->assertNull($this->lines($order)->sole()->outlet_id, 'a draft holds nothing anywhere');
        $this->confirm($order);

        $this->assertSame(Ask::YES, (int) $order->fresh()->active);
        $this->assertSame($this->main->id, $this->lines($order)->sole()->outlet_id);
        $this->assertSame([1, 3, 0], [$this->held($this->main), $this->held($this->second), $this->pool()]);
        $this->assertNull($order->fresh()->outlet_id, 'the order itself names no branch: who sees it does not change');
    }

    public function test_a_short_packing_branch_still_sells_and_bills_beyond_stock(): void
    {
        $this->packAt($this->main);

        // Main holds 2, the shop 5: the website may sell 3.
        $order = $this->draft($this->customer(), 3);
        $this->confirm($order);

        $this->assertSame(Ask::YES, (int) $order->fresh()->active, 'the shop holds it, so the customer gets it');
        $this->assertSame([-1, 3], [$this->held($this->main), $this->held($this->second)]);
        $this->assertSame(1, (int) $this->lines($order)->sole()->beyond_stock, 'one unit billed beyond the branch until a transfer');
    }

    public function test_a_shop_short_altogether_is_still_refused(): void
    {
        $this->packAt($this->main);

        $first  = $this->draft($this->customer(), 5);
        $second = $this->draft($this->customer(), 1);
        $this->confirm($first);
        $this->confirm($second);

        $this->assertSame(Ask::YES, (int) $first->fresh()->active);
        $this->assertSame(Ask::NO, (int) $second->fresh()->active, 'nothing left anywhere: refused as before');
        $this->assertSame(Status::INACTIVE, $this->lines($second)->sole()->status);
        $this->assertSame([-3, 3], [$this->held($this->main), $this->held($this->second)]);
    }

    public function test_pick_up_orders_keep_their_own_branch(): void
    {
        $this->packAt($this->main);

        $order = $this->draft($this->customer(), 1, OrderType::PICK_UP, $this->second);
        $this->confirm($order);

        $this->assertSame($this->second->id, $this->lines($order)->sole()->outlet_id);
        $this->assertSame([2, 2], [$this->held($this->main), $this->held($this->second)]);
    }

    public function test_an_online_payment_takes_from_the_packing_branch(): void
    {
        $this->packAt($this->main);

        $order = $this->draft($this->customer());
        app(PaymentService::class)->payment($order, 'bkash', 'TX-1');

        $this->assertSame(PaymentStatus::PAID, (int) $order->fresh()->payment_status);
        $this->assertSame($this->main->id, $this->lines($order)->sole()->outlet_id);
        $this->assertSame(1, $this->held($this->main));
    }

    public function test_cancelling_gives_the_units_back_to_the_packing_branch(): void
    {
        $this->packAt($this->main);
        $order = $this->draft($this->customer());
        $this->confirm($order);
        $this->assertSame(1, $this->held($this->main));

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->staff);
        $this->postJson('/api/admin/online-order/change-status/' . $order->id, [
            'status' => OrderStatus::CANCELED, 'reason' => 'Out of area',
        ])->assertOk();

        $this->assertSame([2, 3], [$this->held($this->main), $this->held($this->second)]);
    }

    // --- back office only ------------------------------------------------------

    public function test_the_admin_order_page_names_the_packing_branch(): void
    {
        $this->packAt($this->main);
        $order = $this->draft($this->customer());
        $this->confirm($order);

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->staff);

        $this->assertSame('Main', $this->getJson('/api/admin/online-order/show/' . $order->id)->assertOk()->json('data.packed_at_name'));
    }

    public function test_the_customer_never_sees_the_packing_branch(): void
    {
        $this->packAt($this->main);
        $customer = $this->customer();
        $order    = $this->draft($customer);
        $this->confirm($order);

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($customer);
        $data = $this->getJson('/api/frontend/order/show/' . $order->id)->assertOk()->json('data');

        foreach (['packed_at_name', 'branch', 'branch_name', 'staff_note', 'created_by_name'] as $key) {
            $this->assertArrayNotHasKey($key, $data, $key);
        }
        $this->assertStringNotContainsString('Main', json_encode($data));
    }

    public function test_the_customer_of_a_staff_entered_order_never_sees_its_branch_either(): void
    {
        $customer = $this->customer();
        $order    = Order::create([
            'user_id' => $customer->id, 'outlet_id' => $this->main->id, 'order_type' => OrderType::DELIVERY, 'subtotal' => 500,
            'total' => 595, 'discount' => 0, 'tax' => 0, 'shipping_charge' => 95, 'status' => OrderStatus::CONFIRMED,
            'payment_status' => PaymentStatus::UNPAID, 'source' => Source::MESSENGER, 'payment_method' => PaymentGatewayId::CASH_ON_DELIVERY,
            'active' => Ask::YES, 'order_datetime' => now(), 'created_by_id' => $this->staff->id, 'staff_note' => 'Gift wrap',
        ]);
        OrderAddress::create([
            'order_id' => $order->id, 'user_id' => $customer->id, 'address_type' => AddressType::SHIPPING, 'full_name' => $customer->name,
            'phone' => $customer->phone, 'country_code' => '+880', 'country' => 'Bangladesh', 'state' => 'Dhaka', 'address' => 'House 1',
        ]);

        Sanctum::actingAs($customer);
        $data = $this->getJson('/api/frontend/order/show/' . $order->id)->assertOk()->json('data');

        foreach (['packed_at_name', 'branch', 'branch_name', 'staff_note', 'created_by_name'] as $key) {
            $this->assertArrayNotHasKey($key, $data, $key);
        }
        $this->assertStringNotContainsString('Main', json_encode($data));
        $this->assertStringNotContainsString('Gift wrap', json_encode($data));
    }
}
