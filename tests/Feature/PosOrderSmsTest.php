<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PosPaymentMethod;
use App\Enums\Source;
use App\Enums\Status;
use App\Enums\SwitchBox;
use App\Events\SendPosOrderSms;
use App\Events\SendPosOrderTelegram;
use App\Http\Requests\PosOrderRequest;
use App\Models\Outlet;
use App\Models\Product;
use App\Services\OrderService;
use Illuminate\Support\Facades\Event;
use App\Libraries\AppLibrary;
use App\Models\NotificationAlert;
use App\Models\Order;
use App\Models\PosReceiptLink;
use App\Models\User;
use Dipokhalder\Settings\Facades\Settings;
use App\Services\PosOrderSmsNotificationBuilder;
use App\Services\SmsManagerService;
use App\Services\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Mockery\MockInterface;
use Tests\TestCase;
use Tests\Feature\Concerns\StocksShelves;

/**
 * The SMS a customer gets after buying at the till. It must reach a real
 * customer once the shop switches it on, and nobody otherwise - above all not
 * the Walking Customer, whose placeholder phone every anonymous sale is booked
 * against.
 */
class PosOrderSmsTest extends TestCase
{
    use RefreshDatabase;
    use StocksShelves;

    private int $sequence = 0;

    private function switchAlert(int $state): void
    {
        NotificationAlert::where('language', PosOrderSmsNotificationBuilder::ALERT)->update([
            'sms'         => $state,
            'sms_message' => 'Dear {name}, order #{order}, total Tk {total}.',
        ]);
    }

    private function customer(array $attributes = []): User
    {
        $n = ++$this->sequence;

        return User::create($attributes + [
            'name'         => 'Rahim',
            'username'     => 'rahim' . $n,
            'email'        => 'rahim' . $n . '@example.test',
            'password'     => bcrypt('secret'),
            'status'       => Status::ACTIVE,
            'country_code' => '+880',
            'phone'        => '1712345678',
        ]);
    }

    private function sale(User $customer): Order
    {
        return Order::forceCreate([
            'order_serial_no' => '110926' . $customer->id,
            'user_id'         => $customer->id,
            'subtotal'        => 1250,
            'total'           => 1250,
            'status'          => OrderStatus::CONFIRMED,
        ]);
    }

    /** Stands in for the configured gateway, so no real SMS can leave a test. */
    private function gateway(callable $expectations): void
    {
        $this->mock(SmsService::class, function (MockInterface $mock) {
            $mock->shouldReceive('gateway')->andReturn('bulksmsbd');
        });
        $this->mock(SmsManagerService::class, function (MockInterface $mock) use ($expectations) {
            $mock->shouldReceive('gateway')->with('bulksmsbd')->andReturnSelf();
            $mock->shouldReceive('status')->andReturn(true);
            // The SMS company took the message, unless a test says it did not.
            $mock->shouldReceive('lastRefusal')->andReturn(null)->byDefault();
            $expectations($mock);
        });
    }

    public function test_the_message_ships_switched_off(): void
    {
        $alert = NotificationAlert::where('language', PosOrderSmsNotificationBuilder::ALERT)->first();

        $this->assertNotNull($alert, 'the row Settings > Notification Alert lists');
        $this->assertSame((int) SwitchBox::OFF, (int) $alert->sms);
    }

    public function test_a_customer_with_a_name_and_phone_gets_the_message_with_the_sale_filled_in(): void
    {
        $this->switchAlert(SwitchBox::ON);
        $order = $this->sale($this->customer());

        $this->gateway(function (MockInterface $mock) use ($order) {
            $mock->shouldReceive('send')->once()->with(
                '+880',
                '1712345678',
                'Dear Rahim, order #' . $order->order_serial_no . ', total Tk 1250.'
            );
        });

        app(PosOrderSmsNotificationBuilder::class)->send($order->id);
    }

    // ---- the receipt message: "Thanks for shopping at ... Details: <link>" ----

    private const RECEIPT_MESSAGE = 'Thanks for shopping at {shop} at {time} on {date}. Invoice: {order}, TK.{total}, Details: {link}';

