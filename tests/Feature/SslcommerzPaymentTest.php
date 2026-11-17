<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\GatewayMode;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Status;
use App\Events\SendOrderGotMail;
use App\Events\SendOrderGotPush;
use App\Events\SendOrderGotSms;
use App\Events\SendOrderMail;
use App\Events\SendOrderPush;
use App\Events\SendOrderSms;
use App\Http\PaymentGateways\Gateways\Sslcommerz;
use App\Models\CapturePaymentNotification;
use App\Models\Currency;
use App\Models\GatewayOption;
use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\Transaction;
use App\Models\User;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Tests\Support\FakeSslcommerz;
use Tests\TestCase;

/**
 * SSLCommerz callbacks.
 *
 * The val_id is confirmed with SSLCommerz and the amount and currency are
 * compared to the order - but nothing used to tie the confirmed payment to
 * THIS order. The tran_id minted when the payment started was thrown away, and
 * there was no check that the bank transaction had already settled another
 * order (Bkash::success() has both). So one real payment settled every order
 * of the same total: the shopper placed two identical carts, paid one, and
 * replayed ?val_id=X onto the other.
 *
 * These are the same four guards PaymentSecurityTest pins for bKash.
 */
class SslcommerzPaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([SendOrderMail::class, SendOrderSms::class, SendOrderPush::class,
            SendOrderGotMail::class, SendOrderGotSms::class, SendOrderGotPush::class]);

        $currency = Currency::create([
            'name' => 'Taka', 'symbol' => '৳', 'code' => 'BDT', 'is_cryptocurrency' => Ask::NO, 'exchange_rate' => 1,
        ]);
        Settings::group('site')->set(['site_default_currency' => $currency->id]);

        $gateway = PaymentGateway::create(['name' => 'SSLCommerz', 'slug' => 'sslcommerz', 'status' => Activity::ENABLE]);
        foreach (['sslcommerz_mode' => GatewayMode::SANDBOX, 'sslcommerz_store_id' => 'store',
                     'sslcommerz_store_password' => 'pass'] as $option => $value) {
            GatewayOption::create([
                'model_id' => $gateway->id, 'model_type' => PaymentGateway::class,
                'option' => $option, 'value' => $value, 'type' => 5, 'activities' => '',
            ]);
        }

        $this->customer = User::create([
            'name' => 'Rima', 'username' => 'rima', 'email' => 'rima@example.com', 'password' => bcrypt('secret123'),
            'phone' => '01711111111', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
    }

    private function order(float $total): Order
    {
        $order = Order::create([
            'user_id' => $this->customer->id, 'order_type' => OrderType::DELIVERY, 'subtotal' => $total,
            'total' => $total, 'discount' => 0, 'tax' => 0, 'shipping_charge' => 0, 'status' => OrderStatus::PENDING,
            'payment_status' => PaymentStatus::UNPAID, 'source' => 5, 'payment_method' => 3, 'active' => Ask::NO,
            'order_datetime' => now(),
        ]);
        $order->update(['order_serial_no' => '210926' . $order->id]);

        return $order->fresh();
    }

    /** The tran_id the gateway mints when the payment starts, as payment() stores it. */
    private function started(Order $order, string $tranId): void
    {
        CapturePaymentNotification::create(['order_id' => $order->id, 'token' => $tranId, 'created_at' => now()]);
    }

    /** What SSLCommerz's validation API answered, without going near it. */
    private function sslcommerzSays(array $validation): Sslcommerz
    {
        FakeSslcommerz::$validation = $validation + [
            'status' => 'VALID', 'currency' => 'BDT',
        ];

        return new FakeSslcommerz;
    }

    private function sendCallback(Sslcommerz $gateway, Order $order, string $valId = 'VAL1')
    {
        return $gateway->success($order, new Request(['val_id' => $valId]));
    }

    public function test_a_validated_payment_settles_the_order_it_was_started_for(): void
    {
        $order = $this->order(5000);
        $this->started($order, 'SSLCZ_A');

        $gateway = $this->sslcommerzSays(['amount' => '5000', 'tran_id' => 'SSLCZ_A', 'bank_tran_id' => 'BTX1']);
        $response = $this->sendCallback($gateway, $order);

        $this->assertSame(route('payment.successful', ['order' => $order]), $response->getTargetUrl());
        $this->assertSame(PaymentStatus::PAID, (int) $order->fresh()->payment_status);
        $this->assertDatabaseHas('transactions', ['order_id' => $order->id, 'transaction_no' => 'BTX1']);
    }

    public function test_one_bank_transaction_cannot_settle_two_orders(): void
    {
        $first  = $this->order(5000);
        $second = $this->order(5000);
        Transaction::create([
            'order_id' => $first->id, 'transaction_no' => 'BTX2', 'amount' => 5000, 'payment_method' => 'sslcommerz',
            'sign' => '+', 'type' => 'payment', 'user_id' => $this->customer->id,
        ]);
        // The second order was started too, so only the bank_tran_id stands
        // between the replay and a free order.
        $this->started($second, 'SSLCZ_B');

        $gateway = $this->sslcommerzSays(['amount' => '5000', 'tran_id' => 'SSLCZ_B', 'bank_tran_id' => 'BTX2']);
        $this->sendCallback($gateway, $second);

        $this->assertSame(PaymentStatus::UNPAID, (int) $second->fresh()->payment_status);
        $this->assertSame(Ask::NO, (int) $second->fresh()->active);
        $this->assertSame(1, Transaction::where('transaction_no', 'BTX2')->count());
    }

    public function test_a_payment_started_for_another_order_cannot_settle_this_one(): void
    {
        $paid  = $this->order(5000);
        $other = $this->order(5000);
        $this->started($paid, 'SSLCZ_C');
        $this->started($other, 'SSLCZ_D');

        // The validated payment names the tran_id of $paid, but the callback
        // arrives on $other's success URL.
        $gateway = $this->sslcommerzSays(['amount' => '5000', 'tran_id' => 'SSLCZ_C', 'bank_tran_id' => 'BTX3']);
        $this->sendCallback($gateway, $other);

        $this->assertSame(PaymentStatus::UNPAID, (int) $other->fresh()->payment_status);
        $this->assertSame(0, Transaction::where('order_id', $other->id)->count());
    }

    public function test_a_validation_without_a_bank_transaction_id_cannot_settle(): void
    {
        $order = $this->order(5000);
        $this->started($order, 'SSLCZ_E');

        $gateway = $this->sslcommerzSays(['amount' => '5000', 'tran_id' => 'SSLCZ_E']);
        $this->sendCallback($gateway, $order);

        $this->assertSame(PaymentStatus::UNPAID, (int) $order->fresh()->payment_status);
        $this->assertSame(0, Transaction::where('order_id', $order->id)->count());
    }

    public function test_a_cheaper_payment_cannot_settle_a_dearer_order(): void
    {
        $order = $this->order(5000);
        $this->started($order, 'SSLCZ_F');

        $gateway = $this->sslcommerzSays(['amount' => '100', 'tran_id' => 'SSLCZ_F', 'bank_tran_id' => 'BTX4']);
        $this->sendCallback($gateway, $order);

        $this->assertSame(PaymentStatus::UNPAID, (int) $order->fresh()->payment_status);
    }
}
