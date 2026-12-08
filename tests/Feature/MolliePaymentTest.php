<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\Ask;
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
use App\Http\PaymentGateways\Gateways\Mollie;
use App\Models\CapturePaymentNotification;
use App\Models\GatewayOption;
use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Mockery;
use Mollie\Api\Endpoints\PaymentEndpoint;
use Mollie\Api\MollieApiClient;
use Mollie\Api\Resources\Payment;
use Mollie\Laravel\Facades\Mollie as MollieClient;
use Tests\TestCase;

class MolliePaymentTest extends TestCase
{
    use RefreshDatabase;

    private Order $order;
    private MollieApiClient $api;
    private PaymentEndpoint $payments;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([SendOrderMail::class, SendOrderSms::class, SendOrderPush::class,
            SendOrderGotMail::class, SendOrderGotSms::class, SendOrderGotPush::class]);

        $gateway = PaymentGateway::create(['name' => 'Mollie', 'slug' => 'mollie', 'status' => Activity::ENABLE]);
        GatewayOption::create([
            'model_id' => $gateway->id, 'model_type' => PaymentGateway::class, 'option' => 'mollie_api_key',
            'value' => 'test_' . str_repeat('a', 30), 'type' => 5, 'activities' => '',
        ]);
        $customer = User::create([
            'name' => 'Rima', 'username' => 'rima', 'email' => 'rima@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        $this->order = Order::create([
            'user_id' => $customer->id, 'subtotal' => 500, 'total' => 500, 'order_serial_no' => 'MOLLIE1',
            'order_type' => OrderType::DELIVERY, 'status' => OrderStatus::PENDING,
            'payment_status' => PaymentStatus::UNPAID, 'order_datetime' => now(), 'source' => 5, 'active' => Ask::NO,
        ]);

        // Keep the real SDK client so a nonexistent payments() method fails.
        // Only the endpoint transport is mocked; these tests never contact Mollie.
        $this->api = new MollieApiClient;
        $this->payments = Mockery::mock(PaymentEndpoint::class);
        $this->api->payments = $this->payments;
        MollieClient::shouldReceive('api')->andReturn($this->api);
    }

    private function payment(bool $paid = false): Payment
    {
        $payment = new Payment($this->api);
        $payment->id = 'tr_testPayment';
        $payment->paidAt = $paid ? now()->toIso8601String() : null;
        $payment->_links = (object) ['checkout' => (object) ['href' => 'https://checkout.mollie.com/test-payment']];

        return $payment;
    }

    public function test_starting_a_payment_redirects_to_the_sdk_checkout_url(): void
    {
        $payment = $this->payment();
        $this->payments->shouldReceive('create')->once()->with(Mockery::on(fn ($data) =>
            $data['amount']['value'] === '500.00' && $data['description'] === 'MOLLIE1'
        ))->andReturn($payment);
        $this->payments->shouldReceive('get')->once()->with('tr_testPayment')->andReturn($payment);

        $response = (new Mollie)->payment($this->order, new Request);

        $this->assertSame('https://checkout.mollie.com/test-payment', $response->getTargetUrl());
        $this->assertDatabaseHas('capture_payment_notifications', ['order_id' => $this->order->id, 'token' => 'tr_testPayment']);
    }

    public function test_a_paid_sdk_payment_settles_the_captured_order(): void
    {
        CapturePaymentNotification::create(['order_id' => $this->order->id, 'token' => 'tr_testPayment', 'created_at' => now()]);
        $this->payments->shouldReceive('get')->once()->with('tr_testPayment')->andReturn($this->payment(true));

        $response = (new Mollie)->success($this->order, new Request);

        $this->assertSame(route('payment.successful', ['order' => $this->order]), $response->getTargetUrl());
        $this->assertSame(PaymentStatus::PAID, (int) $this->order->fresh()->payment_status);
        $this->assertDatabaseHas('transactions', ['order_id' => $this->order->id, 'transaction_no' => 'tr_testPayment']);
        $this->assertDatabaseMissing('capture_payment_notifications', ['order_id' => $this->order->id]);
    }

    public function test_an_unpaid_sdk_payment_does_not_settle_the_order(): void
    {
        CapturePaymentNotification::create(['order_id' => $this->order->id, 'token' => 'tr_testPayment', 'created_at' => now()]);
        $this->payments->shouldReceive('get')->once()->with('tr_testPayment')->andReturn($this->payment());

        (new Mollie)->success($this->order, new Request);

        $this->assertSame(PaymentStatus::UNPAID, (int) $this->order->fresh()->payment_status);
        $this->assertDatabaseCount('transactions', 0);
    }
}
