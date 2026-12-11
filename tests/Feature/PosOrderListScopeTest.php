<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Role as EnumRole;
use App\Enums\Source;
use App\Enums\Status;
use App\Exports\OrderExport;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The id-bound methods of the POS Orders screen are till-only (see
 * PosOrderScopeTest). Its LIST and EXCEL were not: OrderService::list() takes
 * its filters from the request, so a `pos`-only token (the stock POS Operator
 * role) could ask for ?order_type=5 and read every website shopper's name,
 * phone and address through the UserResource that OrderResource embeds - and
 * download the lot as a spreadsheet. These pin that the list and the export
 * only ever carry till sales, whatever the request asks for, while the Online
 * Orders screen keeps showing website and staff-typed orders.
 */
class PosOrderListScopeTest extends TestCase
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

    private function order(string $serial, int $orderType, int $source): Order
    {
        return Order::create([
            'order_serial_no' => $serial,
            'user_id'         => $this->shopper->id,
            'subtotal'        => 500,
            'total'           => 500,
            'order_type'      => $orderType,
            'status'          => OrderStatus::PENDING,
            'payment_status'  => PaymentStatus::UNPAID,
            'order_datetime'  => now(),
            'source'          => $source,
            'active'          => Ask::YES,
        ]);
    }

    private function websiteOrder(): Order
    {
        return $this->order('WEB-1', OrderType::DELIVERY, Source::WEB);
    }

    /** Typed in by staff from a chat or a call; lives on the Online Orders screen. */
    private function manualOrder(): Order
    {
        return $this->order('MAN-1', OrderType::DELIVERY, Source::WHATSAPP);
    }

    private function tillOrder(): Order
    {
        return $this->order('POS-1', OrderType::POS, Source::POS);
    }

    // ------------------------------------------------------------ cases

    public function test_the_pos_orders_list_shows_only_till_sales(): void
    {
        $this->websiteOrder();
        $this->manualOrder();
        $till = $this->tillOrder();

        $this->getJson('/api/admin/pos-order')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $till->id);
    }

    public function test_asking_the_pos_orders_list_for_delivery_orders_returns_no_shopper(): void
    {
        $this->websiteOrder();
        $this->manualOrder();

        $this->getJson('/api/admin/pos-order?order_type=' . OrderType::DELIVERY)
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_the_pos_orders_list_cannot_be_widened_with_excepts(): void
    {
        $this->websiteOrder();

        // What the screen itself sends is `excepts=DELIVERY|PICK_UP`; a hand
        // made request can send anything, including nothing.
        $this->getJson('/api/admin/pos-order?excepts=' . OrderType::POS)
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_the_pos_orders_excel_carries_only_till_sales(): void
    {
        $this->websiteOrder();
        $this->manualOrder();
        $this->tillOrder();

        Excel::fake();

        $this->get('/api/admin/pos-order/export?order_type=' . OrderType::DELIVERY)->assertOk();

        Excel::assertDownloaded(
            'Pos-Order.xlsx',
            fn (OrderExport $export) => $export->collection()->count() === 1
        );
    }

    public function test_the_online_orders_screen_still_lists_website_and_staff_typed_orders(): void
    {
        $this->websiteOrder();
        $this->manualOrder();
        $this->tillOrder();

        $serials = collect($this->getJson('/api/admin/online-order')->assertOk()->json('data'))
            ->pluck('order_serial_no')
            ->all();

        // That screen filters by what its own request asks for (it sends
        // `excepts=POS`), so the till sale is in this unfiltered answer too -
        // unchanged by this lane. What matters here is that neither the
        // website order nor the staff-typed one was lost.
        $this->assertContains('WEB-1', $serials);
        $this->assertContains('MAN-1', $serials);
    }
}
