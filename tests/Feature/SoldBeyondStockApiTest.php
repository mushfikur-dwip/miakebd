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
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Stock;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Sold beyond stock (2026-10-31): the report's API, behind the Stock
 * permission, and branch-limited staff see their branches plus the website
 * only - the same rule as the order lists.
 */
class SoldBeyondStockApiTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $main;
    private Outlet $second;
    private Product $soap;
    private User $customer;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        foreach (['pos', 'stock'] as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->main     = $this->outlet('Main');
        $this->second   = $this->outlet('Second');
        $this->soap     = Product::create([
            'name' => 'Soap', 'slug' => 'soap', 'sku' => 'SOAP1', 'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES,
            'buying_price' => 100, 'selling_price' => 150, 'variation_price' => 150,
        ]);
        $this->customer = $this->user('Rina', EnumRole::CUSTOMER);

        $this->sale($this->main, 2);
        $this->sale($this->second, 1);
        $this->sale(null, 3);
    }

    private function outlet(string $name): Outlet
    {
        return Outlet::create([
            'name' => $name, 'email' => strtolower($name) . '@example.test', 'phone' => '01700000000', 'city' => 'Rangpur',
            'state' => 'Rangpur', 'zip_code' => '5400', 'address' => $name . ', Rangpur', 'status' => Status::ACTIVE,
        ]);
    }

    private function user(string $name, int $role, array $permissions = [], array $branches = []): User
    {
        $n    = ++$this->sequence;
        $user = User::create([
            'name' => $name, 'username' => 'user' . $n, 'email' => 'user' . $n . '@example.test',
            'password' => bcrypt('secret123'), 'status' => Status::ACTIVE,
        ]);
        $user->assignRole($role);
        if ($permissions) {
            $user->givePermissionTo($permissions);
        }
        if ($branches) {
            $user->outlets()->sync(collect($branches)->pluck('id')->all());
        }

        return $user;
    }

    private function signIn(User $user): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);
    }

    /** This month's sale of Soap that went $beyond units past stock; online when $outlet is null. */
    private function sale(?Outlet $outlet, int $beyond): void
    {
        $order = Order::create([
            'order_serial_no' => 'S' . (++$this->sequence), 'user_id' => $this->customer->id ?? null, 'outlet_id' => $outlet?->id,
            'subtotal' => 450, 'total' => 450, 'order_type' => $outlet ? OrderType::POS : OrderType::DELIVERY,
            'source' => $outlet ? Source::POS : Source::WEB, 'order_datetime' => now(), 'status' => OrderStatus::DELIVERED,
            'payment_status' => PaymentStatus::PAID, 'active' => Ask::YES,
        ]);
        Stock::create([
            'product_id' => $this->soap->id, 'outlet_id' => $outlet?->id, 'model_type' => Order::class, 'model_id' => $order->id,
            'item_type' => Product::class, 'item_id' => $this->soap->id, 'sku' => 'SOAP1', 'quantity' => -$beyond - 1,
            'price' => 150, 'subtotal' => 450, 'total' => 450, 'status' => Status::ACTIVE,
        ])->forceFill(['beyond_stock' => $beyond])->save();
    }

    private function month(): string
    {
        return 'from_date=' . now()->startOfMonth()->toDateString() . '&to_date=' . now()->endOfMonth()->toDateString();
    }

    public function test_stock_staff_get_the_report(): void
    {
        $this->signIn($this->user('Owner', EnumRole::MANAGER, ['stock']));

        $this->getJson('/api/admin/stock/sold-beyond-stock?' . $this->month())->assertOk()
            ->assertJsonPath('data.0.product_name', 'Soap')
            ->assertJsonPath('data.0.units', 6)
            ->assertJsonPath('data.0.orders', 3);
    }

    public function test_the_orders_endpoint_lists_an_items_orders(): void
    {
        $this->signIn($this->user('Owner', EnumRole::MANAGER, ['stock']));

        $rows = $this->getJson('/api/admin/stock/sold-beyond-stock/orders?' . $this->month() . '&item_type='
            . urlencode(Product::class) . '&item_id=' . $this->soap->id)->assertOk()->json('data');

        $this->assertSame([2, 1, 3], collect($rows)->sortBy('order_id')->pluck('units')->values()->all());
    }

    public function test_staff_without_the_stock_permission_are_refused(): void
    {
        $this->signIn($this->user('Cashier', EnumRole::POS_OPERATOR, ['pos']));

        $this->getJson('/api/admin/stock/sold-beyond-stock?' . $this->month())->assertForbidden();
        $this->getJson('/api/admin/stock/sold-beyond-stock/orders?' . $this->month())->assertForbidden();
    }

    public function test_branch_staff_see_their_branch_and_the_website_only(): void
    {
        $this->signIn($this->user('Main clerk', EnumRole::STUFF, ['stock'], [$this->main]));

        $this->getJson('/api/admin/stock/sold-beyond-stock?' . $this->month())->assertOk()
            ->assertJsonPath('data.0.units', 5, 'Main 2 + website 3, never Second');
        $this->getJson('/api/admin/stock/sold-beyond-stock?' . $this->month() . '&outlet_id=' . $this->second->id)
            ->assertForbidden();
    }
}
