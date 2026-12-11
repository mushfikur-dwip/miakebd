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
use App\Models\Currency;
use App\Models\GatewayOption;
use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\Transaction;
use App\Models\User;
use App\Services\PaymentGatewayService;
use App\Support\PaymentLink;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Karim007\LaravelBkashTokenize\Facade\BkashPaymentTokenize;
use Tests\TestCase;

/**
 * Who may start a payment, and which gateways may settle one.
 *
 * Two holes this pins shut. An order already placed as cash on delivery was
 * still shown a live payment form - Cashondelivery::success() only sets
 * active, never payment_status and never a Transaction row, and both guards in
 * PaymentController read only those two - so the customer could pay by bKash
 * as well and the courier still collected the cash.
 *
 * And nine of the shop's gateway classes settle an order from their callback
 * query string alone (no server-side verification, no amount check), so any
 * one of them turns into free goods the moment it is switched on in admin.
 * Only a gateway that verifies the payment with the provider AND binds it to
 * this order may settle.
 */
class PaymentGuardTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([SendOrderMail::class, SendOrderSms::class, SendOrderPush::class,
            SendOrderGotMail::class, SendOrderGotSms::class, SendOrderGotPush::class]);

        // The page as production renders it, from public/build: a Vite dev
        // server left running in this folder writes public/hot and @vite then
        // points at it instead (see PaymentPageTest).
        \Illuminate\Support\Facades\Vite::useHotFile(storage_path('framework/testing/no-vite-dev-server'));

        // Only the settings the payment page reads, set directly. Not the
        // install seeders: Site/Company/CurrencyTableSeeder write into the real
        // .env through the env editor.
        $currency = Currency::create([
            'name' => 'Taka', 'symbol' => '৳', 'code' => 'BDT', 'is_cryptocurrency' => Ask::NO, 'exchange_rate' => 1,
        ]);
        Settings::group('site')->set(['site_default_currency' => $currency->id, 'site_cash_on_delivery' => Activity::ENABLE]);
        Settings::group('company')->set(['company_name' => 'SUGLOW']);
        Settings::group('theme')->set(['theme_logo' => '', 'theme_favicon_logo' => '', 'theme_footer_logo' => '']);

        $this->gateway('cashondelivery', 'Cash On Delivery', []);
        $this->gateway('credit', 'Credit', []);
        $this->gateway('bkash', 'Bkash', [
            'bkash_mode' => GatewayMode::SANDBOX, 'bkash_app_key' => 'k', 'bkash_app_secret' => 's',
            'bkash_username' => 'u', 'bkash_password' => 'p',
        ]);
        $this->gateway('skrill', 'Skrill', ['skrill_merchant_email' => 'shop@example.com']);
        $this->gateway('flutterwave', 'Flutterwave', [
            'flutterwave_public_key' => 'pub', 'flutterwave_secret_key' => 'sec',
        ]);

        $this->customer = User::create([
            'name' => 'Rima', 'username' => 'rima', 'email' => 'rima@example.com', 'password' => bcrypt('secret123'),
            'phone' => '01711111111', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
    }

    private function gateway(string $slug, string $name, array $options): void
    {
        $gateway = PaymentGateway::create(['name' => $name, 'slug' => $slug, 'status' => Activity::ENABLE]);
        foreach ($options as $option => $value) {
            GatewayOption::create([
                'model_id' => $gateway->id, 'model_type' => PaymentGateway::class,
                'option' => $option, 'value' => $value, 'type' => 5, 'activities' => '',
            ]);
        }
    }

    private function order(int $active = Ask::NO): Order
    {
        $order = Order::create([
            'user_id' => $this->customer->id, 'order_type' => OrderType::DELIVERY, 'subtotal' => 500, 'total' => 500,
            'discount' => 0, 'tax' => 0, 'shipping_charge' => 0, 'status' => OrderStatus::PENDING,
            'payment_status' => PaymentStatus::UNPAID, 'source' => 5, 'payment_method' => 1, 'active' => $active,
            'order_datetime' => now(),
        ]);
        $order->update(['order_serial_no' => '210926' . $order->id]);

        return $order->fresh();
    }

    private function openPaymentPage(Order $order, string $slug = 'cashondelivery'): \Illuminate\Testing\TestResponse
    {
        return $this->get("/payment/{$slug}/pay/{$order->id}?token=" . PaymentLink::token($order->id));
    }

    // --- payments-4: an order already placed has nothing left to pay --------

    public function test_an_unpaid_draft_still_opens_the_payment_page(): void
    {
        $response = $this->openPaymentPage($this->order());

        $response->assertOk();
        $response->assertSee('name="paymentMethod"', false);
    }

    public function test_a_placed_cash_on_delivery_order_is_not_shown_the_payment_form_again(): void
    {
        // Exactly the state Cashondelivery::success() leaves behind: placed and
        // its stock committed, but payment_status still UNPAID and no
        // Transaction row (CodConfirmationStockTest pins that).
        $order = $this->order(Ask::YES);

        $this->openPaymentPage($order, 'bkash')
            ->assertRedirect(route('payment.successful', ['order' => $order]));
    }

    public function test_a_placed_cash_on_delivery_order_cannot_start_an_online_charge(): void
    {
        $order = $this->order(Ask::YES);
        $this->openPaymentPage($order, 'bkash');

        $this->post("/payment/{$order->id}/pay", ['paymentMethod' => 'bkash'])
            ->assertRedirect(route('payment.successful', ['order' => $order]));

        $this->assertSame(0, Transaction::where('order_id', $order->id)->count());
    }

    // --- payments-6: the cash-on-delivery switch reaches the page ----------

    public function test_cash_on_delivery_is_offered_while_the_shop_has_it_on(): void
    {
        $this->openPaymentPage($this->order())
            ->assertOk()
            ->assertSee('value="cashondelivery"', false);
    }

    public function test_cash_on_delivery_is_not_offered_once_the_shop_switches_it_off(): void
    {
        Settings::group('site')->set(['site_cash_on_delivery' => Activity::DISABLE]);

        $this->openPaymentPage($this->order())
            ->assertOk()
            ->assertDontSee('value="cashondelivery"', false);
    }

    // --- payments-2: only a verified gateway may settle an order -----------

    public function test_a_forged_skrill_success_callback_leaves_the_order_unpaid(): void
    {
        $order = $this->order();

        // Skrill::success() settles on isset($request['transaction_id']) alone:
        // no server-side verification, no signature, no amount check. The
        // callback must be turned away before the gateway class is even built
        // (in this install Skrill's SDK is not installed, so building it is a
        // 500 - which is not a refusal anyone can rely on).
        $this->get("/payment/skrill/{$order->id}/success?transaction_id=1")->assertRedirect();

        $this->assertSame(PaymentStatus::UNPAID, (int) $order->fresh()->payment_status);
        $this->assertSame(Ask::NO, (int) $order->fresh()->active);
        $this->assertSame(0, Transaction::where('order_id', $order->id)->count());
    }

    public function test_a_forged_flutterwave_success_callback_leaves_the_order_unpaid(): void
    {
        $order = $this->order();

        $this->get("/payment/flutterwave/{$order->id}/success?status=successful&tx_ref=1");

        $this->assertSame(PaymentStatus::UNPAID, (int) $order->fresh()->payment_status);
        $this->assertSame(0, Transaction::where('order_id', $order->id)->count());
    }

    public function test_an_unverified_gateway_cannot_start_a_payment(): void
    {
        $order = $this->order();
        $this->openPaymentPage($order);

        $this->post("/payment/{$order->id}/pay", ['paymentMethod' => 'skrill'])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(PaymentStatus::UNPAID, (int) $order->fresh()->payment_status);
    }

    // --- payments-7: the page never prints the gateway's own error text ----

    public function test_a_gateway_failure_does_not_print_its_exception_on_the_page(): void
    {
        config(['app.debug' => false]);
        $order = $this->order();
        $this->openPaymentPage($order, 'bkash');
        BkashPaymentTokenize::shouldReceive('cPayment')
            ->andThrow(new \Exception('cURL error 7: Failed to connect to tokenized-checkout.sandbox.bka.sh port 443'));

        $page = $this->followingRedirects()->post("/payment/{$order->id}/pay", ['paymentMethod' => 'bkash']);

        $page->assertOk();
        $page->assertDontSee('bka.sh');
        $page->assertDontSee('cURL');
        $page->assertSee(trans('all.message.something_wrong'));
    }

    public function test_the_storefront_gateway_list_leaves_out_unverified_gateways(): void
    {
        $slugs = collect($this->getJson('/api/frontend/payment-gateway')->assertOk()->json('data'))
            ->pluck('slug')->all();

        $this->assertContains('cashondelivery', $slugs);
        $this->assertContains('bkash', $slugs);
        $this->assertNotContains('skrill', $slugs);
        $this->assertNotContains('flutterwave', $slugs);
    }

    // --- infra-2 (this lane's part): the gateway list endpoint -------------

    public function test_a_failure_in_the_gateway_list_tells_an_anonymous_caller_nothing(): void
    {
        config(['app.debug' => false]);
        $this->mock(PaymentGatewayService::class, function ($mock) {
            $mock->shouldReceive('list')->andThrow(new \Exception(
                'SQLSTATE[HY000] [2002] select * from `payment_gateways` order by `id` asc'
            ));
        });

        $response = $this->getJson('/api/frontend/payment-gateway')->assertStatus(422);

        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
        $this->assertStringNotContainsString('payment_gateways', $response->getContent());
        $this->assertSame(trans('all.message.something_wrong'), $response->json('message'));
        $this->assertFalse($response->json('status'));
    }
}