    /** Switches the message on with the wording it ships with, untouched. */
    private function switchOnAsShipped(): void
    {
        NotificationAlert::where('language', PosOrderSmsNotificationBuilder::ALERT)->update(['sms' => SwitchBox::ON]);
    }

    private function branch(string $name): Outlet
    {
        return Outlet::create([
            'name' => $name, 'email' => 'branch' . ++$this->sequence . '@example.test', 'phone' => '01700000000',
            'city' => 'Rangpur', 'state' => 'Rangpur', 'zip_code' => '5400', 'address' => 'Rangpur', 'status' => Status::ACTIVE,
        ]);
    }

    /** A till sale rung up at a branch at a known minute. */
    private function tillSale(User $customer, ?Outlet $outlet, float $total, string $at = '2026-09-19 19:47:00'): Order
    {
        return Order::forceCreate([
            'order_serial_no' => '190926' . (63757 + ++$this->sequence),
            'user_id'         => $customer->id,
            'outlet_id'       => $outlet?->id,
            'subtotal'        => $total,
            'total'           => $total,
            'order_type'      => OrderType::POS,
            'source'          => Source::POS,
            'order_datetime'  => $at,
            'status'          => OrderStatus::CONFIRMED,
            'active'          => Ask::YES,
        ]);
    }

    /** Sends the sale's SMS through a stand-in gateway and hands back its text. */
    private function sentText(Order $order): string
    {
        $text = null;
        $this->gateway(function (MockInterface $mock) use (&$text) {
            $mock->shouldReceive('send')->once()->with('+880', '1712345678', \Mockery::capture($text));
        });

        app(PosOrderSmsNotificationBuilder::class)->send($order->id);

        return (string) $text;
    }

    public function test_the_message_ships_worded_like_a_shop_receipt_ending_in_the_link(): void
    {
        $alert = NotificationAlert::where('language', PosOrderSmsNotificationBuilder::ALERT)->first();

        $this->assertSame(self::RECEIPT_MESSAGE, $alert->sms_message);
    }

    public function test_the_customer_is_thanked_by_shop_and_branch_with_the_invoice_the_amount_and_a_private_link(): void
    {
        Settings::group('company')->set(['company_name' => 'Suglow']);
        $this->switchOnAsShipped();
        $order = $this->tillSale($this->customer(), $this->branch('RAMC'), 773);

        $text = $this->sentText($order);

        $this->assertMatchesRegularExpression(
            '#^Thanks for shopping at Suglow RAMC at 07:47PM on 19-09-2026[.] Invoice: ' . $order->order_serial_no
                . ', TK[.]773, Details: https://suglow[.]com/r/[2-9A-Za-z]{16}$#',
            $text
        );
    }

    public function test_the_link_in_the_message_opens_that_sales_receipt(): void
    {
        $this->switchOnAsShipped();
        $order = $this->tillSale($this->customer(), $this->branch('RAMC'), 773);

        $text = $this->sentText($order);
        $path = (string) parse_url(substr($text, strpos($text, 'https://')), PHP_URL_PATH);

        // The link leads to its lock; the last four digits of the number the
        // SMS went to (+880 1712 34 5678) open the receipt.
        $this->get($path)->assertOk()->assertDontSee($order->order_serial_no);
        $this->post($path, ['digits' => '5678'])->assertOk()->assertSee('#' . $order->order_serial_no);
    }

    public function test_the_message_fits_in_a_single_plain_sms(): void
    {
        Settings::group('company')->set(['company_name' => 'Suglow']);
        $this->switchOnAsShipped();
        // A long branch name, a five-figure total and a twelve-digit invoice.
        $order = $this->tillSale($this->customer(), $this->branch('Prime Medical Gate'), 12450);
        $order->forceFill(['order_serial_no' => '190926123456'])->save();

        $text = $this->sentText($order);

        $this->assertLessThanOrEqual(160, strlen($text), $text);
        // Plain GSM letters only: one character outside them makes the whole
        // SMS Unicode, 70 characters a part, and three times the cost.
        $this->assertMatchesRegularExpression('/^[\x20-\x7E]+$/', $text);
    }

