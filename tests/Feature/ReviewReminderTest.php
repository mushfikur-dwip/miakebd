<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\Role as EnumRole;
use App\Enums\ReturnOrderStatus;
use App\Enums\Source;
use App\Enums\Status;
use App\Enums\SwitchBox;
use App\Mail\OrderMail;
use App\Models\NotificationAlert;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\ReturnAndRefund;
use App\Models\ReturnReason;
use App\Models\Stock;
use App\Models\User;
use App\Services\ReviewReminderService;
use App\Services\SmsManagerService;
use App\Services\SmsService;
use App\Support\ReviewLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Mockery\MockInterface;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The hourly `reviews:remind` command: three days after delivery, one nudge
 * to rate whatever on that order is still unrated, through whichever
 * channels Settings > Notification Alert has switched on.
 */
class ReviewReminderTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-04 12:00:00');

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->product = Product::create([
            'name' => 'Serum', 'slug' => 'serum', 'sku' => 'SERUM1', 'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES,
            'buying_price' => 100, 'selling_price' => 500, 'variation_price' => 500,
        ]);
    }

    private function customer(string $name): User
    {
        $user = User::create([
            'name' => $name, 'username' => strtolower($name) . random_int(1000, 999999), 'email' => strtolower(str_replace(' ', '', $name)) . random_int(1000, 999999) . '@example.com',
            'password' => bcrypt('secret123'), 'phone' => '017' . random_int(10000000, 99999999), 'country_code' => '+880',
            'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $user->assignRole(EnumRole::CUSTOMER);

        return $user;
    }

    /**
     * A delivered order for $this->product (as CustomerDataTest::deliveredOrder),
     * with delivered_at then forced to $deliveredAt by a plain query - the
     * observer's `saving` would put the stamp back on a null.
     */
    private function deliveredOrderAt(User $owner, ?string $deliveredAt): Order
    {
        $order = Order::create([
            'user_id' => $owner->id, 'order_type' => OrderType::DELIVERY, 'subtotal' => 1000, 'total' => 1095,
            'discount' => 0, 'tax' => 0, 'shipping_charge' => 95, 'status' => OrderStatus::DELIVERED, 'payment_status' => 5,
            'source' => Source::WEB, 'payment_method' => 2, 'active' => Ask::YES, 'order_datetime' => now(),
        ]);
        $order->update(['order_serial_no' => 'SN' . $order->id]);

        Stock::create([
            'product_id' => $this->product->id, 'model_type' => Order::class, 'model_id' => $order->id,
            'item_type' => Product::class, 'item_id' => $this->product->id, 'variation_names' => '', 'sku' => 'SERUM1',
            'price' => 500, 'quantity' => -2, 'discount' => 0, 'tax' => 0, 'subtotal' => 1000, 'total' => 1000,
            'status' => Status::ACTIVE,
        ]);

        DB::table('orders')->where('id', $order->id)->update(['delivered_at' => $deliveredAt]);

        return $order->fresh();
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
            $expectations($mock);
        });
    }

    public function test_only_orders_delivered_three_to_fourteen_days_ago_qualify(): void
    {
        $owner = $this->customer('Rima');
        $two   = $this->deliveredOrderAt($owner, '2026-11-02 12:00:00');
        $three = $this->deliveredOrderAt($owner, '2026-11-01 11:59:00');
        $old   = $this->deliveredOrderAt($owner, '2026-10-20 12:00:00');
        $unstamped = $this->deliveredOrderAt($owner, null);

        $ids = app(ReviewReminderService::class)->candidates(now())->pluck('id')->all();

        $this->assertSame([$three->id], $ids);
    }

    public function test_a_reminder_goes_out_once_with_the_link_and_the_order_stamped(): void
    {
        config(['app.url' => 'https://suglow.com']);
        $owner = $this->customer('Rima Akter');
        $order = $this->deliveredOrderAt($owner, '2026-11-01 12:00:00');
        Mail::fake();
        $this->gateway(function (MockInterface $mock) use ($order, $owner) {
            $mock->shouldReceive('send')->once()->with('+880', $owner->phone,
                'Hi Rima, how are you liking your order #' . $order->order_serial_no . '? Rate your products in one tap: https://suglow.com/rate/' . $order->id . '/' . ReviewLink::token($order->id));
        });

        $this->artisan('reviews:remind')->expectsOutput('Sent 1 review reminder(s), skipped 0.')->assertSuccessful();
        $this->artisan('reviews:remind')->expectsOutput('Sent 0 review reminder(s), skipped 0.')->assertSuccessful();

        $this->assertNotNull($order->fresh()->review_reminder_sent_at);
        Mail::assertSent(OrderMail::class, fn (OrderMail $mail) => $mail->hasTo($owner->email) && $mail->subject === 'How are you liking order #' . $order->order_serial_no . '?');
    }

    public function test_a_fully_rated_order_is_stamped_and_skipped_without_a_message(): void
    {
        $owner = $this->customer('Rima');
        $order = $this->deliveredOrderAt($owner, '2026-11-01 12:00:00');
        ProductReview::create(['user_id' => $owner->id, 'product_id' => $this->product->id, 'star' => 5, 'review' => '']);
        Mail::fake();
        $this->gateway(fn (MockInterface $mock) => $mock->shouldNotReceive('send'));

        $this->artisan('reviews:remind')->expectsOutput('Sent 0 review reminder(s), skipped 1.')->assertSuccessful();

        $this->assertNotNull($order->fresh()->review_reminder_sent_at);
        Mail::assertNothingSent();
    }

    public function test_till_sales_returned_orders_and_inactive_customers_are_left_alone(): void
    {
        $owner = $this->customer('Rima');
        $till = $this->deliveredOrderAt($owner, '2026-11-01 12:00:00');
        $till->forceFill(['source' => Source::POS])->save();
        $returned = $this->deliveredOrderAt($owner, '2026-11-01 12:00:00');
        $reason = ReturnReason::firstOrCreate(['title' => 'Damaged'], ['status' => Status::ACTIVE]);
        ReturnAndRefund::create([
            'user_id' => $owner->id, 'order_id' => $returned->id, 'order_serial_no' => $returned->order_serial_no,
            'return_reason_id' => $reason->id, 'note' => 'Damaged', 'status' => ReturnOrderStatus::PENDING,
        ]);
        $blocked = $this->customer('Blocked');
        $blocked->forceFill(['status' => Status::INACTIVE])->save();
        $this->deliveredOrderAt($blocked, '2026-11-01 12:00:00');

        $this->assertSame([], app(ReviewReminderService::class)->candidates(now())->pluck('id')->all());
    }

    public function test_nothing_is_sent_outside_ten_to_nine(): void
    {
        Carbon::setTestNow('2026-11-04 03:00:00');
        $this->deliveredOrderAt($this->customer('Rima'), '2026-11-01 02:00:00');
        Mail::fake();
        $this->gateway(fn (MockInterface $mock) => $mock->shouldNotReceive('send'));

        $this->artisan('reviews:remind')->expectsOutput('Quiet hours (10:00-21:00); nothing sent.')->assertSuccessful();

        $this->assertNull(Order::sole()->review_reminder_sent_at);
    }

    public function test_switching_the_channels_off_sends_nothing_but_still_stamps(): void
    {
        NotificationAlert::where('language', ReviewReminderService::ALERT)->update(['sms' => SwitchBox::OFF, 'mail' => SwitchBox::OFF]);
        $order = $this->deliveredOrderAt($this->customer('Rima'), '2026-11-01 12:00:00');
        Mail::fake();
        $this->gateway(fn (MockInterface $mock) => $mock->shouldNotReceive('send'));

        $this->artisan('reviews:remind')->assertSuccessful();

        $this->assertNotNull($order->fresh()->review_reminder_sent_at);
        Mail::assertNothingSent();
    }

    public function test_a_dry_run_counts_without_sending_or_stamping(): void
    {
        $order = $this->deliveredOrderAt($this->customer('Rima'), '2026-11-01 12:00:00');
        Mail::fake();
        $this->gateway(fn (MockInterface $mock) => $mock->shouldNotReceive('send'));

        $this->artisan('reviews:remind --dry-run')->expectsOutput('Sent 1 review reminder(s), skipped 0.')->assertSuccessful();

        $this->assertNull($order->fresh()->review_reminder_sent_at);
        Mail::assertNothingSent();
    }

    public function test_a_failing_gateway_does_not_stop_the_run_or_cause_a_retry(): void
    {
        $owner = $this->customer('Rima');
        $first  = $this->deliveredOrderAt($owner, '2026-11-01 12:00:00');
        $second = $this->deliveredOrderAt($owner, '2026-11-01 12:00:00');
        Mail::fake();
        $this->gateway(fn (MockInterface $mock) => $mock->shouldReceive('send')->twice()->andThrow(new \RuntimeException('gateway down')));

        $this->artisan('reviews:remind')->assertSuccessful();

        $this->assertNotNull($first->fresh()->review_reminder_sent_at);
        $this->assertNotNull($second->fresh()->review_reminder_sent_at);
        $this->assertSame(0, app(ReviewReminderService::class)->candidates(now())->count());
    }

    public function test_an_order_is_claimed_only_once(): void
    {
        $order = $this->deliveredOrderAt($this->customer('Rima'), '2026-11-01 12:00:00');
        $service = app(ReviewReminderService::class);

        $this->assertTrue($service->claim($order->id, now()));
        $this->assertFalse($service->claim($order->id, now()), 'a second run holding the same row must not send again');
    }

    public function test_a_missing_alert_row_pauses_the_reminders_without_stamping(): void
    {
        NotificationAlert::where('language', ReviewReminderService::ALERT)->delete();
        $order = $this->deliveredOrderAt($this->customer('Rima'), '2026-11-01 12:00:00');
        Mail::fake();
        Log::spy();
        $this->gateway(fn (MockInterface $mock) => $mock->shouldNotReceive('send'));

        $this->artisan('reviews:remind')
            ->expectsOutput('Review reminders are paused: the Review Reminder Message is missing from Settings > Notification Alert.')
            ->assertSuccessful();

        $this->assertNull($order->fresh()->review_reminder_sent_at);
        Mail::assertNothingSent();
        Log::shouldHaveReceived('warning')->once()->with('Review reminders paused: the review_reminder_message notification alert row is missing.');
    }

    public function test_an_order_whose_only_product_was_deleted_is_skipped_without_a_message(): void
    {
        $order = $this->deliveredOrderAt($this->customer('Rima'), '2026-11-01 12:00:00');
        $this->product->delete();
        Mail::fake();
        $this->gateway(fn (MockInterface $mock) => $mock->shouldNotReceive('send'));

        $this->artisan('reviews:remind')->expectsOutput('Sent 0 review reminder(s), skipped 1.')->assertSuccessful();

        $this->assertNotNull($order->fresh()->review_reminder_sent_at);
        Mail::assertNothingSent();
    }

    public function test_a_dry_run_lists_its_candidates_even_in_quiet_hours(): void
    {
        Carbon::setTestNow('2026-11-04 03:00:00');
        $order = $this->deliveredOrderAt($this->customer('Rima'), '2026-11-01 02:00:00');
        Mail::fake();
        $this->gateway(fn (MockInterface $mock) => $mock->shouldNotReceive('send'));

        $this->artisan('reviews:remind --dry-run')
            ->expectsOutput('#' . $order->order_serial_no . '  delivered 2026-11-01 02:00  unrated 1')
            ->expectsOutput('Sent 1 review reminder(s), skipped 0.')
            ->assertSuccessful();

        $this->assertNull($order->fresh()->review_reminder_sent_at);
        Mail::assertNothingSent();
    }

    public function test_the_reminder_is_scheduled_hourly_and_in_the_fallback(): void
    {
        // Same shape as SearchLogTest::test_the_prune_is_scheduled_and_in_the_fallback.
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'reviews:remind'));

        $this->assertCount(1, $events);
        $this->assertSame('0 * * * *', $events->first()->expression);
        $this->assertSame(60, $events->first()->expiresAt, 'a killed run must not hold the overlap lock for a whole day');
        $this->assertArrayHasKey('review-reminders', \App\Support\ScheduleFallback::tasks());
    }
}
