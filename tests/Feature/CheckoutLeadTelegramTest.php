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
use Illuminate\Support\Facades\Http;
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
}
