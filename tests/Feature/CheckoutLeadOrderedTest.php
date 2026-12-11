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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * CheckoutLead is a saved-but-unfinished checkout (an "incomplete order").
 * This only tests the table/model plumbing and refreshOrdered(): whether a
 * lead's number went on to actually buy something, by any legacy phone shape
 * a customer account might carry.
 */
class CheckoutLeadOrderedTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    /** A lead row, with created_at pinned so "before/after the lead" tests are exact. */
    private function makeLead(array $attributes = [], ?Carbon $createdAt = null): CheckoutLead
    {
        $createdAt ??= now();

        $lead = CheckoutLead::create($attributes + [
            'token'        => Str::random(32),
            'phone'        => '1712345678',
            'country_code' => '+880',
            'step'         => CheckoutLead::STEP_TYPING,
            'status'       => CheckoutLead::STATUS_NEW,
            'last_seen_at' => $createdAt,
        ]);

        CheckoutLead::where('id', $lead->id)->update(['created_at' => $createdAt]);

        return $lead->fresh();
    }

    /** A customer account, phone/country_code fully controlled by the test. */
    private function customer(string $phone, $countryCode = '+880', array $more = []): User
    {
        $n = ++$this->sequence;

        return User::create($more + [
            'name'         => 'Customer ' . $n,
            'username'     => 'checkout-lead-customer-' . $n,
            'email'        => 'checkout-lead-customer-' . $n . '@example.test',
            'password'     => bcrypt('secret123'),
            'status'       => Status::ACTIVE,
            'phone'        => $phone,
            'country_code' => $countryCode,
            'is_guest'     => Ask::NO,
        ]);
    }

    /** An order row, created_at pinned the same way as makeLead(). */
    private function order(User $user, array $attributes = [], ?Carbon $createdAt = null): Order
    {
        $createdAt ??= now();

        $order = Order::create($attributes + [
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

    // ------------------------------------------------------------- refreshOrdered

    public function test_a_website_order_by_the_same_number_after_the_lead_marks_it_ordered(): void
    {
        $lead     = $this->makeLead(['phone' => '1712345678'], Carbon::parse('2026-11-01 10:00:00'));
        $customer = $this->customer('1712345678');
        $order    = $this->order($customer, [], Carbon::parse('2026-11-01 10:05:00'));

        $stamped = CheckoutLead::refreshOrdered();

        $this->assertSame(1, $stamped);
        $this->assertSame(1, CheckoutLead::query()->ordered()->count());

        $lead->refresh();
        $this->assertSame($order->id, $lead->orderedOrder->id);
        $this->assertNotNull($lead->ordered_at);
    }

    public static function legacyPhoneFormProvider(): array
    {
        return [
            'leading zero'       => ['01712345678', '+880'],
            'leading 880'        => ['8801712345678', '880'],
            'leading plus 880'   => ['+8801712345678', ''],
            'empty country code' => ['01712345678', null],
        ];
    }

    #[DataProvider('legacyPhoneFormProvider')]
    public function test_every_legacy_phone_form_counts(string $accountPhone, ?string $countryCode): void
    {
        $lead = $this->makeLead(['phone' => '1712345678'], Carbon::parse('2026-11-01 10:00:00'));
        $customer = $this->customer($accountPhone, $countryCode);
        $this->order($customer, [], Carbon::parse('2026-11-01 10:05:00'));

        CheckoutLead::refreshOrdered();

        $this->assertTrue($lead->refresh()->ordered_order_id !== null);
    }

    public function test_another_number_does_not_count(): void
    {
        $lead     = $this->makeLead(['phone' => '1712345678'], Carbon::parse('2026-11-01 10:00:00'));
        $customer = $this->customer('1900000000');
        $this->order($customer, [], Carbon::parse('2026-11-01 10:05:00'));

        CheckoutLead::refreshOrdered();

        $this->assertNull($lead->refresh()->ordered_order_id);
        $this->assertSame(1, CheckoutLead::query()->notOrdered()->count());
    }

    public function test_refresh_only_looks_at_given_leads_and_leaves_ordered_ones_alone(): void
    {
        $leadA = $this->makeLead(['phone' => '1711111111'], Carbon::parse('2026-11-01 10:00:00'));
        $leadB = $this->makeLead(['phone' => '1722222222'], Carbon::parse('2026-11-01 10:00:00'));

        $customerA = $this->customer('1711111111');
        $customerB = $this->customer('1722222222');
        $orderA    = $this->order($customerA, [], Carbon::parse('2026-11-01 10:05:00'));

        // Stamp A by hand, as if an earlier refresh already ran.
        $leadA->update(['ordered_order_id' => $orderA->id, 'ordered_at' => Carbon::parse('2026-11-01 10:05:00')]);

        // A second, later purchase on A's number must not move its stamp.
        $laterOrderA = $this->order($customerA, [], Carbon::parse('2026-11-02 09:00:00'));

        $stamped = CheckoutLead::refreshOrdered([$leadA, $leadB]);

        // Only B could possibly be stamped (A is already ordered); B has no
        // purchase at all, so nothing is stamped this call.
        $this->assertSame(0, $stamped);
        $this->assertSame($orderA->id, $leadA->refresh()->ordered_order_id, 'already-ordered lead keeps its original order');
        $this->assertNotSame($laterOrderA->id, $leadA->ordered_order_id);
        $this->assertNull($leadB->refresh()->ordered_order_id);
    }

    public function test_leads_older_than_ninety_days_are_not_refreshed_by_default(): void
    {
        $old = $this->makeLead(['phone' => '1733333333', 'last_seen_at' => now()->subDays(91)], Carbon::parse('2026-08-01 10:00:00'));
        $customer = $this->customer('1733333333');
        $this->order($customer, [], Carbon::parse('2026-08-01 10:05:00'));

        $stamped = CheckoutLead::refreshOrdered();

        $this->assertSame(0, $stamped);
        $this->assertNull($old->refresh()->ordered_order_id);
    }

    public function test_an_order_before_the_lead_does_not_count(): void
    {
        $customer = $this->customer('1744444444');
        $this->order($customer, [], Carbon::parse('2026-11-01 09:00:00'));
        $lead = $this->makeLead(['phone' => '1744444444'], Carbon::parse('2026-11-01 10:00:00'));

        CheckoutLead::refreshOrdered();

        $this->assertNull($lead->refresh()->ordered_order_id);
        $this->assertSame(1, CheckoutLead::query()->notOrdered()->count());
    }

    public function test_drafts_cancelled_and_rejected_orders_do_not_count(): void
    {
        $customer = $this->customer('1755555555');

        $draft = $this->order($customer, ['active' => Ask::NO], Carbon::parse('2026-11-01 10:05:00'));
        $cancelled = $this->order($customer, ['status' => OrderStatus::CANCELED, 'active' => Ask::YES], Carbon::parse('2026-11-01 10:06:00'));
        $rejected = $this->order($customer, ['status' => OrderStatus::REJECTED, 'active' => Ask::YES], Carbon::parse('2026-11-01 10:07:00'));

        $lead = $this->makeLead(['phone' => '1755555555'], Carbon::parse('2026-11-01 10:00:00'));

        CheckoutLead::refreshOrdered();

        $this->assertNull($lead->refresh()->ordered_order_id);
    }

    public function test_a_paid_till_sale_counts(): void
    {
        $customer = $this->customer('1766666666');
        $till = $this->order($customer, [
            'order_type'     => OrderType::POS,
            'source'         => Source::POS,
            'payment_status' => PaymentStatus::PAID,
            'active'         => Ask::NO,
        ], Carbon::parse('2026-11-01 10:05:00'));

        $lead = $this->makeLead(['phone' => '1766666666'], Carbon::parse('2026-11-01 10:00:00'));

        CheckoutLead::refreshOrdered();

        $this->assertSame($till->id, $lead->refresh()->ordered_order_id);
    }

    public function test_open_and_closed_split_on_not_interested(): void
    {
        $notInterested = $this->makeLead(['phone' => '1777777777', 'status' => CheckoutLead::STATUS_NOT_INTERESTED]);
        $new           = $this->makeLead(['phone' => '1788888888', 'status' => CheckoutLead::STATUS_NEW]);

        $this->assertTrue(CheckoutLead::query()->closed()->whereKey($notInterested->id)->exists());
        $this->assertFalse(CheckoutLead::query()->open()->whereKey($notInterested->id)->exists());

        $this->assertTrue(CheckoutLead::query()->open()->whereKey($new->id)->exists());
        $this->assertFalse(CheckoutLead::query()->closed()->whereKey($new->id)->exists());

        // Ordered + not interested is in neither tab.
        $customer = $this->customer('1777777777');
        $order    = $this->order($customer, [], now()->addMinute());
        $notInterested->update(['ordered_order_id' => $order->id, 'ordered_at' => now()]);

        $this->assertFalse(CheckoutLead::query()->open()->whereKey($notInterested->id)->exists());
        $this->assertFalse(CheckoutLead::query()->closed()->whereKey($notInterested->id)->exists());
    }

    // ------------------------------------------------------------- localPhone()

    public static function validLocalPhoneProvider(): array
    {
        return [
            ['+8801712345678'],
            ['8801712345678'],
            ['01712345678'],
            ['1712345678'],
            [' 017-1234 5678 '],
        ];
    }

    #[DataProvider('validLocalPhoneProvider')]
    public function test_local_phone_normalises_every_shape(string $raw): void
    {
        $this->assertSame('1712345678', CheckoutLead::localPhone($raw));
    }

    public static function invalidLocalPhoneProvider(): array
    {
        return [
            'too short'             => ['0171234567'],
            'second digit too low'  => ['01212345678'],
            'empty string'          => [''],
            'null'                  => [null],
        ];
    }

    #[DataProvider('invalidLocalPhoneProvider')]
    public function test_local_phone_rejects_bad_shapes(?string $raw): void
    {
        $this->assertNull(CheckoutLead::localPhone($raw));
    }
}
