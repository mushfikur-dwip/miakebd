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
use App\Models\Order;
use App\Models\OrderArea;
use App\Models\PaymentGateway;
use App\Models\Product;
use App\Models\Stock;
use App\Models\Transaction;
use App\Models\User;
use App\Support\PaymentLink;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Two ways the wallet lost a customer's money:
 *
 * - Posting the wallet payment again from a browser that had opened the
 *   payment page debited the balance again on an order already paid - one
 *   payment transaction, two debits.
 * - A checkout paid in full from the wallet was only committed by the success
 *   page. When that page never opened, the order stayed inactive and the next
 *   checkout deleted it, balance already debited and never refunded.
 */
class WalletPaymentSafetyTest extends TestCase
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
        // Not fillable: the wallet is only ever moved by the code under test.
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

    private function balance(): float
    {
        return (float) $this->customer->fresh()->balance;
    }

    // ---- paying an existing order from the wallet ---------------------------

    private function unpaidOrder(float $total): Order
    {
        $order = Order::create([
            'user_id' => $this->customer->id, 'order_type' => OrderType::DELIVERY, 'subtotal' => $total, 'total' => $total,
            'discount' => 0, 'tax' => 0, 'shipping_charge' => 0, 'status' => OrderStatus::PENDING,
            'payment_status' => PaymentStatus::UNPAID, 'source' => 5, 'payment_method' => 3, 'active' => Ask::NO,
            'order_datetime' => now(),
        ]);
        $order->update(['order_serial_no' => '241026' . $order->id]);

        return $order->fresh();
    }

    /** The browser opens the payment page (which grants this session the order) and submits the wallet. */
    private function payFromWallet(Order $order): void
    {
        $this->get("/payment/credit/pay/{$order->id}?token=" . PaymentLink::token($order->id));

        $location = $this->post("/payment/{$order->id}/pay", ['paymentMethod' => 'credit'])->headers->get('Location');
        if ($location && str_contains($location, '/success')) {
            // The gateway's own redirect to its success handler, as the browser would follow it.
            $this->get($location);
        }
    }

    public function test_the_wallet_is_debited_once_however_often_the_payment_is_resubmitted(): void
    {
        $order = $this->unpaidOrder(100);

        $this->payFromWallet($order);
        $this->assertEquals(1900, $this->balance());
        $this->assertSame(PaymentStatus::PAID, (int) $order->fresh()->payment_status);

        // The same browser posts the payment form again, twice.
        $this->payFromWallet($order);
        $this->payFromWallet($order);

        $this->assertEquals(1900, $this->balance(), 'one order, one debit');
        $this->assertSame(1, Transaction::where('order_id', $order->id)->where('type', 'payment')->count());
    }

    // ---- checkout paid in full from the wallet ------------------------------

    private function checkout(array $overrides = []): \Illuminate\Testing\TestResponse
    {
        $line = [
            'product_id' => $this->product->id, 'variation_id' => 0, 'variation_names' => '', 'sku' => 'SERUM1',
            'price' => 500, 'quantity' => 2, 'discount' => 0, 'total_tax' => 0, 'subtotal' => 1000, 'total' => 1000,
            'taxes' => [], 'price_source' => 'catalogue',
        ];

        return $this->postJson('/api/frontend/order', $overrides + [
            'subtotal' => 1000, 'discount' => 0, 'tax' => 0, 'shipping_charge' => 95, 'total' => 1095,
            'order_type' => OrderType::DELIVERY, 'shipping_id' => $this->address->id, 'billing_id' => $this->address->id,
            'outlet_id' => null, 'coupon_id' => 0, 'source' => 5, 'payment_method' => 1, 'wallet_discount' => 0,
            'products' => json_encode([$line]),
        ]);
    }

    public function test_an_order_paid_in_full_from_the_wallet_is_committed_as_it_is_debited(): void
    {
        $id    = $this->checkout(['wallet_discount' => 1095])->assertCreated()->json('data.id');
        $order = Order::findOrFail($id);

        Event::assertDispatchedTimes(SendOrderSms::class, 1);
        Event::assertDispatchedTimes(SendOrderGotSms::class, 1);
        $this->get('/payment/successful/' . $id)->assertRedirect();
        Event::assertDispatchedTimes(SendOrderSms::class, 1);
        Event::assertDispatchedTimes(SendOrderGotSms::class, 1);
        $this->assertEquals(905, $this->balance());
        $this->assertSame(Ask::YES, (int) $order->active, 'a paid order is a placed order');
        $this->assertSame(PaymentStatus::PAID, (int) $order->payment_status);
        $this->assertSame(0, Stock::where(['model_id' => $id, 'model_type' => Order::class, 'status' => Status::INACTIVE])->count());
        $this->assertSame(1, Transaction::where('order_id', $id)->where('payment_method', 'wallet')->where('sign', '-')->count());
    }

    public function test_the_next_checkout_leaves_a_wallet_paid_order_and_its_money_alone(): void
    {
        $first = $this->checkout(['wallet_discount' => 1095])->assertCreated()->json('data.id');

        // The success page never opened; the customer comes back and orders again.
        $this->checkout()->assertCreated();

        $this->assertNotNull(Order::find($first), 'the paid order is not an abandoned draft');
        $this->assertEquals(905, $this->balance());
    }

    /** Orders left inactive by the old code, their balance already gone. */
    public function test_discarding_an_old_inactive_wallet_order_refunds_what_it_debited(): void
    {
        $stale = Order::create([
            'user_id' => $this->customer->id, 'order_type' => OrderType::DELIVERY, 'subtotal' => 300, 'total' => 300,
            'wallet_discount' => 300, 'discount' => 0, 'tax' => 0, 'shipping_charge' => 0, 'status' => OrderStatus::PENDING,
            'payment_status' => PaymentStatus::UNPAID, 'source' => 5, 'payment_method' => 3, 'active' => Ask::NO,
            'order_datetime' => now()->subHours(2),
        ]);
        // Genuinely old: a draft of the last few minutes is left alone now, in
        // case its payment is still running (PaymentDraftRetentionTest).
        $stale->forceFill(['created_at' => now()->subHours(2)])->save();
        Transaction::create([
            'order_id' => $stale->id, 'transaction_no' => 'TXN-old', 'amount' => 300, 'payment_method' => 'wallet',
            'type' => 'payment', 'sign' => '-', 'user_id' => $this->customer->id, 'balance_before' => 2000, 'balance_after' => 1700,
        ]);
        $this->customer->forceFill(['balance' => 1700])->save();

        $this->checkout()->assertCreated();

        $this->assertNull(Order::find($stale->id));
        $this->assertEquals(2000, $this->balance(), 'the debit is refunded when the draft is discarded');

        $refund = Transaction::where('order_id', $stale->id)->where('sign', '+')->sole();
        $this->assertEquals(300, (float) $refund->amount);
        $this->assertEquals(2000, (float) $refund->balance_after);
    }
}
