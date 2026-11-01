<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OrderType;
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
use App\Services\StockGuard;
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
 * Sold beyond stock (2026-10-31): a sale that takes an item below zero
 * records, on its own stock rows, how many of its units were not covered by
 * stock. The mark stays as history; the Stock page keeps showing the current
 * shortfall. Sales only - purchases, transfers and damage are never marked.
 */
class SoldBeyondStockRecordTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $main;
    private Product $soap;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([SendPosOrderSms::class, SendPosOrderTelegram::class, SendOrderMail::class,
            SendOrderSms::class, SendOrderPush::class, SendLowStockTelegram::class]);

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        foreach (['pos', 'stock'] as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $owner = $this->user('Owner', EnumRole::MANAGER);
        $owner->givePermissionTo(['pos', 'stock']);
        Sanctum::actingAs($owner);

        $this->main = $this->outlet('Main');
        $this->soap = $this->product('Soap');
    }

    // ------------------------------------------------------------ helpers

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

    private function outlet(string $name): Outlet
    {
        return Outlet::create([
            'name' => $name, 'email' => strtolower($name) . '@example.test', 'phone' => '01700000000', 'city' => 'Dhaka',
            'state' => 'Dhaka', 'zip_code' => '1212', 'address' => $name . ', Dhaka', 'status' => Status::ACTIVE,
        ]);
    }

    private function product(string $name, int $counted = Ask::YES): Product
    {
        return Product::create([
            'name' => $name, 'slug' => strtolower($name), 'sku' => strtoupper($name) . '1', 'status' => Status::ACTIVE,
            'can_purchasable' => $counted, 'buying_price' => 100, 'selling_price' => 150, 'variation_price' => 150,
        ]);
    }

    private function holds(Product $product, ?Outlet $outlet, int $quantity): void
    {
        Stock::create([
            'product_id' => $product->id, 'outlet_id' => $outlet?->id, 'model_type' => Product::class,
            'model_id' => $product->id, 'item_type' => Product::class, 'item_id' => $product->id,
            'quantity' => $quantity, 'status' => Status::ACTIVE,
        ]);
    }

    private function switchOff(): void
    {
        Settings::group(StockPolicy::GROUP)->set([StockPolicy::KEY => Ask::NO]);
        app(StockPolicy::class)->forget();
    }

    /** A till sale at the main branch; one array per cart line: [product, quantity]. */
    private function sell(array $lines)
    {
        $total = 150 * array_sum(array_map(fn($line) => $line[1], $lines));

        return $this->postJson('/api/admin/pos', [
            'customer_id' => $this->user('Walk In', EnumRole::CUSTOMER)->id, 'outlet_id' => $this->main->id,
            'subtotal' => $total, 'discount' => 0, 'tax' => 0, 'total' => $total,
            'order_type' => OrderType::POS, 'source' => Source::POS, 'pos_payment_method' => PosPaymentMethod::CASH,
            'pos_payment_note' => '', 'pos_received_amount' => $total,
            'products' => json_encode(array_map(fn($line) => [
                'product_id' => $line[0]->id, 'variation_id' => 0, 'variation_names' => null, 'sku' => $line[0]->sku,
                'price' => 150, 'quantity' => $line[1], 'discount' => 0, 'total_tax' => 0,
                'subtotal' => 150 * $line[1], 'total' => 150 * $line[1], 'taxes' => [],
            ], $lines)),
        ]);
    }

    /** The marks on one sale's stock rows, in row order. */
    private function marks(int $orderId): array
    {
        return Stock::where(['model_type' => Order::class, 'model_id' => $orderId])->orderBy('id')
            ->pluck('beyond_stock')->map(fn($n) => (int) $n)->all();
    }

    // ------------------------------------------------------------ till sales

    public function test_a_pos_sale_past_branch_stock_marks_the_uncovered_units(): void
    {
        $this->switchOff();
        $this->holds($this->soap, $this->main, 1);

        $id = $this->sell([[$this->soap, 3]])->assertSuccessful()->json('data.id');

        $this->assertSame([2], $this->marks($id));
    }

    public function test_a_sale_covered_by_stock_is_not_marked(): void
    {
        $this->holds($this->soap, $this->main, 5);

        $id = $this->sell([[$this->soap, 3]])->assertSuccessful()->json('data.id');

        $this->assertSame([0], $this->marks($id));
    }

    public function test_an_item_already_below_zero_marks_every_unit(): void
    {
        $this->switchOff();
        $this->holds($this->soap, $this->main, -2);

        $id = $this->sell([[$this->soap, 3]])->assertSuccessful()->json('data.id');

        $this->assertSame([3], $this->marks($id), 'none of the three was covered');
    }

    public function test_two_lines_of_one_item_share_the_mark(): void
    {
        $this->switchOff();
        $this->holds($this->soap, $this->main, 1);

        $id    = $this->sell([[$this->soap, 2], [$this->soap, 2]])->assertSuccessful()->json('data.id');
        $marks = $this->marks($id);

        $this->assertSame(3, array_sum($marks), 'four sold, one covered');
        $this->assertLessThanOrEqual(2, max($marks), 'no line is marked beyond its own units');
    }

    public function test_an_uncounted_product_is_marked_even_with_the_switch_on(): void
    {
        $gift = $this->product('Gift', Ask::NO);

        $id = $this->sell([[$gift, 2]])->assertSuccessful()->json('data.id');

        $this->assertSame([2], $this->marks($id));
    }

    public function test_a_counted_product_is_still_refused_with_the_switch_on(): void
    {
        $this->sell([[$this->soap, 1]])->assertStatus(422);

        $this->assertSame(0, Stock::where('model_type', Order::class)->count());
    }

    // ------------------------------------------------------------ website orders and other movements

    public function test_a_paid_online_order_is_marked_against_the_shop_total(): void
    {
        $this->holds($this->soap, $this->main, 1);
        $this->holds($this->soap, $this->outlet('Second'), 1);

        // An online delivery order has no branch: its rows come off the shop
        // as a whole. Written provisional, then taken when payment arrives,
        // exactly as PaymentService does it.
        Stock::create([
            'product_id' => $this->soap->id, 'outlet_id' => null, 'model_type' => Order::class, 'model_id' => 9001,
            'item_type' => Product::class, 'item_id' => $this->soap->id, 'quantity' => -3, 'status' => Status::INACTIVE,
        ]);
        $placed = Stock::where(['model_id' => 9001, 'model_type' => Order::class, 'status' => Status::INACTIVE])->get();
        Stock::where(['model_id' => 9001, 'model_type' => Order::class])->update(['status' => Status::ACTIVE]);

        $guard = app(StockGuard::class);
        $guard->settle($guard->changesOf($placed, 1, false), false);

        $this->assertSame([1], $this->marks(9001), 'the shop held 2 of the 3');
    }

    public function test_purchases_transfers_and_damage_are_never_marked(): void
    {
        $this->switchOff();
        Stock::create([
            'product_id' => $this->soap->id, 'outlet_id' => $this->main->id, 'model_type' => 'App\Models\Damage', 'model_id' => 1,
            'item_type' => Product::class, 'item_id' => $this->soap->id, 'quantity' => -4, 'status' => Status::ACTIVE,
        ]);
        $rows = Stock::where('model_type', 'App\Models\Damage')->get();

        $guard = app(StockGuard::class);
        $guard->settle($guard->changesOf($rows), false);

        $this->assertSame(0, (int) Stock::where('model_type', 'App\Models\Damage')->value('beyond_stock'));
    }
}
