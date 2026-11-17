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
use App\Models\CapturePaymentNotification;
use App\Models\Currency;
use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\Transaction;
use App\Models\User;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * A payment session token only works at the gateway that issued it.
 *
 * capture_payment_notifications is one table for every gateway. Cash on
 * delivery and the wallet put a nine-digit number there; SSLCommerz puts the
 * tran_id there, which the customer can read in their own browser. Both
 * Cashondelivery::success() and Credit::success() looked the row up by token
 * alone, so the tran_id of an abandoned SSLCommerz payment confirmed the same
 * order as cash on delivery (or debited the wallet) through a URL the shopper
 * typed, with nothing chosen at checkout.
 */
class CaptureTokenCrossoverTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([SendOrderMail::class, SendOrderSms::class, SendOrderPush::class,
            SendOrderGotMail::class, SendOrderGotSms::class, SendOrderGotPush::class]);

        // Only what the callbacks read, set directly. Not the install seeders:
        // Site/Company/CurrencyTableSeeder write into the real .env.
        $currency = Currency::create([
            'name' => 'Taka', 'symbol' => '৳', 'code' => 'BDT', 'is_cryptocurrency' => Ask::NO, 'exchange_rate' => 1,
        ]);
        Settings::group('site')->set(['site_default_currency' => $currency->id, 'site_cash_on_delivery' => Activity::ENABLE]);

        PaymentGateway::create(['name' => 'Cash On Delivery', 'slug' => 'cashondelivery', 'status' => Activity::ENABLE]);
        PaymentGateway::create(['name' => 'Credit', 'slug' => 'credit', 'status' => Activity::ENABLE]);

        $this->customer = User::create([
            'name' => 'Rima', 'username' => 'rima', 'email' => 'rima@example.com', 'password' => bcrypt('secret123'),
            'phone' => '01711111111', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        // balance is not mass-assignable.
        $this->customer->forceFill(['balance' => 1000])->save();
    }

    private function order(): Order
    {
        $order = Order::create([
            'user_id' => $this->customer->id, 'order_type' => OrderType::DELIVERY, 'subtotal' => 500, 'total' => 500,
            'discount' => 0, 'tax' => 0, 'shipping_charge' => 0, 'status' => OrderStatus::PENDING,
            'payment_status' => PaymentStatus::UNPAID, 'source' => 5, 'payment_method' => 1, 'active' => Ask::NO,
            'order_datetime' => now(),
        ]);
        $order->update(['order_serial_no' => '210926' . $order->id]);

        return $order->fresh();
    }

    private function paymentSession(Order $order, string $token): void
    {
        CapturePaymentNotification::create(['order_id' => $order->id, 'token' => $token, 'created_at' => now()]);
    }

    public function test_an_sslcommerz_session_cannot_confirm_the_order_as_cash_on_delivery(): void
    {
        $order = $this->order();
        $this->paymentSession($order, 'SSLCZ_6731f0a2b4c5d');

        $this->get("/payment/cashondelivery/{$order->id}/success?token=SSLCZ_6731f0a2b4c5d")->assertRedirect();

        $this->assertSame(Ask::NO, (int) $order->fresh()->active);
        $this->assertSame(1, CapturePaymentNotification::where('order_id', $order->id)->count());
    }

    public function test_an_sslcommerz_session_cannot_debit_the_wallet(): void
    {
        $order = $this->order();
        $this->paymentSession($order, 'SSLCZ_6731f0a2b4c5d');

        $this->get("/payment/credit/{$order->id}/success?token=SSLCZ_6731f0a2b4c5d")->assertRedirect();

        $this->assertSame(PaymentStatus::UNPAID, (int) $order->fresh()->payment_status);
        $this->assertSame(1000.0, (float) $this->customer->fresh()->balance);
        $this->assertSame(0, Transaction::where('order_id', $order->id)->count());
    }

    public function test_a_cash_on_delivery_session_still_confirms_its_order(): void
    {
        $order = $this->order();
        $this->paymentSession($order, '482913675');

        $this->get("/payment/cashondelivery/{$order->id}/success?token=482913675")
            ->assertRedirect(route('payment.successful', ['order' => $order]));

        $this->assertSame(Ask::YES, (int) $order->fresh()->active);
        $this->assertSame(0, CapturePaymentNotification::where('order_id', $order->id)->count());
    }

    public function test_a_wallet_session_still_pays_its_order(): void
    {
        $order = $this->order();
        $this->paymentSession($order, '482913675');

        $this->get("/payment/credit/{$order->id}/success?token=482913675")
            ->assertRedirect(route('payment.successful', ['order' => $order]));

        $this->assertSame(PaymentStatus::PAID, (int) $order->fresh()->payment_status);
        $this->assertSame(500.0, (float) $this->customer->fresh()->balance);
        $this->assertSame(1, Transaction::where('order_id', $order->id)->where('type', 'payment')->count());
    }

    public function test_a_token_sent_as_a_list_settles_nothing(): void
    {
        $order = $this->order();
        $this->paymentSession($order, '482913675');

        $this->get("/payment/cashondelivery/{$order->id}/success?token[]=482913675")->assertRedirect();

        $this->assertSame(Ask::NO, (int) $order->fresh()->active);
    }
}
