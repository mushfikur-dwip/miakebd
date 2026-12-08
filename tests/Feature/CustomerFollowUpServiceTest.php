<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\FollowUpChannel;
use App\Enums\FollowUpGroup;
use App\Enums\FollowUpSort;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Role as EnumRole;
use App\Enums\SmsRecipientStatus;
use App\Enums\Status;
use App\Models\Order;
use App\Models\SmsCampaign;
use App\Models\User;
use App\Services\CustomerFollowUpService;
use App\Support\PhoneDial;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The follow-up page's backend: what counts as a purchase, which of the four
 * groups a customer falls into, and the totals/contact dates each row
 * carries. Online and POS orders signal "really happened" differently
 * (active vs paid), so the purchase rule gets its own tests before the
 * groups built on top of it.
 */
class CustomerFollowUpServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::findOrCreate($name, 'sanctum');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function customer(string $name, string $phone, array $extra = []): User
    {
        $role = $extra['role'] ?? EnumRole::CUSTOMER;
        unset($extra['role']);

        $slug = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $name)) . random_int(1, 999999);

        $user = User::create(array_merge([
            'name'         => $name,
            'username'     => $slug,
            'email'        => $slug . '@example.com',
            'password'     => bcrypt('secret123'),
            'phone'        => $phone,
            'country_code' => '+880',
            'is_guest'     => Ask::NO,
            'status'       => Status::ACTIVE,
        ], $extra));

        $user->assignRole($role);

        return $user;
    }

    /** A delivered, paid online order by default - override whatever should make it not a purchase. */
    private function order(User $user, string $when, array $extra = []): Order
    {
        return Order::create(array_merge([
            'user_id'         => $user->id,
            'order_type'      => OrderType::DELIVERY,
            'subtotal'        => 500,
            'total'           => 500,
            'discount'        => 0,
            'tax'             => 0,
            'shipping_charge' => 0,
            'status'          => OrderStatus::DELIVERED,
            'payment_status'  => PaymentStatus::PAID,
            'active'          => Ask::YES,
            'payment_method'  => 2,
            'source'          => 5,
            'order_datetime'  => Carbon::parse($when),
        ], $extra));
    }

    /**
     * A SENT campaign recipient row for $user. The row is created when the
     * campaign freezes its list ($queuedAt) and updated when the batch
     * actually texts it ($sentAt) - a campaign can sit as a draft for days.
     */
    private function smsSentFor(User $user, string $sentAt, ?string $queuedAt = null): void
    {
        $campaign = SmsCampaign::create(['message' => 'Hi']);

        DB::table('sms_campaign_recipients')->insert([
            'sms_campaign_id' => $campaign->id,
            'user_id'         => $user->id,
            'name'            => $user->name,
            'country_code'    => $user->country_code,
            'phone'           => $user->phone,
            'status'          => SmsRecipientStatus::SENT,
            'created_at'      => Carbon::parse($queuedAt ?? $sentAt),
            'updated_at'      => Carbon::parse($sentAt),
        ]);
    }

    public function test_a_paid_pos_sale_and_an_active_online_order_are_purchases(): void
    {
        $customer = $this->customer('Buyer', '01711111111');

        $this->order($customer, '-1 day', [
            'order_type' => OrderType::POS, 'payment_status' => PaymentStatus::PAID,
            'status' => OrderStatus::DELIVERED, 'active' => Ask::NO,
        ]);
        $this->order($customer, '-1 day', [
            'order_type' => OrderType::DELIVERY, 'active' => Ask::YES,
            'payment_status' => PaymentStatus::UNPAID, 'status' => OrderStatus::PENDING,
        ]);

        $this->assertSame(2, Order::purchase()->count());
    }

    public function test_cancelled_rejected_and_abandoned_orders_are_not_purchases(): void
    {
        $customer = $this->customer('Window Shopper', '01722222222');

        $this->order($customer, '-5 days', [
            'order_type' => OrderType::DELIVERY, 'active' => Ask::YES, 'status' => OrderStatus::CANCELED,
        ]);
        $this->order($customer, '-5 days', [
            'order_type' => OrderType::POS, 'payment_status' => PaymentStatus::PAID, 'status' => OrderStatus::REJECTED,
        ]);
        $this->order($customer, '-5 days', [
            'order_type' => OrderType::DELIVERY, 'active' => Ask::NO, 'status' => OrderStatus::PENDING,
        ]);

        $this->assertSame(0, Order::purchase()->count());

        $summary = app(CustomerFollowUpService::class)->summary();

        $this->assertSame(1, $summary['never_bought']);
        $this->assertSame(0, $summary[FollowUpGroup::LAPSED_30]);
    }

    /**
     * The owner (2026-10-29): one number in one list only. The 7-day list is
     * people whose last purchase was 7-14 days ago, the 14-day list 14-30
     * days ago, the 30-day list older than that - buckets, not nested lists.
     */
    public function test_each_person_is_in_exactly_one_lapsed_bucket(): void
    {
        Carbon::setTestNow('2026-10-29 15:00:00');

        $a = $this->customer('A', '01711100001');
        $b = $this->customer('B', '01711100002');
        $c = $this->customer('C', '01711100003');
        $d = $this->customer('D', '01711100004');
        $e = $this->customer('E', '01711100005');
        $f = $this->customer('F', '01711100006');

        $this->order($a, '-3 days');
        $this->order($b, '-10 days');
        $this->order($c, '-20 days');
        $this->order($d, '-45 days');
        // The 14-day boundary works like the 7-day one: midnight 14 days back.
        $this->order($e, '2026-10-15 10:00:00'); // 14 days ago, after midnight -> still the 7-14 bucket
        $this->order($f, '2026-10-14 23:00:00'); // before that midnight -> the 14-30 bucket

        $service = app(CustomerFollowUpService::class);

        $this->assertSame(
            [$e->id, $b->id],
            $service->query(FollowUpGroup::LAPSED_7)->pluck('id')->all()
        );
        $this->assertSame(
            [$c->id, $f->id],
            $service->query(FollowUpGroup::LAPSED_14)->pluck('id')->all()
        );
        $this->assertSame(
            [$d->id],
            $service->query(FollowUpGroup::LAPSED_30)->pluck('id')->all()
        );

        $summary = $service->summary();
        $this->assertSame(2, $summary[FollowUpGroup::LAPSED_7]);
        $this->assertSame(2, $summary[FollowUpGroup::LAPSED_14]);
        $this->assertSame(1, $summary[FollowUpGroup::LAPSED_30]);
    }

    public function test_lists_can_be_sorted_by_spent_or_by_purchases(): void
    {
        $p1 = $this->customer('P1', '01711100011');
        $p2 = $this->customer('P2', '01711100012');
        $p3 = $this->customer('P3', '01711100013');

        $this->order($p1, '-40 days', ['total' => 100]);
        $this->order($p2, '-50 days', ['total' => 900]);
        $this->order($p3, '-60 days', ['total' => 100]);
        $this->order($p3, '-61 days', ['total' => 200]);
        $this->order($p3, '-62 days', ['total' => 200]);

        $service = app(CustomerFollowUpService::class);

        // Default: longest gap first.
        $this->assertSame(
            [$p3->id, $p2->id, $p1->id],
            $service->query(FollowUpGroup::LAPSED_30)->pluck('id')->all()
        );
        $this->assertSame(
            [$p2->id, $p3->id, $p1->id],
            $service->query(FollowUpGroup::LAPSED_30, null, FollowUpSort::SPENT)->pluck('id')->all()
        );
        // P1 and P2 tie on one purchase each; the id tie-breaker keeps them stable.
        $this->assertSame(
            [$p3->id, $p1->id, $p2->id],
            $service->query(FollowUpGroup::LAPSED_30, null, FollowUpSort::PURCHASES)->pluck('id')->all()
        );
        $this->assertSame(
            [$p3->id, $p2->id, $p1->id],
            $service->query(FollowUpGroup::LAPSED_30, null, FollowUpSort::GAP)->pluck('id')->all()
        );
    }

    public function test_the_cutoff_is_midnight_n_days_back(): void
    {
        Carbon::setTestNow('2026-10-24 15:00:00');

        $e = $this->customer('E', '01711100005');
        $f = $this->customer('F', '01711100006');

        $this->order($e, '2026-10-17 10:00:00');
        $this->order($f, '2026-10-16 23:00:00');

        $ids = app(CustomerFollowUpService::class)->query(FollowUpGroup::LAPSED_7)->pluck('id')->all();

        $this->assertNotContains($e->id, $ids, 'a purchase after the midnight cut-off was treated as lapsed');
        $this->assertContains($f->id, $ids, 'a purchase before the midnight cut-off was not treated as lapsed');
    }

    public function test_days_since_counts_whole_days_from_midnight(): void
    {
        Carbon::setTestNow('2026-10-24 15:00:00');

        $this->assertSame(7, CustomerFollowUpService::daysSince('2026-10-17 23:59:00'));
        $this->assertSame(0, CustomerFollowUpService::daysSince('2026-10-24 01:00:00'));
        $this->assertNull(CustomerFollowUpService::daysSince(null));
    }

    public function test_regular_means_two_purchases_in_thirty_days(): void
    {
        $g = $this->customer('G', '01711100007');
        $h = $this->customer('H', '01711100008');
        $i = $this->customer('I', '01711100009');

        $this->order($g, '-5 days');
        $this->order($g, '-20 days');
        $this->order($h, '-2 days');
        $this->order($i, '-31 days');
        $this->order($i, '-40 days');

        $rows = app(CustomerFollowUpService::class)->query(FollowUpGroup::REGULAR)->get();

        $this->assertSame([$g->id], $rows->pluck('id')->all());
        $this->assertEquals(2, (int) $rows->first()->recent_count);
        $this->assertEquals(2, (int) $rows->first()->purchase_count);
    }

    public function test_walking_customer_staff_and_inactive_customers_are_left_out(): void
    {
        $walking = $this->customer('Walking Customer', '01700000000', ['username' => 'default-customer']);
        $this->order($walking, '-40 days');

        $manager = $this->customer('Store Manager', '01711111112', ['role' => EnumRole::MANAGER]);
        $this->order($manager, '-40 days');

        $inactive = $this->customer('Blocked Customer', '01711111113', ['status' => Status::INACTIVE]);
        $this->order($inactive, '-40 days');

        $service = app(CustomerFollowUpService::class);

        $this->assertCount(0, $service->query(FollowUpGroup::LAPSED_30)->get());

        foreach ($service->summary() as $group => $count) {
            $this->assertSame(0, $count, "{$group} was not empty");
        }
    }

    public function test_rows_carry_totals_last_purchase_and_last_sms(): void
    {
        $j = $this->customer('J', '01711100010');

        $this->order($j, '-40 days', [
            'order_type' => OrderType::POS, 'payment_status' => PaymentStatus::PAID, 'total' => 500,
        ]);
        $this->order($j, '-35 days', [
            'order_type' => OrderType::DELIVERY, 'active' => Ask::YES, 'total' => 1095,
        ]);

        // Queued ten days ago, sent three days ago: "last SMS" is when the
        // customer's phone got it, not when the owner drafted the campaign.
        $this->smsSentFor($j, '-3 days', '-10 days');

        $service = app(CustomerFollowUpService::class);
        $rows    = $service->query(FollowUpGroup::LAPSED_30)->get();
        $service->withLastContact($rows);

        $this->assertCount(1, $rows);
        $row = $rows->first();

        $this->assertEquals(2, (int) $row->purchase_count);
        $this->assertEquals(1595.0, (float) $row->purchase_total);
        $this->assertSame(
            Carbon::parse('-35 days')->format('Y-m-d'),
            Carbon::parse($row->last_purchase_at)->format('Y-m-d')
        );
        $this->assertSame(
            Carbon::parse('-3 days')->format('Y-m-d'),
            Carbon::parse($row->last_sms_at)->format('Y-m-d')
        );
    }

    /**
     * POS sales share a timestamp often enough (same second, or a day of
     * back-dated imports) that "last purchase" alone leaves ties, and a tie
     * the database may order differently per page repeats or drops a row
     * between page 1 and page 2. users.id is the last key everywhere.
     */
    public function test_every_group_breaks_sort_ties_by_id(): void
    {
        $service = app(CustomerFollowUpService::class);

        foreach (FollowUpGroup::ALL as $group) {
            $orders = $service->query($group)->getQuery()->orders;

            $this->assertSame('users.id', end($orders)['column'] ?? null, "{$group} has no final id tie-breaker");
            $this->assertSame('asc', end($orders)['direction'] ?? null);
        }
    }

    public function test_search_matches_name_or_phone(): void
    {
        $rina = $this->customer('Rina', '01911111111');
        $mina = $this->customer('Mina', '01811111111');

        $this->order($rina, '-35 days');
        $this->order($mina, '-35 days');

        $service = app(CustomerFollowUpService::class);

        $this->assertSame(
            [$rina->id],
            $service->query(FollowUpGroup::LAPSED_30, 'rin')->pluck('id')->all()
        );
        $this->assertSame(
            [$mina->id],
            $service->query(FollowUpGroup::LAPSED_30, '01811')->pluck('id')->all()
        );
    }

    /*
     * Guest checkout makes a new user row for every order it takes
     * (GuestController: reusing a row keyed on the phone would hand that
     * account to anyone who types the number), so one shopper can own several
     * rows with the same phone until they claim the account by OTP. The page
     * is about people: a purchase on any of their rows counts, and they are
     * listed once, on their newest row.
     */

    public function test_two_rows_with_one_phone_are_one_person(): void
    {
        $old = $this->customer('Old Guest Row', '01711100020', ['is_guest' => Ask::YES]);
        $new = $this->customer('New Guest Row', '01711100020', ['is_guest' => Ask::YES]);

        $this->order($old, '-40 days');
        $this->order($new, '-2 days');

        $service = app(CustomerFollowUpService::class);

        foreach ([FollowUpGroup::LAPSED_7, FollowUpGroup::LAPSED_14, FollowUpGroup::LAPSED_30] as $group) {
            $ids = $service->query($group)->pluck('id')->all();

            $this->assertNotContains($old->id, $ids, "{$group} listed someone who bought two days ago, via their older row");
            $this->assertNotContains($new->id, $ids, "{$group} listed someone who bought two days ago");
        }

        $first  = $this->customer('First Row', '01711100021', ['is_guest' => Ask::YES]);
        $second = $this->customer('Second Row', '01711100021', ['is_guest' => Ask::YES]);

        $this->order($first, '-10 days', ['total' => 300]);
        $this->order($second, '-2 days', ['total' => 700]);

        $rows = $service->query(FollowUpGroup::REGULAR)->get();

        $this->assertSame([$second->id], $rows->pluck('id')->all(), 'two buys on two rows of one phone make one regular');
        $this->assertEquals(2, (int) $rows->first()->purchase_count);
        $this->assertEquals(2, (int) $rows->first()->recent_count);
        $this->assertEquals(1000.0, (float) $rows->first()->purchase_total);
    }

    public function test_a_person_lapsed_on_every_row_is_listed_once(): void
    {
        $a = $this->customer('Row A', '01711100022', ['is_guest' => Ask::YES]);
        $b = $this->customer('Row B', '01711100022', ['is_guest' => Ask::YES]);

        $this->order($a, '-40 days');
        $this->order($b, '-35 days');

        $service = app(CustomerFollowUpService::class);
        $rows    = $service->query(FollowUpGroup::LAPSED_30)->get();

        $this->assertSame([$b->id], $rows->pluck('id')->all(), 'one person, one row: the newest');
        $this->assertSame(
            Carbon::parse('-35 days')->format('Y-m-d'),
            Carbon::parse($rows->first()->last_purchase_at)->format('Y-m-d')
        );
        $this->assertEquals(2, (int) $rows->first()->purchase_count);
        $this->assertSame(1, $service->summary()[FollowUpGroup::LAPSED_30]);
        $this->assertSame([$b->id], $service->customerIds(FollowUpGroup::LAPSED_30)->pluck('id')->all());
    }

    public function test_customers_without_a_phone_are_their_own_person(): void
    {
        $empty = $this->customer('Empty Phone', '');
        $null  = $this->customer('Null Phone', '', ['phone' => null]);

        $this->order($empty, '-40 days');
        $this->order($null, '-35 days');

        $service = app(CustomerFollowUpService::class);

        $this->assertSame(
            [$empty->id, $null->id],
            $service->query(FollowUpGroup::LAPSED_30)->pluck('id')->all(),
            'no phone is not a shared phone'
        );
        $this->assertSame(2, $service->summary()[FollowUpGroup::LAPSED_30]);
    }

    public function test_last_note_and_last_sms_span_the_persons_rows(): void
    {
        $staff = $this->customer('Store Manager', '01711119999', ['role' => EnumRole::MANAGER]);

        $a = $this->customer('Row A', '01711100023', ['is_guest' => Ask::YES]);
        $b = $this->customer('Row B', '01711100023', ['is_guest' => Ask::YES]);

        $this->order($a, '-40 days');
        $this->order($b, '-35 days');

        $service = app(CustomerFollowUpService::class);

        // Left on the older row before the newer one existed on the page -
        // and an "all customers" campaign keeps the lowest id per phone.
        $older = $service->addNote($a, $staff, FollowUpChannel::CALL, 'called, number was busy');
        $this->smsSentFor($a, '-3 days');

        $rows = $service->query(FollowUpGroup::LAPSED_30)->get();
        $service->withLastContact($rows);

        $this->assertSame([$b->id], $rows->pluck('id')->all());
        $this->assertNotNull($rows->first()->last_note, "the older row's note was not shown on the person's row");
        $this->assertSame('called, number was busy', $rows->first()->last_note->note);
        $this->assertNotNull($rows->first()->last_sms_at, "the older row's SMS was not shown on the person's row");
        $this->assertSame(
            Carbon::parse('-3 days')->format('Y-m-d'),
            Carbon::parse($rows->first()->last_sms_at)->format('Y-m-d')
        );

        $newer = $service->addNote($b, $staff, FollowUpChannel::WHATSAPP, 'will order on Friday');

        $this->assertSame([$newer->id, $older->id], $service->notes($b)->pluck('id')->all(), 'the history covers every row of the person');
        $this->assertSame([$newer->id, $older->id], $service->notes($a)->pluck('id')->all());
    }

    public function test_never_bought_counts_people_not_rows(): void
    {
        // One person, two rows, no purchase on either: one never-bought.
        $this->customer('Browser One', '01711100024', ['is_guest' => Ask::YES]);
        $this->customer('Browser Two', '01711100024', ['is_guest' => Ask::YES]);

        // Bought on the older row only: has bought, so not never-bought.
        $buyer = $this->customer('Buyer Old Row', '01711100025', ['is_guest' => Ask::YES]);
        $this->customer('Buyer New Row', '01711100025', ['is_guest' => Ask::YES]);
        $this->order($buyer, '-40 days');

        // No phone: a person on their own.
        $this->customer('No Phone', '', ['phone' => null]);

        $summary = app(CustomerFollowUpService::class)->summary();

        $this->assertSame(2, $summary['never_bought']);
        $this->assertSame(1, $summary[FollowUpGroup::LAPSED_30]);
    }

    public function test_dial_strips_everything_but_digits_and_the_leading_zero(): void
    {
        $this->assertSame('8801709786330', PhoneDial::digits('+880', '017-09 786330'));
        $this->assertSame('01709786330', PhoneDial::digits(null, '01709786330'));
        $this->assertSame('', PhoneDial::digits('+880', null));
    }
}
