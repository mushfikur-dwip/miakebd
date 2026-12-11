<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Role as EnumRole;
use App\Enums\Source;
use App\Enums\Status;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The POS Orders screen is for till sales. Its whole route group is gated by
 * `pos-orders|pos` - which the stock POS Operator role holds - and binds a
 * plain Order, so the four id-bound methods used to answer for WEBSITE orders
 * too: a cashier could read any shopper's name, phone and address, mark an
 * unpaid COD order paid, or DELETE the order (Order has no SoftDeletes, and
 * OrderService::destroy() refuses only till orders, so the row, its lines and
 * its stock rows went for good). Website orders belong to the online-order
 * group, which deliberately has no delete at all.
 *
 * 404 rather than 403 so the ids of website orders cannot be enumerated.
 */
class PosOrderScopeTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;
    private User $shopper;

    protected function setUp(): void
    {
        parent::setUp();

        // assignRole() looks roles up by id, and App\Enums\Role fixes the ids.
        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        foreach (['pos', 'pos-orders', 'online-orders'] as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        // The stock POS Operator role, plus the Online Orders screen, which is
        // where a staff-typed (Source::MANUAL) order has to stay usable.
        Role::findById(EnumRole::POS_OPERATOR, 'sanctum')
            ->syncPermissions(['pos', 'pos-orders', 'online-orders']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->shopper = $this->user('Rima', EnumRole::CUSTOMER);
        $this->cashier = $this->user('Cashier', EnumRole::POS_OPERATOR);

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->cashier);
    }

    private function user(string $name, int $role): User
    {
        $user = User::create([
            'name'         => $name,
            'username'     => str($name)->slug()->value() . random_int(1, 999999),
            'email'        => str($name)->slug()->value() . random_int(1, 999999) . '@example.test',
            'password'     => bcrypt('secret123'),
            'status'       => Status::ACTIVE,
            'country_code' => '+880',
            'phone'        => '17' . random_int(10000000, 99999999),
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function websiteOrder(): Order
    {
        return Order::create([
            'user_id'        => $this->shopper->id,
            'subtotal'       => 500,
            'total'          => 500,
            'order_type'     => OrderType::DELIVERY,
            'status'         => OrderStatus::PENDING,
            'payment_status' => PaymentStatus::UNPAID,
            'order_datetime' => now(),
            'source'         => Source::WEB,
            'active'         => Ask::YES,
        ]);
    }

    /** Typed in by staff from a chat or a call; lives on the Online Orders screen. */
    private function manualOrder(): Order
    {
        return Order::create([
            'user_id'        => $this->shopper->id,
            'subtotal'       => 500,
            'total'          => 500,
            'order_type'     => OrderType::DELIVERY,
            'status'         => OrderStatus::PENDING,
            'payment_status' => PaymentStatus::UNPAID,
            'order_datetime' => now(),
            'source'         => Source::WHATSAPP,
            'active'         => Ask::YES,
        ]);
    }

    private function tillOrder(): Order
    {
        return Order::create([
            'user_id'        => $this->shopper->id,
            'subtotal'       => 150,
            'total'          => 150,
            'order_type'     => OrderType::POS,
            'status'         => OrderStatus::DELIVERED,
            'payment_status' => PaymentStatus::PAID,
            'order_datetime' => now(),
            'source'         => Source::POS,
            'active'         => Ask::YES,
        ]);
    }

    // ------------------------------------------------------------ cases

    public function test_the_pos_orders_screen_does_not_open_a_website_order(): void
    {
        $order = $this->websiteOrder();

        $this->getJson('/api/admin/pos-order/show/' . $order->id)->assertNotFound();
    }

    public function test_the_pos_orders_screen_cannot_mark_a_website_order_paid(): void
    {
        $order = $this->websiteOrder();

        $this->postJson('/api/admin/pos-order/change-payment-status/' . $order->id, [
            'payment_status' => PaymentStatus::PAID,
        ])->assertNotFound();

        $this->assertSame(PaymentStatus::UNPAID, (int) $order->fresh()->payment_status);
    }

    public function test_the_pos_orders_screen_cannot_change_a_website_orders_status(): void
    {
        $order = $this->websiteOrder();

        $this->postJson('/api/admin/pos-order/change-status/' . $order->id, [
            'status' => OrderStatus::DELIVERED,
        ])->assertNotFound();

        $this->assertSame(OrderStatus::PENDING, (int) $order->fresh()->status);
    }

    public function test_the_pos_orders_screen_cannot_delete_a_website_order(): void
    {
        $order = $this->websiteOrder();

        $this->deleteJson('/api/admin/pos-order/' . $order->id)->assertNotFound();

        $this->assertDatabaseHas('orders', ['id' => $order->id]);
    }

    public function test_the_pos_orders_screen_does_not_open_a_staff_typed_order(): void
    {
        $order = $this->manualOrder();

        $this->getJson('/api/admin/pos-order/show/' . $order->id)->assertNotFound();
    }

    public function test_a_staff_typed_order_stays_readable_on_the_online_orders_screen(): void
    {
        $order = $this->manualOrder();

        $this->getJson('/api/admin/online-order/show/' . $order->id)
            ->assertOk()
            ->assertJsonPath('data.id', $order->id);
    }

    public function test_a_till_sale_is_still_readable_on_the_pos_orders_screen(): void
    {
        $order = $this->tillOrder();

        $this->getJson('/api/admin/pos-order/show/' . $order->id)
            ->assertOk()
            ->assertJsonPath('data.id', $order->id);
    }
}