    public function test_a_branch_name_too_long_for_one_sms_is_left_out_rather_than_paying_for_two(): void
    {
        Settings::group('company')->set(['company_name' => 'Suglow']);
        $this->switchOnAsShipped();

        $long = $this->tillSale($this->customer(), $this->branch('Prime Medical College Gate, Badarganj Road'), 12450);
        $long->forceFill(['order_serial_no' => '190926123456'])->save();
        $text = $this->sentText($long);

        $this->assertLessThanOrEqual(160, strlen($text), $text);
        $this->assertStringStartsWith('Thanks for shopping at Suglow at 07:47PM on 19-09-2026. Invoice: 190926123456, TK.12450, Details: https://', $text);

        // A name that does fit is said in full.
        $fits = $this->sentText($this->tillSale($this->customer(), $this->branch('Prime Medical College Gate'), 773));
        $this->assertStringStartsWith('Thanks for shopping at Suglow Prime Medical College Gate at 07:47PM', $fits);
        $this->assertLessThanOrEqual(160, strlen($fits), $fits);
    }

    public function test_a_whole_amount_drops_its_decimals_and_any_other_keeps_them(): void
    {
        $this->switchAlert(SwitchBox::ON);

        $whole = $this->sentText($this->tillSale($this->customer(), null, 773));
        $this->assertStringContainsString('total Tk 773.', $whole);
        $this->assertStringNotContainsString('773.00', $whole);

        $paisa = $this->sentText($this->tillSale($this->customer(), null, 773.5));
        $this->assertStringContainsString('total Tk 773.50.', $paisa);
    }

    public function test_a_branch_named_after_the_shop_is_not_said_twice_and_no_branch_is_just_the_shop(): void
    {
        Settings::group('company')->set(['company_name' => 'Suglow']);
        $this->switchOnAsShipped();

        $named = $this->sentText($this->tillSale($this->customer(), $this->branch('Suglow RAMC'), 500));
        $this->assertStringStartsWith('Thanks for shopping at Suglow RAMC at 07:47PM', $named);

        $none = $this->sentText($this->tillSale($this->customer(), null, 500));
        $this->assertStringStartsWith('Thanks for shopping at Suglow at 07:47PM', $none);
    }

