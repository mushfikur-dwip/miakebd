<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Source;
use App\Enums\Status;
use App\Enums\SwitchBox;
use App\Models\CheckoutLead;
use App\Models\NotificationAlert;
use App\Models\Order;
use App\Models\User;
use App\Services\CheckoutLeadReminder;
use App\Services\NotificationAlertService;
use App\Services\SmsManagerService;
use App\Services\SmsService;
use App\Support\ScheduleFallback;
use Database\Seeders\NotificationAlertTableSeeder;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * checkout-leads:sms - the one text a shopper gets about five minutes after
 * leaving checkout unfinished, with a link that brings the basket back. See
 * docs/superpowers/specs/2026-12-12-incomplete-order-sms-design.md for the
 * window, the limits and what the message carries.
 */
class CheckoutLeadSmsTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    /** Every message the stand-in gateway was handed: [country code, phone, text]. */
    private array $texts = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Pinned so the link in the message is predictable.
        config(['app.url' => 'https://suglow.com']);
    }

    /**
     * Stands in for the configured gateway, so no real SMS can leave a test.
     * $refusal is what the SMS company "answered" (null = it took the
     * message); $status is whether a gateway is switched on at all.
     */
    private function gateway(?string $refusal = null, bool $status = true, ?callable $onStatus = null, ?\Throwable $throws = null): void
    {
        $this->mock(SmsService::class, function (MockInterface $mock) {
            $mock->shouldReceive('gateway')->andReturn('bulksmsbd');
        });
        $this->mock(SmsManagerService::class, function (MockInterface $mock) use ($refusal, $status, $onStatus, $throws) {
            $mock->shouldReceive('gateway')->with('bulksmsbd')->andReturnSelf();
            $mock->shouldReceive('status')->andReturnUsing(function () use ($status, $onStatus) {
                if ($onStatus) {
                    $onStatus();
                }

                return $status;
            });
            $mock->shouldReceive('send')->andReturnUsing(function ($code, $phone, $text) use ($throws) {
                $this->texts[] = [$code, $phone, $text];

                if ($throws) {
                    throw $throws;
                }
            });
            $mock->shouldReceive('lastRefusal')->andReturn($refusal);
        });
    }

    private function telegram(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true], 200)]);
        Settings::group('telegram')->set([
            'telegram_status' => Ask::YES, 'telegram_bot_token' => 'TEST-TOKEN', 'telegram_chat_id' => '-100123',
        ]);
    }

    /** @return string[] the text of every Telegram message sent so far */
    private function notes(): array
    {
        return collect(Http::recorded())
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), 'api.telegram.org'))
            ->map(fn (array $pair) => (string) $pair[0]['text'])
            ->values()
            ->all();
    }

    private function alert(): NotificationAlert
    {
        return NotificationAlert::where('language', CheckoutLeadReminder::ALERT)->firstOrFail();
    }

    /** A lead six minutes idle at the address step, with a basket: due for its text. */
    private function lead(array $attributes = []): CheckoutLead
    {
        $n = ++$this->sequence;

        return CheckoutLead::create($attributes + [
            'token'        => Str::random(32),
            'name'         => 'Rima',
            'phone'        => '17123456' . str_pad((string) $n, 2, '0', STR_PAD_LEFT),
            'country_code' => '+880',
            'state'        => 'Rangpur',
            'city'         => 'Rangpur Sadar',
            'address'      => 'House 1',
            'items'        => [
                ['product_id' => 1, 'variation_id' => null, 'name' => 'Aloe Gel', 'variation' => null, 'quantity' => 2, 'price' => 550],
            ],
            'total'        => 1100,
            'step'         => CheckoutLead::STEP_ADDRESS,
            'status'       => CheckoutLead::STATUS_NEW,
            'last_seen_at' => now()->subMinutes(6),
        ]);
    }

    private function customer(string $phone): User
    {
        $n = ++$this->sequence;

        return User::create([
            'name'         => 'Customer ' . $n,
            'username'     => 'checkout-lead-sms-customer-' . $n,
            'email'        => 'checkout-lead-sms-customer-' . $n . '@example.test',
            'password'     => bcrypt('secret123'),
            'status'       => Status::ACTIVE,
            'phone'        => $phone,
            'country_code' => '+880',
            'is_guest'     => Ask::NO,
        ]);
    }

    private function order(User $user): Order
    {
        return Order::create([
            'order_serial_no' => 'ORD-' . ++$this->sequence,
            'user_id'         => $user->id,
            'subtotal'        => 500,
            'total'           => 500,
            'order_type'      => OrderType::DELIVERY,
            'status'          => OrderStatus::CONFIRMED,
            'payment_status'  => PaymentStatus::UNPAID,
            'order_datetime'  => now(),
            'source'          => Source::WEB,
            'active'          => Ask::YES,
        ]);
    }

    private function send(): array
    {
        return app(CheckoutLeadReminder::class)->run();
    }

    public function test_the_migration_adds_the_columns_and_the_alert_row_switched_on(): void
    {
        $this->assertTrue(Schema::hasColumns('checkout_leads', ['sms_code', 'sms_sent_at', 'sms_failure', 'sms_clicked_at']));

        $alert = $this->alert();

        $this->assertSame('Incomplete Order Reminder', $alert->name);
        $this->assertSame((int) SwitchBox::ON, (int) $alert->sms);
        $this->assertSame((int) SwitchBox::OFF, (int) $alert->mail);
        $this->assertSame((int) SwitchBox::OFF, (int) $alert->push_notification);
        $this->assertSame('Suglow: Your order is waiting! Complete it in one tap: {link}', $alert->sms_message);
        $this->assertSame($alert->sms_message, CheckoutLeadReminder::DEFAULT_MESSAGE);
    }

    public function test_a_lead_idle_five_minutes_is_texted_once(): void
    {
        $this->gateway();
        $lead = $this->lead(['phone' => '1712345678']);

        $result = $this->send();

        $this->assertSame(1, $result['sent']);
        $this->assertNull($result['paused']);
        $this->assertCount(1, $this->texts);

        $lead->refresh();
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{8}$/', (string) $lead->sms_code);
        $this->assertNotNull($lead->sms_sent_at);
        $this->assertNull($lead->sms_failure);

        [$code, $phone, $text] = $this->texts[0];
        $this->assertSame('+880', $code);
        $this->assertSame('1712345678', $phone);
        $this->assertSame('Suglow: Your order is waiting! Complete it in one tap: https://suglow.com/c/' . $lead->sms_code, $text);

        // The same lead never gets a second text, however often this runs.
        $this->send();
        $this->assertCount(1, $this->texts);
    }

    public function test_younger_than_five_or_older_than_thirty_minutes_is_left_alone(): void
    {
        $this->gateway();
        $young = $this->lead(['last_seen_at' => now()->subMinutes(4)]);
        $old   = $this->lead(['last_seen_at' => now()->subMinutes(31)]);

        $result = $this->send();

        $this->assertSame(0, $result['sent']);
        $this->assertSame([], $this->texts);
        $this->assertNull($young->refresh()->sms_sent_at);
        $this->assertNull($old->refresh()->sms_sent_at);
    }

    public function test_a_lead_that_pressed_confirm_waits_fifteen_minutes(): void
    {
        $this->gateway();
        $paying = $this->lead(['step' => CheckoutLead::STEP_CONFIRM, 'last_seen_at' => now()->subMinutes(10)]);

        $this->send();
        $this->assertSame([], $this->texts, 'ten minutes after Confirm Order the shopper may still be paying');
        $this->assertNull($paying->refresh()->sms_sent_at);

        $paying->update(['last_seen_at' => now()->subMinutes(16)]);

        $this->send();
        $this->assertCount(1, $this->texts);
    }

    public function test_no_basket_no_sms(): void
    {
        $this->gateway();
        $this->lead(['items' => []]);
        $this->lead(['items' => null]);

        $this->assertSame(0, $this->send()['sent']);
        $this->assertSame([], $this->texts);
    }

    public function test_a_lead_staff_already_marked_is_skipped(): void
    {
        $this->gateway();
        $this->lead(['status' => CheckoutLead::STATUS_NO_ANSWER]);
        $this->lead(['status' => CheckoutLead::STATUS_CALL_BACK]);
        $this->lead(['status' => CheckoutLead::STATUS_NOT_INTERESTED]);

        $this->assertSame(0, $this->send()['sent']);
        $this->assertSame([], $this->texts);
    }

    public function test_an_ordered_number_is_skipped(): void
    {
        $this->gateway();
        $lead = $this->lead(['phone' => '1811111111']);
        $this->order($this->customer('01811111111'));

        $this->assertSame(0, $this->send()['sent']);
        $this->assertSame([], $this->texts);
        $this->assertNotNull($lead->refresh()->ordered_order_id, 'the order was noticed');
        $this->assertNull($lead->sms_sent_at);
    }

    public function test_one_sms_per_phone_in_seven_days(): void
    {
        $this->gateway();

        // Texted six days ago: this number has had its reminder this week.
        $this->lead(['phone' => '1911111111', 'last_seen_at' => now()->subDays(6), 'sms_sent_at' => now()->subDays(6), 'sms_code' => 'aaaaaaaa']);
        $held = $this->lead(['phone' => '1911111111', 'token' => Str::random(32)]);

        // Texted eight days ago: free again.
        $this->lead(['phone' => '1922222222', 'last_seen_at' => now()->subDays(8), 'sms_sent_at' => now()->subDays(8), 'sms_code' => 'bbbbbbbb']);
        $free = $this->lead(['phone' => '1922222222', 'token' => Str::random(32)]);

        // Yesterday's attempt was refused by the SMS company: nothing reached this number.
        $this->lead(['phone' => '1933333333', 'last_seen_at' => now()->subDay(), 'sms_sent_at' => now()->subDay(), 'sms_code' => 'cccccccc', 'sms_failure' => '1007: Balance Insufficient']);
        $retry = $this->lead(['phone' => '1933333333', 'token' => Str::random(32)]);

        $this->assertSame(2, $this->send()['sent']);

        $this->assertNull($held->refresh()->sms_sent_at);
        $this->assertNotNull($free->refresh()->sms_sent_at);
        $this->assertNotNull($retry->refresh()->sms_sent_at);
        $this->assertEqualsCanonicalizing(['1922222222', '1933333333'], array_column($this->texts, 1));
    }

    public function test_a_number_that_said_not_interested_is_skipped(): void
    {
        $this->gateway();
        $this->lead(['phone' => '1944444444', 'status' => CheckoutLead::STATUS_NOT_INTERESTED, 'last_seen_at' => now()->subDays(20)]);
        $again = $this->lead(['phone' => '1944444444', 'token' => Str::random(32)]);

        $this->assertSame(0, $this->send()['sent']);
        $this->assertNull($again->refresh()->sms_sent_at);
    }

    public function test_the_hourly_limit_holds_the_rest_back_and_tells_the_owner_once(): void
    {
        $this->gateway();
        $this->telegram();

        for ($i = 0; $i < CheckoutLeadReminder::HOURLY_LIMIT; $i++) {
            $this->lead(['phone' => '15' . str_pad((string) $i, 8, '0', STR_PAD_LEFT), 'last_seen_at' => now()->subMinutes(40), 'sms_sent_at' => now()->subMinutes(35), 'sms_code' => 'h' . str_pad((string) $i, 7, '0', STR_PAD_LEFT)]);
        }
        $waiting = $this->lead();

        $result = $this->send();

        $this->assertSame(0, $result['sent']);
        $this->assertSame(1, $result['held']);
        $this->assertSame([], $this->texts);
        $this->assertNull($waiting->refresh()->sms_sent_at, 'held back, not used up');
        $this->assertCount(1, $this->notes());
        $this->assertStringContainsString((string) CheckoutLeadReminder::HOURLY_LIMIT, $this->notes()[0]);

        // The next minute's run does not repeat the note.
        $this->send();
        $this->assertCount(1, $this->notes());
    }

    public function test_the_daily_limit_holds_the_rest_back(): void
    {
        $this->gateway();

        for ($i = 0; $i < CheckoutLeadReminder::DAILY_LIMIT; $i++) {
            $this->lead(['phone' => '16' . str_pad((string) $i, 8, '0', STR_PAD_LEFT), 'last_seen_at' => now()->subHours(5), 'sms_sent_at' => now()->subHours(5), 'sms_code' => 'd' . str_pad((string) $i, 7, '0', STR_PAD_LEFT)]);
        }
        $waiting = $this->lead();

        $result = $this->send();

        $this->assertSame(0, $result['sent']);
        $this->assertSame(1, $result['held']);
        $this->assertNull($waiting->refresh()->sms_sent_at);
    }

    public function test_switched_off_blank_or_missing_text_pauses_without_stamping(): void
    {
        $this->gateway();
        $lead = $this->lead();

        $this->alert()->update(['sms' => SwitchBox::OFF]);
        $this->assertSame('switch', $this->send()['paused']);

        $this->alert()->update(['sms' => SwitchBox::ON, 'sms_message' => '   ']);
        $this->assertSame('switch', $this->send()['paused']);

        $this->alert()->delete();
        $this->assertSame('switch', $this->send()['paused']);

        $this->assertSame([], $this->texts);
        $this->assertNull($lead->refresh()->sms_sent_at, 'a paused run uses up nobody\'s one reminder');
    }

    public function test_no_gateway_pauses_without_stamping(): void
    {
        $this->gateway(null, false);
        $lead = $this->lead();

        $result = $this->send();

        $this->assertSame('gateway', $result['paused']);
        $this->assertSame([], $this->texts);
        $this->assertNull($lead->refresh()->sms_sent_at);
    }

    public function test_a_refusal_is_recorded_stops_the_run_and_is_not_counted(): void
    {
        $this->gateway('1007: Balance Insufficient');
        $this->telegram();

        $first  = $this->lead(['last_seen_at' => now()->subMinutes(9)]);
        $second = $this->lead(['last_seen_at' => now()->subMinutes(7)]);

        $result = $this->send();

        $this->assertSame(0, $result['sent']);
        $this->assertSame(1, $result['failed']);
        $this->assertCount(1, $this->texts, 'one refused message, then the run stops');

        $first->refresh();
        $this->assertNotNull($first->sms_sent_at);
        $this->assertSame('1007: Balance Insufficient', $first->sms_failure);
        $this->assertNull($second->refresh()->sms_sent_at, 'the next shopper keeps their one reminder');

        $this->assertCount(1, $this->notes());
        $this->assertStringContainsString('1007: Balance Insufficient', $this->notes()[0]);

        // A refused message reached nobody: it is not one of the hour's twenty.
        $this->assertSame(0, CheckoutLead::query()->texted()->count());
    }

    public function test_a_thrown_send_is_recorded_as_error_with_the_class_only(): void
    {
        $this->gateway(null, true, null, new \RuntimeException('https://sms.example/api?api_key=SECRET'));
        $lead = $this->lead();

        $result = $this->send();

        $this->assertSame(1, $result['failed']);
        $lead->refresh();
        $this->assertSame('ERROR: RuntimeException', $lead->sms_failure);
        $this->assertStringNotContainsString('SECRET', (string) $lead->sms_failure);
    }

    public function test_a_lead_claimed_by_another_run_is_not_sent_twice(): void
    {
        $lead = $this->lead();

        // Another run (the real cron racing the traffic-driven fallback)
        // claims the lead after this one read it and before it sends.
        $this->gateway(null, true);
        $reminder = app(CheckoutLeadReminder::class);
        $candidates = $reminder->candidates();
        $this->assertCount(1, $candidates);

        CheckoutLead::whereKey($lead->id)->update(['sms_sent_at' => now(), 'sms_code' => 'zzzzzzzz']);

        $this->assertFalse($reminder->claim($candidates->first(), 'yyyyyyyy'));
        $this->assertSame('zzzzzzzz', $lead->refresh()->sms_code, 'the other run\'s link stands');
    }

    public function test_the_link_is_added_when_the_text_leaves_it_out(): void
    {
        $this->gateway();
        $this->alert()->update(['sms_message' => 'Suglow: finish your order today']);
        $lead = $this->lead();

        $this->send();

        $this->assertSame('Suglow: finish your order today https://suglow.com/c/' . $lead->refresh()->sms_code, $this->texts[0][2]);
    }

    public function test_name_and_total_are_filled_in(): void
    {
        $this->gateway();
        $this->alert()->update(['sms_message' => 'Hi {name}, your Tk {total} order is waiting: {link}']);
        $named   = $this->lead(['name' => 'Rima Akter', 'total' => 1100, 'last_seen_at' => now()->subMinutes(9)]);
        $unnamed = $this->lead(['name' => null, 'total' => 950.50, 'last_seen_at' => now()->subMinutes(7)]);

        $this->send();

        $this->assertSame('Hi Rima Akter, your Tk 1100 order is waiting: https://suglow.com/c/' . $named->refresh()->sms_code, $this->texts[0][2]);
        $this->assertSame('Hi Customer, your Tk 950.50 order is waiting: https://suglow.com/c/' . $unnamed->refresh()->sms_code, $this->texts[1][2]);
    }

    /**
     * "I can modify the SMS": the wording and the switch are the owner's, on
     * Admin -> Settings -> Notification Alert -> SMS. The form is sent the way
     * that page builds it (one field per message, named by the row's id, and
     * one per switch), through the page's own save.
     */
    public function test_the_wording_saved_on_the_settings_page_is_what_the_next_text_says(): void
    {
        // The other messages of a real shop, so the reminder is one row among many.
        $this->seed(NotificationAlertTableSeeder::class);
        $this->gateway();

        $form = function (string $text, int $switch): array {
            $form = ['type' => 'sms'];
            foreach (NotificationAlert::all() as $alert) {
                $mine = $alert->language === CheckoutLeadReminder::ALERT;
                $form[(string) $alert->id] = $mine ? $text : $alert->sms_message;
                $form['sms' . $alert->id]  = (string) ($mine ? $switch : $alert->sms);
            }

            return $form;
        };
        $save = fn (array $form) => app(NotificationAlertService::class)->update(Request::create('/', 'PUT', $form));

        $save($form('Hi {name}, your Suglow cart of Tk {total} is saved for you: {link}', (int) SwitchBox::ON));
        $first = $this->lead(['name' => 'Rima', 'total' => 1100]);

        $this->assertSame(1, $this->send()['sent']);
        $this->assertSame('Hi Rima, your Suglow cart of Tk 1100 is saved for you: https://suglow.com/c/' . $first->refresh()->sms_code, $this->texts[0][2]);

        // Saving the page changed no other message's switch or words.
        $this->assertSame((int) SwitchBox::OFF, (int) NotificationAlert::where('language', 'order_pending_message')->value('sms'));
        $this->assertSame('Your order is successfully placed.', NotificationAlert::where('language', 'order_pending_message')->value('sms_message'));

        // The switch on the same page stops the texts.
        $save($form('Hi {name}, your Suglow cart of Tk {total} is saved for you: {link}', (int) SwitchBox::OFF));
        $second = $this->lead();

        $result = $this->send();

        $this->assertSame('switch', $result['paused']);
        $this->assertCount(1, $this->texts);
        $this->assertNull($second->refresh()->sms_sent_at);
    }

    public function test_a_bangla_name_in_an_english_text_becomes_customer(): void
    {
        $this->gateway();
        $this->alert()->update(['sms_message' => 'Hi {name}, your order is waiting: {link}']);
        $this->lead(['name' => 'রিমা']);

        $this->send();

        // One Bangla letter turns the whole SMS into 70-character parts.
        $this->assertStringStartsWith('Hi Customer, your order is waiting: ', $this->texts[0][2]);
    }

    public function test_a_bangla_text_keeps_the_bangla_name(): void
    {
        $this->gateway();
        $this->alert()->update(['sms_message' => '{name}, আপনার অর্ডারটি অপেক্ষা করছে: {link}']);
        $this->lead(['name' => 'রিমা']);

        $this->send();

        $this->assertStringStartsWith('রিমা, আপনার অর্ডারটি অপেক্ষা করছে: https://suglow.com/c/', $this->texts[0][2]);
    }

    public function test_dry_run_lists_and_sends_nothing(): void
    {
        $this->gateway();
        $lead = $this->lead(['phone' => '1712345678']);

        $this->artisan('checkout-leads:sms', ['--dry-run' => true])
            ->expectsOutputToContain('01712345678')
            ->assertSuccessful();

        $this->assertSame([], $this->texts);
        $this->assertNull($lead->refresh()->sms_sent_at);
    }

    public function test_the_command_texts_a_due_lead(): void
    {
        $this->gateway();
        $lead = $this->lead();

        $this->artisan('checkout-leads:sms')->assertSuccessful();

        $this->assertCount(1, $this->texts);
        $this->assertNotNull($lead->refresh()->sms_sent_at);
    }

    public function test_the_command_is_scheduled_every_minute_and_in_the_fallback(): void
    {
        $console = file_get_contents(base_path('routes/console.php'));

        $this->assertMatchesRegularExpression(
            "/Schedule::command\('checkout-leads:sms'\)->name\('checkout-leads-sms'\)->everyMinute\(\)->withoutOverlapping\(5\)/",
            $console
        );

        $tasks = ScheduleFallback::tasks();

        $this->assertArrayHasKey('checkout-lead-sms', $tasks);
        $this->assertSame(60, $tasks['checkout-lead-sms'][0]);

        // Among the per-minute jobs at the front, ahead of the hourly and
        // daily ones: the fallback runs one job per page view.
        $names = array_keys($tasks);
        $this->assertLessThan(array_search('product-feed', $names, true), array_search('checkout-lead-sms', $names, true));
    }
}
