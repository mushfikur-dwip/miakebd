<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Role as EnumRole;
use App\Enums\Source;
use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use App\Models\CheckoutLead;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\MakesShopFixtures;
use Tests\TestCase;

/**
 * The Incomplete Orders admin API (2026-11-23): list abandoned checkouts by
 * tab, count each tab, and let staff set a status/note. See the design
 * doc's "Admin" section; the Vue page that calls this is a later task.
 */
class IncompleteOrdersApiTest extends TestCase
{
    use RefreshDatabase;
    use MakesShopFixtures;

    private int $sequence = 0;
    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeRoles(['incomplete-orders', 'customers']);

        $this->staff = $this->makeUser(EnumRole::POS_OPERATOR, ['incomplete-orders'], ['name' => 'Cashier Nila']);

        Sanctum::actingAs($this->staff);
    }

    /** A lead row, with last_seen_at/created_at pinned so ordering tests are exact. */
    private function lead(array $attributes = [], ?Carbon $lastSeenAt = null): CheckoutLead
    {
        $lastSeenAt ??= now();

        $lead = CheckoutLead::create($attributes + [
            'token'        => Str::random(32),
            'phone'        => '1712345678',
            'country_code' => '+880',
            'step'         => CheckoutLead::STEP_TYPING,
            'status'       => CheckoutLead::STATUS_NEW,
            'items'        => [],
            'last_seen_at' => $lastSeenAt,
        ]);

        CheckoutLead::where('id', $lead->id)->update(['created_at' => $lastSeenAt]);

        return $lead->fresh();
    }

    /** A customer account, phone fully controlled by the test (mirrors CheckoutLeadOrderedTest). */
    private function customer(string $phone, array $more = []): User
    {
        $n = ++$this->sequence;

        return User::create($more + [
            'name'         => 'Customer ' . $n,
            'username'     => 'incomplete-orders-customer-' . $n,
            'email'        => 'incomplete-orders-customer-' . $n . '@example.test',
            'password'     => bcrypt('secret123'),
            'status'       => Status::ACTIVE,
            'phone'        => $phone,
            'country_code' => '+880',
            'is_guest'     => Ask::NO,
        ]);
    }

    /** A qualifying order, created_at pinned (mirrors CheckoutLeadOrderedTest). */
    private function order(User $user, ?Carbon $createdAt = null, array $attributes = []): Order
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

    // ------------------------------------------------------------- who may

    public function test_staff_without_the_permission_get_403(): void
    {
        Sanctum::actingAs($this->makeUser(EnumRole::POS_OPERATOR, []));

        $this->getJson('/api/admin/incomplete-orders')->assertStatus(403);
        $this->getJson('/api/admin/incomplete-orders/summary')->assertStatus(403);
    }

    public function test_a_guest_checkout_token_cannot_reach_the_page(): void
    {
        $guest = $this->makeUser(EnumRole::CUSTOMER, [], ['is_guest' => Ask::YES]);
        Sanctum::actingAs($guest);

        // Same status AdminAccessTest::test_a_guest_checkout_token_cannot_reach_the_admin_api asserts.
        $this->getJson('/api/admin/incomplete-orders')->assertForbidden();
    }

    // ------------------------------------------------------------- listing

    public function test_the_open_tab_lists_unordered_leads_newest_first(): void
    {
        $older = $this->lead(['name' => 'Older Open'], Carbon::parse('2026-11-01 10:00:00'));
        $newer = $this->lead(['name' => 'Newer Open'], Carbon::parse('2026-11-02 10:00:00'));

        $orderedCustomer = $this->customer('1766666666');
        $orderedOrder    = $this->order($orderedCustomer, Carbon::parse('2026-11-01 09:00:00'));
        $ordered         = $this->lead(['name' => 'Already Ordered', 'phone' => '1766666666'], Carbon::parse('2026-11-01 08:00:00'));
        $ordered->forceFill(['ordered_order_id' => $orderedOrder->id, 'ordered_at' => now()])->save();

        $notInterested = $this->lead(['name' => 'Not Interested', 'status' => CheckoutLead::STATUS_NOT_INTERESTED], Carbon::parse('2026-11-03 10:00:00'));

        $response = $this->getJson('/api/admin/incomplete-orders?tab=open')->assertOk();

        $this->assertSame(['Newer Open', 'Older Open'], array_column($response->json('data'), 'name'));
    }

    public function test_ordered_tab_carries_the_order_serial(): void
    {
        $customer = $this->customer('1712345678');
        $order    = $this->order($customer, Carbon::parse('2026-11-01 10:05:00'));
        $this->lead(['phone' => '1712345678'], Carbon::parse('2026-11-01 10:00:00'));

        // No manual refreshOrdered() call: the endpoint must do it itself.
        $response = $this->getJson('/api/admin/incomplete-orders?tab=ordered')->assertOk();

        $rows = $response->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame($order->id, $rows[0]['order']['id']);
        $this->assertSame($order->order_serial_no, $rows[0]['order']['serial']);
        $this->assertSame('online', $rows[0]['order']['type']);
    }

    /** Finding 6 (final review): a matched POS till sale carries type "pos", so the admin badge can link to the POS order view instead. */
    public function test_a_matched_till_sale_carries_type_pos(): void
    {
        $customer = $this->customer('1712345678');
        $till     = $this->order($customer, Carbon::parse('2026-11-01 10:05:00'), [
            'order_type'     => OrderType::POS,
            'source'         => Source::POS,
            'payment_status' => PaymentStatus::PAID,
            'active'         => Ask::NO,
        ]);
        $this->lead(['phone' => '1712345678'], Carbon::parse('2026-11-01 10:00:00'));

        $rows = $this->getJson('/api/admin/incomplete-orders?tab=ordered')->assertOk()->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame($till->id, $rows[0]['order']['id']);
        $this->assertSame('pos', $rows[0]['order']['type']);
    }

    public function test_summary_counts_each_tab(): void
    {
        $this->lead(['name' => 'Open One']);
        $this->lead(['name' => 'Open Two']);
        $this->lead(['name' => 'Closed One', 'status' => CheckoutLead::STATUS_NOT_INTERESTED]);

        $customer = $this->customer('1799999999');
        $this->order($customer, Carbon::parse('2026-11-01 10:05:00'));
        $this->lead(['name' => 'Ordered One', 'phone' => '1799999999'], Carbon::parse('2026-11-01 10:00:00'));

        $response = $this->getJson('/api/admin/incomplete-orders/summary')->assertOk();

        $this->assertSame([
            'open' => 2, 'ordered' => 1, 'closed' => 1, 'all' => 4,
            'sms'  => ['days' => 30, 'sent' => 0, 'opened' => 0, 'ordered' => 0],
        ], $response->json('data'));
    }

    // -------------------------------------------------------- reminder SMS

    /** The row a staff member sees for one lead (the open tab is the default). */
    private function row(CheckoutLead $lead): array
    {
        $rows = $this->getJson('/api/admin/incomplete-orders?tab=all')->assertOk()->json('data');

        return collect($rows)->firstWhere('id', $lead->id);
    }

    public function test_a_lead_never_texted_says_nothing_about_an_sms(): void
    {
        $row = $this->row($this->lead());

        $this->assertArrayHasKey('sms', $row);
        $this->assertNull($row['sms']);
    }

    public function test_a_texted_lead_says_when_and_whether_the_link_was_opened(): void
    {
        $sentAt = Carbon::parse('2026-12-12 15:05:00');
        $lead   = $this->lead(['sms_code' => 'Bcdf2345', 'sms_sent_at' => $sentAt]);

        $row = $this->row($lead);

        $this->assertSame('sent', $row['sms']['state']);
        $this->assertSame($sentAt->toIso8601String(), $row['sms']['at']);
        $this->assertNull($row['sms']['failure']);
        $this->assertNull($row['sms']['opened_at']);

        $openedAt = Carbon::parse('2026-12-12 15:09:00');
        $lead->forceFill(['sms_clicked_at' => $openedAt])->save();

        $row = $this->row($lead);

        $this->assertSame('sent', $row['sms']['state']);
        $this->assertSame($openedAt->toIso8601String(), $row['sms']['opened_at']);
        // The code opens the shopper's basket: it is not staff reading matter.
        $this->assertStringNotContainsString('Bcdf2345', json_encode($row));
    }

    public function test_a_refused_sms_carries_the_reason(): void
    {
        $lead = $this->lead([
            'sms_code'    => 'Bcdf2346',
            'sms_sent_at' => Carbon::parse('2026-12-12 15:05:00'),
            'sms_failure' => '1007: Balance Insufficient',
        ]);

        $row = $this->row($lead);

        $this->assertSame('failed', $row['sms']['state']);
        $this->assertSame('1007: Balance Insufficient', $row['sms']['failure']);
        $this->assertNull($row['sms']['opened_at']);
    }

    /** One line on the page: of the reminders of the last 30 days, how many were opened and how many ordered afterwards. */
    public function test_summary_counts_reminders_sent_opened_and_ordered_afterwards(): void
    {
        $text = function (string $phone, Carbon $seen, array $more = []): CheckoutLead {
            return $this->lead($more + [
                'phone'       => $phone,
                'sms_code'    => 'C' . substr($phone, -7),
                'sms_sent_at' => $seen->copy()->addMinutes(6),
            ], $seen);
        };

        // Texted, link never opened.
        $text('1700000001', now()->subDays(2));
        // Texted, opened, no order.
        $text('1700000002', now()->subDays(3), ['sms_clicked_at' => now()->subDays(3)->addMinutes(9)]);
        // Texted, opened, ordered a day later - the endpoint finds the order itself.
        $text('1700000003', now()->subDays(4), ['sms_clicked_at' => now()->subDays(4)->addMinutes(9)]);
        $this->order($this->customer('1700000003'), now()->subDays(3));
        // An order stamped from BEFORE the text is not "ordered afterwards".
        $early      = $text('1700000004', now()->subDays(5));
        $earlyOrder = $this->order($this->customer('1900000004'), now()->subDays(6));
        $early->forceFill(['ordered_order_id' => $earlyOrder->id, 'ordered_at' => now()->subDays(5)->addMinute()])->save();
        // A refused SMS reached nobody.
        $text('1700000005', now()->subDay(), ['sms_failure' => '1007: Balance Insufficient']);
        // Older than the 30 days the line speaks of.
        $text('1700000006', now()->subDays(31), ['sms_clicked_at' => now()->subDays(31)->addMinutes(9)]);

        $sms = $this->getJson('/api/admin/incomplete-orders/summary')->assertOk()->json('data.sms');

        $this->assertSame(['days' => 30, 'sent' => 4, 'opened' => 2, 'ordered' => 1], $sms);
    }

    public function test_search_matches_name_and_phone_in_either_form(): void
    {
        $this->lead(['name' => 'Rima Akter', 'phone' => '1712345678']);
        $this->lead(['name' => 'Someone Else', 'phone' => '1900000000']);

        foreach (['Rima', '01712', '1712'] as $term) {
            $rows = $this->getJson('/api/admin/incomplete-orders?tab=all&search=' . $term)->assertOk()->json('data');
            $this->assertSame(['Rima Akter'], array_column($rows, 'name'), 'search term: ' . $term);
        }
    }

    public function test_an_empty_basket_lists_fine(): void
    {
        $this->lead(['items' => []]);

        $rows = $this->getJson('/api/admin/incomplete-orders')->assertOk()->json('data');

        $this->assertSame([[]], array_column($rows, 'items'));
    }

    // ------------------------------------------------------------- patching

    public function test_staff_set_status_and_note_and_are_remembered(): void
    {
        $lead = $this->lead(['name' => 'Rima']);

        $response = $this->patchJson('/api/admin/incomplete-orders/' . $lead->id, [
            'status' => CheckoutLead::STATUS_CALL_BACK,
            'note'   => 'Call after 8pm',
        ])->assertOk();

        $lead->refresh();
        $this->assertSame(CheckoutLead::STATUS_CALL_BACK, $lead->status);
        $this->assertSame('Call after 8pm', $lead->note);
        $this->assertSame($this->staff->id, $lead->handled_by);

        $this->assertSame(CheckoutLead::STATUS_CALL_BACK, $response->json('data.status'));
        $this->assertSame('Call after 8pm', $response->json('data.note'));
        $this->assertSame('Cashier Nila', $response->json('data.handled_by_name'));
    }

    public function test_bad_status_is_refused(): void
    {
        $lead = $this->lead();

        $this->patchJson('/api/admin/incomplete-orders/' . $lead->id, ['status' => 9])
            ->assertStatus(422);

        $this->assertSame(CheckoutLead::STATUS_NEW, $lead->fresh()->status);
    }

    public function test_patching_never_touches_the_capture_fields(): void
    {
        $lead = $this->lead(['name' => 'Rima', 'state' => 'Dhaka', 'city' => 'Mirpur', 'address' => 'House 4', 'total' => 1650]);

        $this->patchJson('/api/admin/incomplete-orders/' . $lead->id, ['note' => 'noted'])->assertOk();

        $fresh = $lead->fresh();
        $this->assertSame('Rima', $fresh->name);
        $this->assertSame('Dhaka', $fresh->state);
        $this->assertSame('Mirpur', $fresh->city);
        $this->assertSame('House 4', $fresh->address);
        $this->assertSame('1650.00', $fresh->total);
    }

    public function test_resource_gives_call_and_whatsapp_links(): void
    {
        $lead = $this->lead(['phone' => '1712345678']);

        $row = $this->patchJson('/api/admin/incomplete-orders/' . $lead->id, [])->assertOk()->json('data');

        $this->assertSame('01712345678', $row['phone']);
        $this->assertSame('tel:+8801712345678', $row['dial']);
        $this->assertSame('https://wa.me/8801712345678', $row['whatsapp']);
    }

    /**
     * Finding 7 (final review): a staff note/status on this call list
     * changes nothing a customer can see - FlushPublicResponses must skip
     * it, the same way it already skips attendance.
     */
    public function test_patching_a_lead_does_not_flush_the_public_cache(): void
    {
        $lead    = $this->lead();
        $version = (int) Cache::get(CachePublicResponse::VERSION_KEY, 1);

        $this->patchJson('/api/admin/incomplete-orders/' . $lead->id, ['note' => 'Called, no answer'])->assertOk();

        $this->assertSame($version, (int) Cache::get(CachePublicResponse::VERSION_KEY, 1), 'a staff note changes nothing a customer sees');
    }
}
