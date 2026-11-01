<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Source;
use App\Enums\Status;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Stock;
use App\Models\User;
use App\Services\SoldBeyondStockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Sold beyond stock (2026-10-31): the report adds up, per item, the units
 * sold beyond stock, and lists one item's orders. Cancelled and rejected
 * orders (reversed till sales included) are left out.
 */
class SoldBeyondStockServiceTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $main;
    private Outlet $second;
    private Product $soap;
    private Product $shampoo;
    private User $customer;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->main     = $this->outlet('Main');
        $this->second   = $this->outlet('Second');
        $this->soap     = $this->product('Soap');
        $this->shampoo  = $this->product('Shampoo');
        $this->customer = User::create([
            'name' => 'Rina', 'username' => 'rina', 'email' => 'rina@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
    }

    private function outlet(string $name): Outlet
    {
        return Outlet::create([
            'name' => $name, 'email' => strtolower($name) . '@example.test', 'phone' => '01700000000', 'city' => 'Rangpur',
            'state' => 'Rangpur', 'zip_code' => '5400', 'address' => $name . ', Rangpur', 'status' => Status::ACTIVE,
        ]);
    }

    private function product(string $name): Product
    {
        return Product::create([
            'name' => $name, 'slug' => strtolower($name), 'sku' => strtoupper($name) . '1', 'status' => Status::ACTIVE,
            'can_purchasable' => Ask::YES, 'buying_price' => 100, 'selling_price' => 150, 'variation_price' => 150,
        ]);
    }

    /** A sale of one product that went $beyond units past stock. Online when $outlet is null. */
    private function sale(Product $product, ?Outlet $outlet, int $beyond, string $date = '2026-10-15 12:00:00',
                          int $status = OrderStatus::DELIVERED): Order
    {
        $order = Order::create([
            'order_serial_no' => 'S' . (++$this->sequence), 'user_id' => $this->customer->id, 'outlet_id' => $outlet?->id,
            'subtotal' => 450, 'total' => 450, 'order_type' => $outlet ? OrderType::POS : OrderType::DELIVERY,
            'source' => $outlet ? Source::POS : Source::WEB, 'order_datetime' => $date, 'status' => $status,
            'payment_status' => PaymentStatus::PAID, 'active' => Ask::YES,
        ]);
        Stock::create([
            'product_id' => $product->id, 'outlet_id' => $outlet?->id, 'model_type' => Order::class, 'model_id' => $order->id,
            'item_type' => Product::class, 'item_id' => $product->id, 'sku' => $product->sku, 'quantity' => -$beyond - 1,
            'price' => 150, 'subtotal' => 450, 'total' => 450, 'status' => Status::ACTIVE,
        ])->forceFill(['beyond_stock' => $beyond])->save();

        return $order;
    }

    /** item name => [units, orders], in report order. */
    private function summary(array $filters = []): array
    {
        $rows = app(SoldBeyondStockService::class)->items($filters + ['from_date' => '2026-10-01', 'to_date' => '2026-10-31']);

        return collect($rows)->mapWithKeys(fn($row) => [$row['product_name'] => [$row['units'], $row['orders']]])->all();
    }

    public function test_items_add_up_units_and_orders_per_item_most_first(): void
    {
        $this->sale($this->soap, $this->main, 2);
        $this->sale($this->soap, $this->second, 1);
        $this->sale($this->soap, null, 3);
        $this->sale($this->shampoo, $this->main, 5);

        $this->assertSame(['Soap' => [6, 3], 'Shampoo' => [5, 1]], $this->summary());
    }

    public function test_the_date_window_is_inclusive_on_the_order_date(): void
    {
        $this->sale($this->soap, $this->main, 1, '2026-10-01 00:05:00');
        $this->sale($this->soap, $this->main, 2, '2026-10-31 23:55:00');
        $this->sale($this->soap, $this->main, 4, '2026-11-01 00:01:00');
        $this->sale($this->soap, $this->main, 8, '2026-09-30 23:59:00');

        $this->assertSame(['Soap' => [3, 2]], $this->summary());
    }

    public function test_a_branch_or_online_narrows_it(): void
    {
        $this->sale($this->soap, $this->main, 2);
        $this->sale($this->soap, null, 3);
        $this->sale($this->shampoo, $this->second, 5);

        $this->assertSame(['Soap' => [2, 1]], $this->summary(['outlet_id' => $this->main->id]));
        $this->assertSame(['Soap' => [3, 1]], $this->summary(['outlet_id' => 0]), '0 is the website');
    }

    /**
     * Products whose stock is never counted are sold "beyond stock" on almost
     * every sale; the report says which they are so they can be told apart.
     */
    public function test_each_item_says_whether_its_stock_is_counted(): void
    {
        $this->shampoo->forceFill(['can_purchasable' => Ask::NO])->save();
        $this->sale($this->soap, $this->main, 2);
        $this->sale($this->shampoo, $this->main, 5);

        $rows = collect(app(SoldBeyondStockService::class)->items(['from_date' => '2026-10-01', 'to_date' => '2026-10-31']))
            ->keyBy('product_name');
        $this->assertTrue($rows['Soap']['counted']);
        $this->assertFalse($rows['Shampoo']['counted']);
    }

    public function test_cancelled_and_reversed_sales_are_left_out(): void
    {
        $this->sale($this->soap, $this->main, 2);
        $this->sale($this->soap, $this->main, 4, '2026-10-15 12:00:00', OrderStatus::CANCELED);
        $this->sale($this->soap, null, 9, '2026-10-15 12:00:00', OrderStatus::REJECTED);

        $this->assertSame(['Soap' => [2, 1]], $this->summary());
    }

    public function test_orders_lists_one_items_sales(): void
    {
        $a = $this->sale($this->soap, $this->main, 2, '2026-10-10 10:00:00');
        $b = $this->sale($this->soap, null, 3, '2026-10-12 10:00:00');
        $this->sale($this->shampoo, $this->main, 5);

        $rows = app(SoldBeyondStockService::class)->orders([
            'from_date' => '2026-10-01', 'to_date' => '2026-10-31',
            'item_type' => Product::class, 'item_id' => $this->soap->id,
        ]);

        $this->assertSame([
            [$b->id, $b->order_serial_no, null, 'online', 3],
            [$a->id, $a->order_serial_no, 'Main', 'pos', 2],
        ], array_map(fn($row) => [$row['order_id'], $row['order_serial_no'], $row['branch_name'], $row['source'], $row['units']], $rows),
            'newest first');
    }
}
