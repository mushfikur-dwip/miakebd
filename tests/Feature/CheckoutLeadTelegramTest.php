<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Source;
use App\Enums\Status;
use App\Models\CheckoutLead;
use App\Models\Order;
use App\Models\User;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * checkout-leads:notify - the Telegram ping telling staff a shopper has gone
 * quiet mid-checkout while they are still worth calling back. See the design
 * doc's "Telegram" section for the window, the once-per-lead rule, and what
 * the message carries.
 */
class CheckoutLeadTelegramTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Pinned so the admin link in the message is predictable.
        config(['app.url' => 'https://suglow.com']);
    }

    private function telegram(int $status = Ask::YES): void
    {
        Settings::group('telegram')->set([
            'telegram_status' => $status, 'telegram_bot_token' => 'TEST-TOKEN', 'telegram_chat_id' => '-100123',
        ]);
    }

    /** A lead row with everything the message needs; last_seen_at defaults to just past the 30-minute mark. */
    private function lead(array $attributes = []): CheckoutLead
    {
        return CheckoutLead::create($attributes + [
            'token'        => Str::random(32),
            'name'         => 'Rima',
            'phone'        => '1712345678',
            'country_code' => '+880',
            'state'        => 'Dhaka',
            'city'         => 'Mirpur',
            'items'        => [
                ['product_id' => 1, 'variation_id' => null, 'name' => 'Aloe Gel', 'variation' => null, 'quantity' => 2, 'price' => 550],
            ],
            'total'        => 1100,
            'step'         => CheckoutLead::STEP_PAYMENT,
            'status'       => CheckoutLead::STATUS_NEW,
            'last_seen_at' => now()->subMinutes(31),
        ]);
    }

    private function customer(string $phone): User
    {
        $n = ++$this->sequence;

        return User::create([
            'name'         => 'Customer ' . $n,
            'username'     => 'checkout-lead-telegram-customer-' . $n,
            'email'        => 'checkout-lead-telegram-customer-' . $n . '@example.test',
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

    /** @return string[] the text of every Telegram message sent so far */
    private function sent(): array
    {
        return collect(Http::recorded())
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), 'api.telegram.org'))
            ->map(fn (array $pair) => (string) $pair[0]['text'])
            ->values()
            ->all();
    }

    public function test_a_lead_idle_for_thirty_minutes_is_announced_once(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true], 200)]);
        $this->telegram();

        $lead = $this->lead();

        $this->artisan('checkout-leads:notify')->assertSuccessful();

        $this->assertCount(1, $this->sent());
        $text = $this->sent()[0];
        $this->assertStringContainsString('Rima', $text);
        $this->assertStringContainsString('01712345678', $text);
        $this->assertStringContainsString('Mirpur', $text);
        $this->assertStringContainsString('Dhaka', $text);
        $this->assertStringContainsString('Aloe Gel', $text);
        $this->assertStringContainsString('1100', $text);
        $this->assertStringContainsString('https://suglow.com/admin/incomplete-orders', $text);

        $this->assertNotNull($lead->refresh()->notified_at);

        // A second run must not announce the same lead again.
        $this->artisan('checkout-leads:notify')->assertSuccessful();
        $this->assertCount(1, $this->sent());
    }

    public function test_a_lead_still_active_is_not_announced(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true], 200)]);
        $this->telegram();

        $lead = $this->lead(['last_seen_at' => now()->subMinutes(10)]);

        $this->artisan('checkout-leads:notify')->assertSuccessful();

        $this->assertSame([], $this->sent());
        $this->assertNull($lead->refresh()->notified_at);
    }

    public function test_ordered_not_new_and_old_leads_are_skipped(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true], 200)]);
        $this->telegram();

        $customer = $this->customer('1711111111');
        $order    = $this->order($customer);

        // Already ordered.
        $this->lead(['phone' => '1711111111', 'ordered_order_id' => $order->id, 'ordered_at' => now()]);
        // Not status New.
        $this->lead(['phone' => '1722222222', 'status' => CheckoutLead::STATUS_NO_ANSWER]);
        // Idle for longer than the 6-hour window.
        $this->lead(['phone' => '1733333333', 'last_seen_at' => now()->subHours(7)]);

        $this->artisan('checkout-leads:notify')->assertSuccessful();

        $this->assertSame([], $this->sent());
    }

    public function test_at_most_twenty_per_run(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true], 200)]);
        $this->telegram();

        for ($i = 0; $i < 25; $i++) {
            $this->lead([
                'phone'        => '17' . sprintf('%08d', $i),
                'last_seen_at' => now()->subMinutes(40 + $i),
            ]);
        }

        $this->artisan('checkout-leads:notify')->assertSuccessful();

        $this->assertCount(20, $this->sent());
        $this->assertSame(20, CheckoutLead::whereNotNull('notified_at')->count());
        $this->assertSame(5, CheckoutLead::whereNull('notified_at')->count());
    }

    public function test_with_telegram_off_leads_are_marked_without_sending(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true], 200)]);
        $this->telegram(Ask::NO);

        $lead = $this->lead();

        $this->artisan('checkout-leads:notify')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertNotNull($lead->refresh()->notified_at);
    }

    /**
     * Fix round 1 (security ruling, finding 3a): a basket-less lead is just
     * someone who typed a number and left - never worth a call, and the
     * easiest way to flood the chat by hitting the capture endpoint
     * repeatedly. Left alone entirely: no message, notified_at stays null so
     * it is reconsidered if a basket ever appears.
     */
    public function test_an_empty_basket_lead_gets_no_alert_and_keeps_notified_at_null(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true], 200)]);
        $this->telegram();

        $lead = $this->lead(['items' => []]);

        $this->artisan('checkout-leads:notify')->assertSuccessful();

        $this->assertSame([], $this->sent());
        $this->assertNull($lead->refresh()->notified_at);
    }

    /**
     * Fix round 2 (security re-review, finding 1): the basket filter must be
     * a SQL `whereJsonLength` clause, not a PHP filter applied after a
     * limited fetch - otherwise a flood of cheap, basket-less rows (30/hour
     * per IP via the capture endpoint) could occupy every slot of that fetch
     * and starve a real lead out of ever being reached, however many runs go
     * by while the flood keeps refreshing itself with newer empty rows.
     */
    public function test_a_real_lead_is_not_starved_by_a_flood_of_basket_less_leads(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true], 200)]);
        $this->telegram();

        // 150 basket-less rows, all idle longer (and so sorted ahead of) the
        // one real lead - more than the old PHP-side fetch-then-filter limit
        // of 100, so this only passes once the basket check lives in SQL.
        for ($i = 0; $i < 150; $i++) {
            $this->lead([
                'phone'        => '17' . sprintf('%08d', $i),
                'items'        => [],
                'last_seen_at' => now()->subMinutes(40 + $i),
            ]);
        }

        $realLead = $this->lead(['phone' => '1799999999', 'last_seen_at' => now()->subMinutes(31)]);

        $this->artisan('checkout-leads:notify')->assertSuccessful();

        $this->assertCount(1, $this->sent());
        $this->assertNotNull($realLead->refresh()->notified_at);
    }

    /** Fix round 1 (security ruling, finding 3b): visitor-typed name text is capped before it reaches Telegram. */
    public function test_a_long_name_is_cut_in_the_message(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true], 200)]);
        $this->telegram();

        $this->lead(['name' => str_repeat('A', 61)]);

        $this->artisan('checkout-leads:notify')->assertSuccessful();

        $text = $this->sent()[0];
        $this->assertStringContainsString('Name: ' . str_repeat('A', 60), $text);
        $this->assertStringNotContainsString(str_repeat('A', 61), $text);
    }

    /**
     * Fix round 2 (security re-review, finding 2; supersedes round 1's
     * stamp-when-over-budget behaviour): once the hourly send budget is
     * spent, a run sends nothing more AND leaves the held-back leads
     * completely unclaimed (notified_at stays null) - stamping them without
     * sending would lose the alert for good, since the window it qualifies
     * under only shrinks from here. It still logs the budget being spent
     * exactly once for the hour. A later run under a fresh hour key sends
     * them normally, still capped at 30 for that hour.
     */
    public function test_the_hourly_budget_holds_back_sends_without_losing_the_leads(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true], 200)]);
        $this->telegram();
        Log::spy();

        Cache::put('checkout-leads:alerts:' . now()->format('YmdH'), 30, now()->addHours(2));

        $leadA = $this->lead(['phone' => '1711111111']);
        $leadB = $this->lead(['phone' => '1722222222']);

        $this->artisan('checkout-leads:notify')->assertSuccessful();

        $this->assertSame([], $this->sent());
        $this->assertNull($leadA->refresh()->notified_at);
        $this->assertNull($leadB->refresh()->notified_at);

        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message) => str_contains($message, 'budget'))
            ->once();

        // A later hour has a fresh budget key, so the same leads - still
        // within the idle window relative to the new "now" - are sent.
        $this->travel(1)->hours();
        $this->artisan('checkout-leads:notify')->assertSuccessful();

        $this->assertCount(2, $this->sent());
        $this->assertNotNull($leadA->refresh()->notified_at);
        $this->assertNotNull($leadB->refresh()->notified_at);
    }

    /**
     * Fix round 2 (security re-review, finding 3): the 120-second lock can
     * still be outlasted by twenty slow sends, so the real protection against
     * a double send is the atomic claim notify() takes immediately before
     * sending - the same `whereNull('notified_at')->update(...)` used here
     * directly. Once a lead is claimed, a second attempt on it (whether from
     * a slow, still-running process or a fresh one) affects zero rows and
     * must not result in a second message.
     */
    public function test_a_lead_is_claimed_atomically_so_it_is_never_sent_twice(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true], 200)]);
        $this->telegram();

        $lead = $this->lead();

        $this->artisan('checkout-leads:notify')->assertSuccessful();
        $this->assertCount(1, $this->sent());
        $this->assertNotNull($lead->refresh()->notified_at);

        // The exact claim step notify() takes, repeated directly: a second
        // attempt on an already-claimed lead affects 0 rows.
        $secondClaim = CheckoutLead::query()->whereKey($lead->id)->whereNull('notified_at')->update(['notified_at' => now()]);
        $this->assertSame(0, $secondClaim);

        // And a whole second run - the realistic case, e.g. a slow run whose
        // lock expired while a fresh one already handled this lead - sends
        // nothing more for it either.
        $this->artisan('checkout-leads:notify')->assertSuccessful();
        $this->assertCount(1, $this->sent(), 'still only the one message ever sent for this lead');
    }

    /**
     * Fix round 1 (security ruling, finding 4): cron and ScheduleFallback can
     * both try to run this at once. A run that cannot take the lock does
     * nothing at all - no send, no stamp - leaving the real run's lead
     * untouched.
     */
    public function test_a_concurrent_run_is_skipped_via_the_lock(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true], 200)]);
        $this->telegram();

        $lead = $this->lead();

        $lock = Cache::lock('checkout-leads:notify', 120);
        $lock->get();

        try {
            $this->artisan('checkout-leads:notify')->assertSuccessful();

            $this->assertSame([], $this->sent());
            $this->assertNull($lead->refresh()->notified_at);
        } finally {
            $lock->release();
        }
    }

    /**
     * Final review, finding 9: with Telegram off nothing is ever actually
     * sent, so the hourly send budget must not apply to it at all - every
     * eligible lead still gets claimed and stamped, however many there are,
     * even with the budget counter already at its cap for the hour.
     */
    public function test_with_telegram_off_the_hourly_budget_never_holds_leads_back(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true], 200)]);
        $this->telegram(Ask::NO);

        // Spent for this hour - with Telegram on this would hold every lead
        // back unclaimed (see test_the_hourly_budget_holds_back_sends_without_losing_the_leads above).
        Cache::put('checkout-leads:alerts:' . now()->format('YmdH'), 30, now()->addHours(2));

        $leadA = $this->lead(['phone' => '1711111111']);
        $leadB = $this->lead(['phone' => '1722222222']);

        $this->artisan('checkout-leads:notify')->assertSuccessful();

        $this->assertSame([], $this->sent());
        $this->assertNotNull($leadA->refresh()->notified_at);
        $this->assertNotNull($leadB->refresh()->notified_at);
    }

    /**
     * Final review, finding 10: LOG_LEVEL=error in production hides
     * Log::warning, so a notify-command failure now logs Log::error - but at
     * most once per clock hour, since this command runs every five minutes
     * and a standing failure must not bury every other alert under a repeat
     * of itself. Forced via the Settings facade (only touched once, when
     * TelegramNotifier::enabled() reads it) rather than anything shared with
     * unrelated code, since this runs as a command with no HTTP middleware
     * to protect against.
     */
    public function test_a_notify_command_failure_logs_at_most_once_per_hour(): void
    {
        Log::spy();
        Settings::shouldReceive('group')->andThrow(new \RuntimeException('boom', 7));

        $this->lead();

        $this->artisan('checkout-leads:notify')->assertSuccessful();
        $this->artisan('checkout-leads:notify')->assertSuccessful();

        Log::shouldHaveReceived('error')
            ->withArgs(fn ($message, $context) => $message === 'checkout-leads:notify failed'
                && $context['error'] === \RuntimeException::class
                && $context['code'] === 7)
            ->once();

        $this->travel(1)->hours();
        $this->artisan('checkout-leads:notify')->assertSuccessful();

        Log::shouldHaveReceived('error')->twice();
    }
}