    public function test_the_history_records_when_the_link_went_and_to_which_number(): void
    {
        $this->travelTo('2026-09-19 19:47:05');
        $this->switchOnAsShipped();
        $order = $this->tillSale($this->customer(), $this->branch('RAMC'), 773);

        $this->sentText($order);

        $link = PosReceiptLink::where('order_id', $order->id)->firstOrFail();
        $this->assertSame('2026-09-19 19:47:05', $link->sent_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-09-22 19:47:05', $link->expires_at->format('Y-m-d H:i:s'));
        $this->assertSame('+8801712345678', $link->phone);
        $this->assertSame(PosReceiptLink::OPEN, $link->state());
        $this->assertSame(1, PosReceiptLink::count(), 'one sale, one message, one link');
    }

    public function test_a_message_that_does_not_use_the_link_makes_none(): void
    {
        $this->switchAlert(SwitchBox::ON);

        $this->sentText($this->tillSale($this->customer(), $this->branch('RAMC'), 773));

        $this->assertSame(0, PosReceiptLink::count());
    }

    public function test_a_link_whose_sms_could_not_be_sent_is_destroyed_at_once(): void
    {
        $this->switchOnAsShipped();
        $order = $this->tillSale($this->customer(), $this->branch('RAMC'), 773);

        $text = null;
        $this->gateway(function (MockInterface $mock) use (&$text) {
            $mock->shouldReceive('send')->once()->andReturnUsing(function ($code, $phone, $message) use (&$text) {
                $text = $message;
                throw new \RuntimeException('The SMS gateway did not answer.');
            });
        });

        try {
            app(PosOrderSmsNotificationBuilder::class)->send($order->id);
            $this->fail('The gateway failure was swallowed: the listener is what logs it.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('The SMS gateway did not answer.', $exception->getMessage());
        }

        // Nobody received this address, so it must not stay open for three days.
        $link = PosReceiptLink::where('order_id', $order->id)->firstOrFail();
        $this->assertNull($link->token_hash);
        $this->assertNull($link->sent_at);
        $this->assertNotNull($link->destroyed_at);
        $this->assertSame(PosReceiptLink::FAILED, $link->state());

        $path = (string) parse_url(substr((string) $text, strpos((string) $text, 'https://')), PHP_URL_PATH);
        $this->get($path)->assertNotFound();
    }

    public function test_an_sms_the_sms_company_refused_is_flagged_with_its_answer_and_the_link_destroyed(): void
    {
        $this->switchOnAsShipped();
        $order = $this->tillSale($this->customer(), $this->branch('RAMC'), 773);

        // The request went through, and the answer was no: the account is out
        // of balance. Nothing throws - the SMS company answers HTTP 200.
        $text = null;
        $this->gateway(function (MockInterface $mock) use (&$text) {
            $mock->shouldReceive('send')->once()->with('+880', '1712345678', \Mockery::capture($text));
            $mock->shouldReceive('lastRefusal')->andReturn('1007: Balance Insufficient');
        });

        app(PosOrderSmsNotificationBuilder::class)->send($order->id);

        $link = PosReceiptLink::where('order_id', $order->id)->firstOrFail();
        $this->assertSame(PosReceiptLink::FAILED, $link->state());
        $this->assertSame('1007: Balance Insufficient', $link->failure);
        $this->assertNull($link->sent_at, 'it must not read as sent');
        $this->assertNull($link->token_hash, 'nobody received this address');
        $this->assertNotNull($link->destroyed_at);

        $path = (string) parse_url(substr((string) $text, strpos((string) $text, 'https://')), PHP_URL_PATH);
        $this->get($path)->assertNotFound();
    }

    public function test_an_sms_that_was_taken_carries_no_failure(): void
    {
        $this->switchOnAsShipped();
        $order = $this->tillSale($this->customer(), $this->branch('RAMC'), 773);

        $this->sentText($order);

        $link = PosReceiptLink::where('order_id', $order->id)->firstOrFail();
        $this->assertNull($link->failure);
        $this->assertSame(PosReceiptLink::OPEN, $link->state());
    }

    public function test_the_update_replaces_the_old_wording_once_and_leaves_the_switch_alone(): void
    {
        $migration = require database_path('migrations/2026_11_14_000002_use_receipt_link_in_pos_order_message.php');
        $alert     = fn () => NotificationAlert::where('language', PosOrderSmsNotificationBuilder::ALERT)->first();

        // A shop that had switched it on with the wording of the first release.
        $alert()->update(['sms' => SwitchBox::ON, 'sms_message' => 'Dear {name}, thank you for shopping with us. Order #{order}, total Tk {total}.']);
        $migration->up();

        $this->assertSame(self::RECEIPT_MESSAGE, $alert()->sms_message);
        $this->assertSame((int) SwitchBox::ON, (int) $alert()->sms, 'whether it is sent stays the shop\'s own choice');

        // Wording the shop has since written around the link is theirs.
        $alert()->update(['sms_message' => 'Thank you! Your receipt: {link}']);
        $migration->up();

        $this->assertSame('Thank you! Your receipt: {link}', $alert()->sms_message);
    }

    public function test_nothing_is_sent_while_the_shop_has_it_switched_off(): void
    {
        $this->switchAlert(SwitchBox::OFF);
        $order = $this->sale($this->customer());

        $this->gateway(fn(MockInterface $mock) => $mock->shouldNotReceive('send'));

        app(PosOrderSmsNotificationBuilder::class)->send($order->id);
    }

    public function test_the_walking_customer_is_never_texted_despite_its_placeholder_phone(): void
    {
        $this->switchAlert(SwitchBox::ON);
        $order = $this->sale($this->customer([
            'name'     => 'Walking Customer',
            'username' => 'default-customer',
            'phone'    => '125444455',
        ]));

        $this->gateway(fn(MockInterface $mock) => $mock->shouldNotReceive('send'));

        app(PosOrderSmsNotificationBuilder::class)->send($order->id);
    }

    public function test_a_customer_added_without_a_phone_gets_nothing(): void
    {
        $this->switchAlert(SwitchBox::ON);
        $order = $this->sale($this->customer(['phone' => '']));

        $this->gateway(fn(MockInterface $mock) => $mock->shouldNotReceive('send'));

        app(PosOrderSmsNotificationBuilder::class)->send($order->id);
    }

    /**
     * The gateway can take up to 30s on a bad connection and the queue runs
     * sync, so the SMS must wait until the till already has its answer.
     */
    public function test_the_till_gets_its_response_before_the_sms_is_attempted(): void
    {
        Event::fake([SendPosOrderSms::class, SendPosOrderTelegram::class]);

        $request = $this->tillRequest($this->customer());
        $request->setContainer(app())->validateResolved();

        $order = app(OrderService::class)->posOrderStore($request);

        Event::assertNotDispatched(SendPosOrderSms::class);
        // Telegram too: its API is given up to 8s, and the till sat on the
        // spinner for all of it whenever Telegram was slow to answer.
        Event::assertNotDispatched(SendPosOrderTelegram::class);

        $this->app->terminate();

        Event::assertDispatched(SendPosOrderSms::class, fn($event) => $event->info['order_id'] === $order->id);
        Event::assertDispatched(SendPosOrderTelegram::class, fn($event) => $event->info['order_id'] === $order->id);
    }

    /** What the till posts for one bar of soap, paid in cash. Not yet validated. */
    private function tillRequest(User $customer, array $with = []): PosOrderRequest
    {
        $n       = ++$this->sequence;
        $outlet  = $this->branch('Main ' . $n);
        $product = Product::create([
            'name'            => 'Soap ' . $n,
            'slug'            => 'soap-' . $n,
            'sku'             => 'SOAP' . $n,
            'status'          => Status::ACTIVE,
            'can_purchasable' => Ask::YES,
            'buying_price'    => 100,
            'selling_price'   => 150,
            'variation_price' => 150,
        ]);
        $this->stockUp($product, $outlet);

        return PosOrderRequest::create('/api/admin/pos', 'POST', $with + [
            'customer_id'         => $customer->id,
            'outlet_id'           => $outlet->id,
            'subtotal'            => 150,
            'discount'            => 0,
            'tax'                 => 0,
            'total'               => 150,
            'order_type'          => OrderType::POS,
            'source'              => Source::POS,
            'pos_payment_method'  => PosPaymentMethod::CASH,
            'pos_received_amount' => 200,
            'products'            => json_encode([[
                'product_id'      => $product->id,
                'variation_id'    => 0,
                'variation_names' => null,
                'sku'             => 'SOAP' . $n,
                'price'           => 150,
                'quantity'        => 1,
                'discount'        => 0,
                'total_tax'       => 0,
                'subtotal'        => 150,
                'total'           => 150,
                'taxes'           => [],
            ]]),
        ]);
    }

    // ---- the e-receipt: the cashier's choice at the till -------------------
    //
    // "E-receipt" in the payment box sends this one sale's receipt message,
    // whatever the shop's automatic message is set to. Never to the Walking
    // Customer, who has no number of their own.

    private function walkingCustomer(): User
    {
        return $this->customer(['name' => 'Walking Customer', 'username' => 'default-customer', 'phone' => '125444455']);
    }

    /** Sends the sale's e-receipt through a stand-in gateway and hands back its text. */
    private function eReceiptText(Order $order): string
    {
        $text = null;
        $this->gateway(function (MockInterface $mock) use (&$text) {
            $mock->shouldReceive('send')->once()->with('+880', '1712345678', \Mockery::capture($text));
        });

        app(PosOrderSmsNotificationBuilder::class)->send($order->id, true);

        return (string) $text;
    }

    public function test_an_e_receipt_goes_out_even_while_the_shops_automatic_message_is_switched_off(): void
    {
        Settings::group('company')->set(['company_name' => 'Suglow']);
        $this->travelTo('2026-09-19 19:47:05');
        // As shipped: the receipt wording, switched off.
        $order = $this->tillSale($this->customer(), $this->branch('RAMC'), 773);

        $text = $this->eReceiptText($order);

        $this->assertMatchesRegularExpression(
            '#^Thanks for shopping at Suglow RAMC at 07:47PM on 19-09-2026[.] Invoice: ' . $order->order_serial_no
                . ', TK[.]773, Details: https://suglow[.]com/r/[2-9A-Za-z]{16}$#',
            $text
        );

        $link = PosReceiptLink::where('order_id', $order->id)->firstOrFail();
        $this->assertSame(PosReceiptLink::OPEN, $link->state());
        $this->assertSame('+8801712345678', $link->phone);
        $this->assertSame('2026-09-19 19:47:05', $link->sent_at->format('Y-m-d H:i:s'));
    }

    public function test_an_e_receipt_uses_the_shops_own_wording_when_it_carries_the_link(): void
    {
        NotificationAlert::where('language', PosOrderSmsNotificationBuilder::ALERT)
            ->update(['sms' => SwitchBox::OFF, 'sms_message' => 'Thank you {name}! Your bill: {link}']);

        $text = $this->eReceiptText($this->tillSale($this->customer(), null, 773));

        $this->assertStringStartsWith('Thank you Rahim! Your bill: https://', $text);
    }

    public function test_an_e_receipt_always_carries_the_link_even_when_the_shops_wording_has_none(): void
    {
        Settings::group('company')->set(['company_name' => 'Suglow']);
        // The shop's automatic message is on, worded without a link.
        $this->switchAlert(SwitchBox::ON);
        $order = $this->tillSale($this->customer(), null, 773);

        $text = $this->eReceiptText($order);

        // One message - the receipt one - not the shop's wording and not both.
        $this->assertStringStartsWith('Thanks for shopping at Suglow at 07:47PM on 19-09-2026. Invoice: ', $text);
        $this->assertStringContainsString('Details: https://suglow.com/r/', $text);
        $this->assertSame(1, PosReceiptLink::count());
    }

    public function test_an_e_receipt_and_the_automatic_message_are_one_sms_not_two(): void
    {
        $this->switchOnAsShipped();
        $order = $this->tillSale($this->customer(), $this->branch('RAMC'), 773);

        // once(): the stand-in gateway fails the test on a second message.
        $this->eReceiptText($order);

        $this->assertSame(1, PosReceiptLink::count());
    }

    public function test_the_walking_customer_gets_no_e_receipt(): void
    {
        $order = $this->tillSale($this->walkingCustomer(), null, 773);

        $this->gateway(fn(MockInterface $mock) => $mock->shouldNotReceive('send'));

        app(PosOrderSmsNotificationBuilder::class)->send($order->id, true);

        $this->assertSame(0, PosReceiptLink::count());
    }

    public function test_an_e_receipt_that_cannot_go_because_no_sms_gateway_is_on_is_recorded_with_the_reason(): void
    {
        $order = $this->tillSale($this->customer(), null, 773);

        $this->mock(SmsService::class, function (MockInterface $mock) {
            $mock->shouldReceive('gateway')->andReturn('bulksmsbd');
        });
        $this->mock(SmsManagerService::class, function (MockInterface $mock) {
            $mock->shouldReceive('gateway')->with('bulksmsbd')->andReturnSelf();
            $mock->shouldReceive('status')->andReturn(false);
            $mock->shouldNotReceive('send');
        });

        app(PosOrderSmsNotificationBuilder::class)->send($order->id, true);

        // The till asked for it, so the till must be able to say it did not go.
        $link = PosReceiptLink::where('order_id', $order->id)->firstOrFail();
        $this->assertSame(PosReceiptLink::FAILED, $link->state());
        $this->assertNull($link->sent_at);
        $this->assertNull($link->token_hash);
        $this->assertSame('No SMS gateway is switched on.', $link->failure);
    }

    public function test_without_the_choice_a_switched_off_gateway_still_leaves_no_record(): void
    {
        $this->switchOnAsShipped();
        $order = $this->tillSale($this->customer(), null, 773);

        $this->mock(SmsService::class, function (MockInterface $mock) {
            $mock->shouldReceive('gateway')->andReturn('bulksmsbd');
        });
        $this->mock(SmsManagerService::class, function (MockInterface $mock) {
            $mock->shouldReceive('gateway')->with('bulksmsbd')->andReturnSelf();
            $mock->shouldReceive('status')->andReturn(false);
            $mock->shouldNotReceive('send');
        });

        app(PosOrderSmsNotificationBuilder::class)->send($order->id);

        $this->assertSame(0, PosReceiptLink::count());
    }

    public function test_the_tills_choice_travels_with_the_sale_to_the_message(): void
    {
        Event::fake([SendPosOrderSms::class, SendPosOrderTelegram::class]);

        $chosen = $this->tillRequest($this->customer(), ['e_receipt' => true]);
        $chosen->setContainer(app())->validateResolved();
        $withReceipt = app(OrderService::class)->posOrderStore($chosen);

        $plain = $this->tillRequest($this->customer());
        $plain->setContainer(app())->validateResolved();
        $printed = app(OrderService::class)->posOrderStore($plain);

        $this->app->terminate();

        Event::assertDispatched(SendPosOrderSms::class, fn($event) => $event->info['order_id'] === $withReceipt->id
            && $event->info['e_receipt'] === true);
        Event::assertDispatched(SendPosOrderSms::class, fn($event) => $event->info['order_id'] === $printed->id
            && $event->info['e_receipt'] === false);
        // The choice is this sale's message, not something the sale keeps.
        $this->assertSame((int) OrderType::POS, (int) $withReceipt->fresh()->order_type);
    }

    public function test_the_choice_reaches_the_customer_through_the_listener(): void
    {
        // Switched off: only the choice can be why this message goes.
        $order = $this->tillSale($this->customer(), null, 773);

        $this->gateway(function (MockInterface $mock) {
            $mock->shouldReceive('send')->once();
        });

        event(new SendPosOrderSms(['order_id' => $order->id, 'e_receipt' => true]));

        $this->assertSame(PosReceiptLink::OPEN, PosReceiptLink::where('order_id', $order->id)->firstOrFail()->state());
    }

    public function test_the_till_is_refused_an_e_receipt_for_the_walking_customer_before_the_sale_is_made(): void
    {
        $request = $this->tillRequest($this->walkingCustomer(), ['e_receipt' => true]);

        try {
            $request->setContainer(app())->setRedirector(app('redirect'))->validateResolved();
            $this->fail('An e-receipt for the Walking Customer was let through.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('e_receipt', $exception->errors());
            $this->assertStringContainsString('saved customer', $exception->errors()['e_receipt'][0]);
        }

        $this->assertSame(0, Order::count());
    }

    public function test_the_till_is_refused_an_e_receipt_for_a_customer_with_no_number(): void
    {
        $request = $this->tillRequest($this->customer(['phone' => '']), ['e_receipt' => true]);

        try {
            $request->setContainer(app())->setRedirector(app('redirect'))->validateResolved();
            $this->fail('An e-receipt for a customer with no number was let through.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('e_receipt', $exception->errors());
        }
    }

    public function test_the_walking_customer_still_buys_as_before_when_no_e_receipt_is_asked_for(): void
    {
        Event::fake([SendPosOrderSms::class, SendPosOrderTelegram::class]);

        $walking = $this->walkingCustomer();

        foreach ([[], ['e_receipt' => false], ['e_receipt' => 0]] as $with) {
            $request = $this->tillRequest($walking, $with);
            $request->setContainer(app())->validateResolved();

            $this->assertNotNull(app(OrderService::class)->posOrderStore($request)->id);
        }
    }
}
