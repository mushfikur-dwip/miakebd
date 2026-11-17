<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OrderType;
use App\Enums\PosPaymentMethod;
use App\Enums\Role as EnumRole;
use App\Enums\Source;
use App\Enums\Status;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\StocksShelves;
use Tests\TestCase;

/**
 * The till's sale lines were never checked: `products` is a JSON string and
 * ValidJsonOrder only asked for a non-empty array of objects. posOrderStore
 * writes -quantity into the stock row, and StockGuard only ever refuses a
 * movement that ENDS below zero - so a line of quantity -50 ADDED fifty units
 * to a branch's shelf with no stock entry, no PIN and nothing in the
 * adjustment history, and the Sold Beyond Stock marks and branch figures went
 * with it. The storefront has had this guard (OrderTotals::assertQuantities)
 * since the negative-line fix; the till now uses the same one.
 */
class PosLineQuantityTest extends TestCase
{
    use RefreshDatabase;
    use StocksShelves;

    private Outlet $outlet;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([SendPosOrderSms::class, SendPosOrderTelegram::class, SendOrderMail::class, SendOrderSms::class, SendOrderPush::class]);

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        Permission::findOrCreate('pos', 'sanctum');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $cashier = $this->user('Cashier', EnumRole::POS_OPERATOR);
        $cashier->givePermissionTo('pos');
        Sanctum::actingAs($cashier);

        $this->outlet = Outlet::create([
            'name' => 'Main', 'email' => 'main@example.test', 'phone' => '01700000000', 'city' => 'Dhaka',
            'state' => 'Dhaka', 'zip_code' => '1212', 'address' => 'Main, Dhaka', 'status' => Status::ACTIVE,
        ]);

        $this->product = Product::create([
            'name' => 'Soap', 'slug' => 'soap', 'sku' => 'SOAP1', 'status' => Status::ACTIVE,
            'can_purchasable' => Ask::YES, 'buying_price' => 100, 'selling_price' => 150, 'variation_price' => 150,
        ]);
        $this->stockUp($this->product, $this->outlet);
    }

    private function user(string $name, int $role): User
    {
        $user = User::create([
            'name' => $name, 'username' => strtolower($name) . uniqid(), 'email' => uniqid() . '@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function ringUp(mixed $quantity): TestResponse
    {
        return $this->postJson('/api/admin/pos', [
            'customer_id'         => $this->user('Walk In', EnumRole::CUSTOMER)->id,
            'outlet_id'           => $this->outlet->id,
            'subtotal'            => 150,
            'discount'            => 0,
            'tax'                 => 0,
            'total'               => 150,
            'order_type'          => OrderType::POS,
            'source'              => Source::POS,
            'pos_payment_method'  => PosPaymentMethod::CASH,
            'pos_received_amount' => 200,
            'products'            => json_encode([[
                'product_id'      => $this->product->id,
                'variation_id'    => 0,
                'variation_names' => null,
                'sku'             => 'SOAP1',
                'price'           => 150,
                'quantity'        => $quantity,
                'discount'        => 0,
                'total_tax'       => 0,
                'subtotal'        => 150,
                'total'           => 150,
                'taxes'           => [],
            ]]),
        ]);
    }

    public static function impossibleQuantities(): array
    {
        return [
            'negative, which adds stock' => [-50],
            'a fraction'                 => [0.5],
            'nothing at all'             => [0],
            'absurdly large'             => [1000000000],
        ];
    }

    #[DataProvider('impossibleQuantities')]
    public function test_an_impossible_sale_line_is_refused_and_nothing_is_written(mixed $quantity): void
    {
        $this->ringUp($quantity)
            ->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.invalid_order_quantity'));

        $this->assertSame(0, Order::count());
        $this->assertSame(0, Stock::where('model_type', Order::class)->count());
    }

    public function test_an_ordinary_sale_still_rings_up(): void
    {
        $this->ringUp(2)->assertSuccessful();

        $this->assertSame(1, Order::count());
        $this->assertSame(-2, (int) Stock::where('model_type', Order::class)->value('quantity'));
    }

    /**
     * The rule behind `products` answered one hard-coded English sentence to
     * every shopper and cashier, whatever language they were using.
     */
    public function test_an_unreadable_products_field_is_refused_in_the_right_language(): void
    {
        $this->postJson('/api/admin/pos', [
            'customer_id'         => $this->user('Walk In', EnumRole::CUSTOMER)->id,
            'outlet_id'           => $this->outlet->id,
            'subtotal'            => 150, 'discount' => 0, 'tax' => 0, 'total' => 150,
            'order_type'          => OrderType::POS,
            'source'              => Source::POS,
            'pos_payment_method'  => PosPaymentMethod::CASH,
            'pos_received_amount' => 200,
            'products'            => '[]',
        ])
            ->assertStatus(422)
            ->assertJsonPath('errors.products.0', trans('all.message.invalid_order_products'));
    }

    /** Quantities arrive from the till as JSON strings on some screens. */
    public function test_a_quantity_sent_as_a_string_still_rings_up(): void
    {
        $this->ringUp('3')->assertSuccessful();

        $this->assertSame(-3, (int) Stock::where('model_type', Order::class)->value('quantity'));
    }
}
