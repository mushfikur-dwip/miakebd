<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\OrderType;
use App\Enums\Role as EnumRole;
use App\Enums\ShippingMethod;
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
use App\Models\OrderArea;
use App\Models\PaymentGateway;
use App\Models\Product;
use App\Models\Stock;
use App\Models\User;
use App\Support\PaymentLink;
use App\Support\StockPolicy;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Checkout only refuses what the shelf cannot cover at the moment the draft
 * is written; the draft itself holds no stock. So two customers who both
 * reached checkout for the last unit could both have their cash-on-delivery
 * confirmation accepted: the confirmation flipped the order's stock rows to
 * active without looking at the shelf, and stock went to -1 with the "stock
 * cannot be zero" switch on. The confirmation now re-checks the shelf under
 * lock, through StockGuard, and the second one is refused - as is an order
 * whose product was taken off sale after the draft was written.
 */
class CodConfirmationStockTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([SendOrderMail::class, SendOrderSms::class, SendOrderPush::class, SendOrderGotMail::class,
            SendOrderGotSms::class, SendOrderGotPush::class, SendLowStockTelegram::class, SendOnlineOrderTelegram::class]);

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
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

        $this->product = Product::create([
            'name' => 'Serum', 'slug' => 'serum', 'sku' => 'SERUM1', 'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES,
            'buying_price' => 100, 'selling_price' => 500, 'variation_price' => 500, 'maximum_purchase_quantity' => 100,
        ]);
        // The last one.
        Stock::create([
            'product_id' => $this->product->id, 'outlet_id' => null, 'model_type' => Product::class,
            'model_id' => $this->product->id, 'item_type' => Product::class, 'item_id' => $this->product->id,
            'quantity' => 1, 'status' => Status::ACTIVE,
        ]);
    }

    private function customer(): User
    {
        $n    = ++$this->sequence;
        $user = User::create([
            'name' => 'Customer ' . $n, 'username' => 'customer' . $n, 'email' => 'customer' . $n . '@example.com',
            'password' => bcrypt('secret123'), 'phone' => '0171111111' . $n, 'country_code' => '+880',
            'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $user->assignRole(EnumRole::CUSTOMER);

        return $user;
    }

    /** A checkout draft for one unit, as the storefront writes it. */
    private function draft(User $customer): Order
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($customer);

        $address = Address::create([
            'user_id' => $customer->id, 'full_name' => $customer->name, 'phone' => $customer->phone, 'country_code' => '+880',
            'country' => 'Bangladesh', 'state' => 'Dhaka', 'address' => 'House 1',
        ]);
        $line = [
            'product_id' => $this->product->id, 'variation_id' => 0, 'variation_names' => '', 'sku' => 'SERUM1',
            'price' => 500, 'quantity' => 1, 'discount' => 0, 'total_tax' => 0, 'subtotal' => 500, 'total' => 500,
            'taxes' => [], 'price_source' => 'catalogue',
        ];

        $id = $this->postJson('/api/frontend/order', [
            'subtotal' => 500, 'discount' => 0, 'tax' => 0, 'shipping_charge' => 95, 'total' => 595,
            'order_type' => OrderType::DELIVERY, 'shipping_id' => $address->id, 'billing_id' => $address->id,
            'outlet_id' => null, 'coupon_id' => 0, 'source' => 5, 'payment_method' => 1, 'wallet_discount' => 0,
            'products' => json_encode([$line]),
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

    private function onShelf(): int
    {
        return (int) Stock::where('item_type', Product::class)->where('item_id', $this->product->id)
            ->where('status', Status::ACTIVE)->sum('quantity');
    }

    private function heldByOrder(Order $order, int $status): int
    {
        return Stock::where(['model_id' => $order->id, 'model_type' => Order::class, 'status' => $status])->count();
    }

    public function test_only_the_first_confirmation_takes_the_last_unit(): void
    {
        $first  = $this->draft($this->customer());
        $second = $this->draft($this->customer());

        $this->confirm($first);
        $this->assertSame(Ask::YES, (int) $first->fresh()->active);
        $this->assertSame(0, $this->onShelf());

        $this->confirm($second);
        $this->assertSame(Ask::NO, (int) $second->fresh()->active, 'the second confirmation is refused');
        $this->assertSame(0, $this->onShelf(), 'the shelf never goes below zero');
        $this->assertSame(1, $this->heldByOrder($second, Status::INACTIVE), 'its stock rows stay provisional');
    }

    public function test_with_the_switch_off_both_go_through_and_the_shelf_shows_the_shortfall(): void
    {
        Settings::group(StockPolicy::GROUP)->set([StockPolicy::KEY => Ask::NO]);
        app(StockPolicy::class)->forget();

        $first  = $this->draft($this->customer());
        $second = $this->draft($this->customer());

        $this->confirm($first);
        $this->confirm($second);

        $this->assertSame(Ask::YES, (int) $second->fresh()->active);
        $this->assertSame(-1, $this->onShelf());
    }

    public function test_with_the_switch_off_the_order_past_the_shelf_is_marked(): void
    {
        Settings::group(StockPolicy::GROUP)->set([StockPolicy::KEY => Ask::NO]);
        app(StockPolicy::class)->forget();

        $first  = $this->draft($this->customer());
        $second = $this->draft($this->customer());
        $this->confirm($first);
        $this->confirm($second);

        $beyond = fn(Order $order) => (int) Stock::where(['model_type' => Order::class, 'model_id' => $order->id])->sum('beyond_stock');
        $this->assertSame(0, $beyond($first), 'the last unit covered the first order');
        $this->assertSame(1, $beyond($second), 'the second was sold beyond stock');
    }

    public function test_a_product_taken_off_sale_after_checkout_cannot_be_confirmed(): void
    {
        $order = $this->draft($this->customer());
        $this->product->update(['status' => Status::INACTIVE]);

        $this->confirm($order);

        $this->assertSame(Ask::NO, (int) $order->fresh()->active);
        $this->assertSame(1, $this->onShelf());
        $this->assertSame(1, $this->heldByOrder($order, Status::INACTIVE));
    }
}
