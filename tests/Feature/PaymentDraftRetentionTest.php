<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Role as EnumRole;
use App\Enums\ShippingMethod;
use App\Enums\Status;
use App\Events\SendLowStockTelegram;
use App\Events\SendOrderGotMail;
use App\Events\SendOrderGotPush;
use App\Events\SendOrderGotSms;
use App\Events\SendOrderMail;
use App\Events\SendOrderPush;
use App\Events\SendOrderSms;
use App\Models\Address;
use App\Models\CapturePaymentNotification;
use App\Models\Order;
use App\Models\OrderArea;
use App\Models\PaymentGateway;
use App\Models\Product;
use App\Models\Stock;
use App\Models\Transaction;
use App\Models\User;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * A new checkout clears the customer's leftover drafts - the unfinished
 * orders a cart leaves behind - and hard-deletes them, Order having no soft
 * deletes. It made no exception for a draft whose payment was still running:
 * the customer who left the gateway page open, went back and ordered again,
 * then finished paying in the old tab, had the callback land on an order id
 * that no longer existed. A draft with a capture row, or one only minutes
 * old, is left alone now; everything else is discarded exactly as before.
 */
class PaymentDraftRetentionTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;
    private Product $product;
    private Address $address;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([SendOrderMail::class, SendOrderSms::class, SendOrderPush::class, SendOrderGotMail::class,
            SendOrderGotSms::class, SendOrderGotPush::class, SendLowStockTelegram::class]);

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Settings::group('shipping_setup')->set([
            'shipping_setup_method'                 => ShippingMethod::AREA_WISE,
            'shipping_setup_flat_rate_wise_cost'    => 130,
            'shipping_setup_area_wise_default_cost' => 120,
        ]);
        OrderArea::create(['country' => 'Bangladesh', 'state' => 'Dhaka', 'shipping_cost' => 95, 'status' => Status::ACTIVE]);

        foreach (['credit' => 'Wallet', 'cashondelivery' => 'Cash On Delivery'] as $slug => $name) {
            PaymentGateway::create(['name' => $name, 'slug' => $slug, 'status' => Activity::ENABLE]);
        }

        $this->customer = User::create([
            'name' => 'Rima', 'username' => 'rima', 'email' => 'rima@example.com', 'password' => bcrypt('secret123'),
            'phone' => '01711111111', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $this->customer->forceFill(['balance' => 2000])->save();
        $this->customer->assignRole(EnumRole::CUSTOMER);
        Sanctum::actingAs($this->customer);

        $this->address = Address::create([
            'user_id' => $this->customer->id, 'full_name' => 'Rima', 'phone' => '01711111111', 'country_code' => '+880',
            'country' => 'Bangladesh', 'state' => 'Dhaka', 'address' => 'House 1',
        ]);

        $this->product = Product::create([
            'name' => 'Serum', 'slug' => 'serum', 'sku' => 'SERUM1', 'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES,
            'buying_price' => 100, 'selling_price' => 500, 'variation_price' => 500, 'maximum_purchase_quantity' => 100,
        ]);
        Stock::create([
            'product_id' => $this->product->id, 'outlet_id' => null, 'model_type' => Product::class,
            'model_id' => $this->product->id, 'item_type' => Product::class, 'item_id' => $this->product->id,
            'quantity' => 500, 'status' => Status::ACTIVE,
        ]);
    }

    /** A leftover draft of the kind a cart abandons, $minutesAgo old. */
    private function draft(int $minutesAgo, float $total = 300): Order
    {
        $order = Order::create([
            'user_id' => $this->customer->id, 'order_type' => OrderType::DELIVERY, 'subtotal' => $total, 'total' => $total,
            'discount' => 0, 'tax' => 0, 'shipping_charge' => 0, 'status' => OrderStatus::PENDING,
            'payment_status' => PaymentStatus::UNPAID, 'source' => 5, 'payment_method' => 3, 'active' => Ask::NO,
            'order_datetime' => now()->subMinutes($minutesAgo),
        ]);
        $order->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();
        Stock::create([
            'product_id' => $this->product->id, 'outlet_id' => null, 'model_type' => Order::class,
            'model_id' => $order->id, 'item_type' => Product::class, 'item_id' => $this->product->id,
            'quantity' => -1, 'status' => Status::INACTIVE,
        ]);

        return $order->fresh();
    }

    private function checkout(): \Illuminate\Testing\TestResponse
    {
        $line = [
            'product_id' => $this->product->id, 'variation_id' => 0, 'variation_names' => '', 'sku' => 'SERUM1',
            'price' => 500, 'quantity' => 2, 'discount' => 0, 'total_tax' => 0, 'subtotal' => 1000, 'total' => 1000,
            'taxes' => [], 'price_source' => 'catalogue',
        ];

        return $this->postJson('/api/frontend/order', [
            'subtotal' => 1000, 'discount' => 0, 'tax' => 0, 'shipping_charge' => 95, 'total' => 1095,
            'order_type' => OrderType::DELIVERY, 'shipping_id' => $this->address->id, 'billing_id' => $this->address->id,
            'outlet_id' => null, 'coupon_id' => 0, 'source' => 5, 'payment_method' => 1, 'wallet_discount' => 0,
            'products' => json_encode([$line]),
        ]);
    }

    public function test_a_draft_with_a_payment_session_in_flight_is_kept(): void
    {
        $draft = $this->draft(120);
        CapturePaymentNotification::create(['order_id' => $draft->id, 'token' => '1234567890', 'created_at' => now()]);

        $this->checkout()->assertCreated();

        $this->assertNotNull(Order::find($draft->id), 'the callback still has an order to land on');
        $this->assertSame(1, Stock::where(['model_id' => $draft->id, 'model_type' => Order::class, 'status' => Status::INACTIVE])->count());
    }

    /** Minutes old: the gateways that write no capture row have nothing else to go on. */
    public function test_a_draft_only_minutes_old_is_kept(): void
    {
        $draft = $this->draft(2);

        $this->checkout()->assertCreated();

        $this->assertNotNull(Order::find($draft->id));
    }

    public function test_an_untouched_old_draft_is_still_discarded(): void
    {
        $draft = $this->draft(120);

        $this->checkout()->assertCreated();

        $this->assertNull(Order::find($draft->id));
        $this->assertSame(0, Stock::where(['model_id' => $draft->id, 'model_type' => Order::class])->count());
    }

    /** And its wallet money still comes back with it. */
    public function test_an_old_wallet_debited_draft_is_discarded_and_refunded(): void
    {
        $draft = $this->draft(120);
        $draft->update(['wallet_discount' => 300]);
        Transaction::create([
            'order_id' => $draft->id, 'transaction_no' => 'TXN-old', 'amount' => 300, 'payment_method' => 'wallet',
            'type' => 'payment', 'sign' => '-', 'user_id' => $this->customer->id, 'balance_before' => 2000, 'balance_after' => 1700,
        ]);
        $this->customer->forceFill(['balance' => 1700])->save();

        $this->checkout()->assertCreated();

        $this->assertNull(Order::find($draft->id));
        $this->assertEquals(2000, (float) $this->customer->fresh()->balance);
    }
}
