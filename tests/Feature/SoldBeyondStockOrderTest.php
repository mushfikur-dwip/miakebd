<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\PosPaymentMethod;
use App\Enums\Role as EnumRole;
use App\Enums\Source;
use App\Enums\Status;
use App\Events\SendLowStockTelegram;
use App\Events\SendOrderMail;
use App\Events\SendOrderPush;
use App\Events\SendOrderSms;
use App\Events\SendPosOrderSms;
use App\Events\SendPosOrderTelegram;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Stock;
use App\Models\User;
use App\Support\StockPolicy;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Sold beyond stock (2026-10-31): the admin order lists and order pages carry
 * how many units an order sold beyond stock, for the red badge. Customers'
 * own order lists use the same resource and must not get it.
 */
class SoldBeyondStockOrderTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $main;
    private Product $soap;
    private User $owner;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([SendPosOrderSms::class, SendPosOrderTelegram::class, SendOrderMail::class,
            SendOrderSms::class, SendOrderPush::class, SendLowStockTelegram::class]);

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        foreach (['pos', 'stock', 'online-orders'] as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->owner = $this->user('Owner', EnumRole::MANAGER);
        $this->owner->givePermissionTo(['pos', 'stock', 'online-orders']);
        Sanctum::actingAs($this->owner);

        $this->main = Outlet::create([
            'name' => 'Main', 'email' => 'main@example.test', 'phone' => '01700000000', 'city' => 'Dhaka',
            'state' => 'Dhaka', 'zip_code' => '1212', 'address' => 'Main, Dhaka', 'status' => Status::ACTIVE,
        ]);
        $this->soap = Product::create([
            'name' => 'Soap', 'slug' => 'soap', 'sku' => 'SOAP1', 'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES,
            'buying_price' => 100, 'selling_price' => 150, 'variation_price' => 150,
        ]);
        Settings::group(StockPolicy::GROUP)->set([StockPolicy::KEY => Ask::NO]);
        app(StockPolicy::class)->forget();
    }

    private function user(string $name, ?int $role = null): User
    {
        $n    = ++$this->sequence;
        $user = User::create([
            'name' => $name, 'username' => 'user' . $n, 'email' => 'user' . $n . '@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        if ($role) {
            $user->assignRole($role);
        }

        return $user;
    }

    private function holds(int $quantity): void
    {
        Stock::create([
            'product_id' => $this->soap->id, 'outlet_id' => $this->main->id, 'model_type' => Product::class,
            'model_id' => $this->soap->id, 'item_type' => Product::class, 'item_id' => $this->soap->id,
            'quantity' => $quantity, 'status' => Status::ACTIVE,
        ]);
    }

    private function sell(int $quantity): int
    {
        return $this->postJson('/api/admin/pos', [
            'customer_id' => $this->user('Walk In', EnumRole::CUSTOMER)->id, 'outlet_id' => $this->main->id,
            'subtotal' => 150 * $quantity, 'discount' => 0, 'tax' => 0, 'total' => 150 * $quantity,
            'order_type' => OrderType::POS, 'source' => Source::POS, 'pos_payment_method' => PosPaymentMethod::CASH,
            'pos_payment_note' => '', 'pos_received_amount' => 150 * $quantity,
            'products' => json_encode([[
                'product_id' => $this->soap->id, 'variation_id' => 0, 'variation_names' => null, 'sku' => 'SOAP1',
                'price' => 150, 'quantity' => $quantity, 'discount' => 0, 'total_tax' => 0,
                'subtotal' => 150 * $quantity, 'total' => 150 * $quantity, 'taxes' => [],
            ]]),
        ])->assertSuccessful()->json('data.id');
    }

    /** A website delivery order whose one line sold $beyond units beyond stock. */
    private function websiteOrder(User $customer, int $beyond): Order
    {
        $order = Order::create([
            'order_serial_no' => 'W' . (++$this->sequence), 'user_id' => $customer->id, 'subtotal' => 450, 'total' => 450,
            'order_type' => OrderType::DELIVERY, 'order_datetime' => now(), 'status' => OrderStatus::PENDING,
            'payment_status' => PaymentStatus::UNPAID, 'source' => Source::WEB, 'active' => Ask::YES,
        ]);
        // beyond_stock is written by StockGuard, never mass-assigned.
        Stock::create([
            'product_id' => $this->soap->id, 'outlet_id' => null, 'model_type' => Order::class, 'model_id' => $order->id,
            'item_type' => Product::class, 'item_id' => $this->soap->id, 'quantity' => -3,
            'price' => 150, 'subtotal' => 450, 'total' => 450, 'status' => Status::ACTIVE,
        ])->forceFill(['beyond_stock' => $beyond])->save();

        return $order;
    }

    private function row(array $rows, int $orderId): array
    {
        return collect($rows)->firstWhere('id', $orderId);
    }

    /**
     * A cancelled or reversed sale handed its units back (its stock rows went
     * inactive), so neither the order nor its lines carry the badge any more.
     * Taking the cancellation back brings the rows, and the badge, back.
     */
    public function test_a_cancelled_sale_loses_its_badge_and_gets_it_back_when_restored(): void
    {
        $this->holds(1);
        $id     = $this->sell(3);
        $order  = Order::findOrFail($id);
        $status = (int) $order->status;

        $order->update(['status' => OrderStatus::CANCELED]);
        $listed = $this->row($this->getJson('/api/admin/pos-order?paginate=0')->assertOk()->json('data'), $id);
        $this->assertNotNull($listed);
        $this->assertSame(0, $listed['beyond_stock']);
        $this->getJson("/api/admin/pos-order/show/{$id}")->assertOk()
            ->assertJsonPath('data.beyond_stock', 0)
            ->assertJsonPath('data.order_products.0.beyond_stock', 0);

        $order->refresh()->update(['status' => $status]);
        $this->getJson("/api/admin/pos-order/show/{$id}")->assertOk()
            ->assertJsonPath('data.beyond_stock', 2)
            ->assertJsonPath('data.order_products.0.beyond_stock', 2);
    }

    public function test_admin_pos_list_and_page_report_the_order_total(): void
    {
        $this->holds(1);
        $id = $this->sell(3);

        $listed = $this->row($this->getJson('/api/admin/pos-order?paginate=0')->assertOk()->json('data'), $id);
        $this->assertSame(2, $listed['beyond_stock']);
        $this->getJson("/api/admin/pos-order/show/{$id}")->assertOk()->assertJsonPath('data.beyond_stock', 2);
    }

    public function test_an_order_covered_by_stock_reads_zero(): void
    {
        $this->holds(5);
        $id = $this->sell(3);

        $listed = $this->row($this->getJson('/api/admin/pos-order?paginate=0')->assertOk()->json('data'), $id);
        $this->assertSame(0, $listed['beyond_stock']);
    }

    public function test_admin_online_list_and_page_report_the_order_total(): void
    {
        $order = $this->websiteOrder($this->user('Rina', EnumRole::CUSTOMER), 3);

        $listed = $this->row($this->getJson('/api/admin/online-order?paginate=0')->assertOk()->json('data'), $order->id);
        $this->assertSame(3, $listed['beyond_stock']);
        $this->getJson("/api/admin/online-order/show/{$order->id}")->assertOk()->assertJsonPath('data.beyond_stock', 3);
    }

    public function test_customers_do_not_see_it_on_their_own_orders(): void
    {
        $customer = $this->user('Rina', EnumRole::CUSTOMER);
        $order    = $this->websiteOrder($customer, 3);

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($customer);

        $mine = $this->row($this->getJson('/api/frontend/order?paginate=0')->assertOk()->json('data'), $order->id);
        $this->assertNotNull($mine, 'the order is in the customer\'s own list');
        $this->assertArrayNotHasKey('beyond_stock', $mine);
    }

    public function test_admin_order_lines_show_their_count(): void
    {
        $this->holds(1);
        $id = $this->sell(3);

        $this->getJson("/api/admin/pos-order/show/{$id}")->assertOk()->assertJsonPath('data.order_products.0.beyond_stock', 2);
    }

    public function test_customers_do_not_see_it_on_their_order_lines(): void
    {
        $customer = $this->user('Rina', EnumRole::CUSTOMER);
        $order    = $this->websiteOrder($customer, 3);

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($customer);

        $lines = $this->getJson("/api/frontend/order/show/{$order->id}")->assertOk()->json('data.order_products');
        $this->assertNotEmpty($lines);
        $this->assertArrayNotHasKey('beyond_stock', $lines[0]);
    }
}
