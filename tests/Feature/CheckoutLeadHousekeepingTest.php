<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Source;
use App\Enums\Status;
use App\Models\Address;
use App\Models\CheckoutLead;
use App\Models\Order;
use App\Models\User;
use App\Support\ScheduleFallback;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * checkout-leads:prune (the 90-day clean-up) and checkout-leads:backfill (the
 * one-time catch-up for guests who pressed Continue before this feature
 * existed). See the design doc's "Housekeeping" section.
 */
class CheckoutLeadHousekeepingTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    private function lead(array $attributes = [], ?Carbon $lastSeenAt = null): CheckoutLead
    {
        $lastSeenAt ??= now();

        return CheckoutLead::create($attributes + [
            'token'        => Str::random(32),
            'phone'        => '17' . sprintf('%08d', ++$this->sequence),
            'country_code' => '+880',
            'step'         => CheckoutLead::STEP_TYPING,
            'status'       => CheckoutLead::STATUS_NEW,
            'last_seen_at' => $lastSeenAt,
        ]);
    }

    /** A guest user (is_guest = YES), created_at pinned exactly like the Task 1 fixtures do. */
    private function guest(string $phone, Carbon $createdAt, array $more = []): User
    {
        $n = ++$this->sequence;

        $guest = User::create($more + [
            'name'         => $more['name'] ?? ('Guest ' . $n),
            'username'     => 'checkout-lead-guest-' . $n,
            'email'        => 'checkout-lead-guest-' . $n . '@example.test',
            'password'     => bcrypt('secret123'),
            'status'       => Status::ACTIVE,
            'phone'        => $phone,
            'country_code' => '+880',
            'is_guest'     => Ask::YES,
        ]);

        User::where('id', $guest->id)->update(['created_at' => $createdAt]);

        return $guest->fresh();
    }

    private function address(User $user, array $attributes = []): Address
    {
        return Address::create($attributes + [
            'full_name'    => 'Address Person',
            'country_code' => '+880',
            'phone'        => $user->phone,
            'country'      => 'Bangladesh',
            'address'      => 'House 1',
            'state'        => 'Dhaka',
            'city'         => 'Mirpur',
            'user_id'      => $user->id,
        ]);
    }

    private function customer(string $phone): User
    {
        $n = ++$this->sequence;

        return User::create([
            'name'         => 'Customer ' . $n,
            'username'     => 'checkout-lead-housekeeping-customer-' . $n,
            'email'        => 'checkout-lead-housekeeping-customer-' . $n . '@example.test',
            'password'     => bcrypt('secret123'),
            'status'       => Status::ACTIVE,
            'phone'        => $phone,
            'country_code' => '+880',
            'is_guest'     => Ask::NO,
        ]);
    }

    /** An order row, created_at pinned - mirrors CheckoutLeadOrderedTest. */
    private function order(User $user, ?Carbon $createdAt = null): Order
    {
        $createdAt ??= now();

        $order = Order::create([
            'order_serial_no' => 'ORD-' . ++$this->sequence,
            'user_id'         => $user->id,
            'subtotal'        => 500,
            'total'           => 500,
            'order_type'      => OrderType::DELIVERY,
            'status'          => OrderStatus::CONFIRMED,
            'payment_status'  => PaymentStatus::UNPAID,
            'order_datetime'  => $createdAt,
            'source'          => Source::WEB,
            'active'          => Ask::YES,
        ]);

        Order::where('id', $order->id)->update(['created_at' => $createdAt]);

        return $order->fresh();
    }

    // ------------------------------------------------------------------ prune

    public function test_prune_deletes_rows_older_than_ninety_days(): void
    {
        $old  = $this->lead([], now()->subDays(91));
        $kept = $this->lead([], now()->subDays(89));

        $this->artisan('checkout-leads:prune')->assertSuccessful();

        $this->assertNull(CheckoutLead::find($old->id));
        $this->assertNotNull(CheckoutLead::find($kept->id));
    }

    // --------------------------------------------------------------- backfill

    public function test_backfill_adds_recent_guests_who_never_ordered(): void
    {
        $guest = $this->guest('1712345678', now()->subDays(3), ['name' => 'Rima']);
        $this->address($guest, ['full_name' => 'Rima', 'state' => 'Dhaka', 'city' => 'Mirpur', 'address' => 'House 4']);

        $this->artisan('checkout-leads:backfill')->assertSuccessful();

        $this->assertSame(1, CheckoutLead::count());

        $lead = CheckoutLead::first();
        $this->assertNull($lead->token);
        $this->assertSame($guest->id, $lead->user_id);
        $this->assertSame('Rima', $lead->name);
        $this->assertSame('1712345678', $lead->phone);
        $this->assertSame('+880', $lead->country_code);
        $this->assertSame('Dhaka', $lead->state);
        $this->assertSame('Mirpur', $lead->city);
        $this->assertSame('House 4', $lead->address);
        $this->assertSame([], $lead->items);
        $this->assertNull($lead->total);
        $this->assertSame(CheckoutLead::STEP_ADDRESS, $lead->step);
        $this->assertSame(CheckoutLead::STATUS_NEW, $lead->status);
        $this->assertTrue($lead->created_at->equalTo($guest->created_at));
        $this->assertTrue($lead->last_seen_at->equalTo($guest->created_at));
        $this->assertNotNull($lead->notified_at);
    }

    public function test_backfill_uses_the_address_name_when_the_guest_has_none(): void
    {
        $guest = $this->guest('1712345678', now()->subDays(3), ['name' => '']);
        $this->address($guest, ['full_name' => 'Address Rima']);

        $this->artisan('checkout-leads:backfill')->assertSuccessful();

        $this->assertSame('Address Rima', CheckoutLead::first()->name);
    }

    public function test_backfill_skips_guests_without_an_address(): void
    {
        $this->guest('1712345678', now()->subDays(3));

        $this->artisan('checkout-leads:backfill')->assertSuccessful();

        $this->assertSame(0, CheckoutLead::count());
    }

    public function test_backfill_skips_guests_who_ordered_later_on_another_row(): void
    {
        // Same phone, two different guest rows (different formatting) - the
        // newer one went on to buy, so the number must be skipped entirely,
        // not fall back to the older row that never ordered.
        $older = $this->guest('1712345678', now()->subDays(10), ['name' => 'Old Guest Row']);
        $this->address($older);

        $newer = $this->guest('01712345678', now()->subDays(3), ['name' => 'New Guest Row']);
        $this->address($newer);
        $customer = $this->customer('1712345678');
        $this->order($customer, now()->subDays(2));

        $this->artisan('checkout-leads:backfill')->assertSuccessful();

        $this->assertSame(0, CheckoutLead::count());
    }

    public function test_backfill_skips_numbers_that_already_have_a_lead_and_is_idempotent(): void
    {
        $guest = $this->guest('1712345678', now()->subDays(3));
        $this->address($guest);

        $this->artisan('checkout-leads:backfill')->assertSuccessful();
        $this->assertSame(1, CheckoutLead::count());

        $this->artisan('checkout-leads:backfill')->assertSuccessful();
        $this->assertSame(1, CheckoutLead::count(), 'running it again must not add a second row');
    }

    public function test_backfill_ignores_guests_older_than_the_window(): void
    {
        $guest = $this->guest('1712345678', now()->subDays(40));
        $this->address($guest);

        $this->artisan('checkout-leads:backfill')->assertSuccessful();
        $this->assertSame(0, CheckoutLead::count());

        $this->artisan('checkout-leads:backfill', ['--days' => 60])->assertSuccessful();
        $this->assertSame(1, CheckoutLead::count());
    }

    // --------------------------------------------------------------- schedule

    public function test_both_commands_are_scheduled_and_in_the_fallback(): void
    {
        $tasks = ScheduleFallback::tasks();
        $this->assertArrayHasKey('checkout-lead-alerts', $tasks);
        $this->assertArrayHasKey('checkout-lead-prune', $tasks);

        $events = collect(app(Schedule::class)->events())->map(fn ($event) => (string) $event->command);

        $this->assertTrue($events->contains(fn ($command) => str_contains($command, 'checkout-leads:notify')), 'checkout-leads:notify is not scheduled');
        $this->assertTrue($events->contains(fn ($command) => str_contains($command, 'checkout-leads:prune')), 'checkout-leads:prune is not scheduled');
    }
}
