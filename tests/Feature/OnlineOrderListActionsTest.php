<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\AddressType;
use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Role as EnumRole;
use App\Enums\Source;
use App\Enums\Status;
use App\Events\SendLowStockTelegram;
use App\Events\SendOnlineOrderTelegram;
use App\Events\SendOrderMail;
use App\Events\SendOrderPush;
use App\Events\SendOrderSms;
use App\Models\Order;
use App\Models\OrderAddress;
use App\Models\PaymentGateway;
use App\Models\SteadfastFraudCheck;
use App\Models\SteadfastParcel;
use App\Models\User;
use App\Services\SteadfastCourier;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Online Orders list (2026-11-17): Accept / Reject / Cancel from the list,
 * each parcel's current Steadfast status, and the customer's Steadfast
 * courier record (fraud check) under their name.
 */
class OnlineOrderListActionsTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        Permission::findOrCreate('online-orders', 'sanctum');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->staff = User::create([
            'name' => 'Staff', 'username' => 'staff' . uniqid(), 'email' => 'staff' . uniqid() . '@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        $this->staff->assignRole(EnumRole::MANAGER);
        $this->staff->givePermissionTo(['online-orders']);
        Sanctum::actingAs($this->staff);

        PaymentGateway::create(['name' => 'Cash On Delivery', 'slug' => 'cashondelivery', 'status' => Activity::ENABLE]);

        Event::fake([SendOrderSms::class, SendOrderMail::class, SendOrderPush::class,
            SendOnlineOrderTelegram::class, SendLowStockTelegram::class]);

        Http::preventStrayRequests();
    }

    private function switchOn(): void
    {
        Settings::group('steadfast')->set([
            'steadfast_status'     => Ask::YES,
            'steadfast_api_key'    => SteadfastCourier::seal('KEY-123'),
            'steadfast_secret_key' => SteadfastCourier::seal('SECRET-456'),
        ]);
    }

    private function order(array $attributes = [], string $phone = '1711111111'): Order
    {
        $customer = User::create([
            'name' => 'Rima Akter', 'username' => 'rima' . uniqid(), 'phone' => $phone, 'country_code' => '+880',
            'is_guest' => Ask::YES, 'status' => Status::ACTIVE, 'password' => bcrypt('x'),
        ]);

        $order = Order::create($attributes + [
            'user_id' => $customer->id, 'order_type' => OrderType::DELIVERY, 'subtotal' => 1000, 'total' => 1120,
            'discount' => 0, 'tax' => 0, 'shipping_charge' => 120, 'status' => OrderStatus::PENDING,
            'payment_status' => PaymentStatus::UNPAID, 'source' => Source::WEB, 'payment_method' => 1, 'active' => Ask::YES,
            'order_datetime' => now(),
        ]);
        $order->update(['order_serial_no' => '171126' . $order->id]);

        if ((int) $order->order_type === OrderType::DELIVERY) {
            OrderAddress::create([
                'order_id' => $order->id, 'user_id' => $customer->id, 'address_type' => AddressType::SHIPPING,
                'full_name' => 'Rima Akter', 'phone' => $phone, 'country_code' => '+880',
                'address' => 'House 12, Road 3', 'city' => 'Rangpur Sadar', 'state' => 'Rangpur',
            ]);
        }

        return $order->fresh();
    }

    private function booked(Order $order, array $attributes = []): SteadfastParcel
    {
        return SteadfastParcel::create($attributes + [
            'order_id' => $order->id, 'status' => SteadfastParcel::BOOKED, 'consignment_id' => '1424107',
            'tracking_code' => '15BAEB8A', 'cod_amount' => 1120, 'attempts' => 1, 'sent_at' => now()->subHours(3),
            'delivery_status' => 'in_review',
        ]);
    }

    private function list()
    {
        return $this->getJson('/api/admin/online-order?paginate=1&page=1&per_page=10&order_column=id&order_by=desc');
    }

    /** @return array<int, array> list rows by order id */
    private function rowsById($response): array
    {
        return collect($response->json('data'))->keyBy('id')->all();
    }

    /** @return list<string> the URLs asked of Steadfast */
    private function urlsAsked(): array
    {
        return Http::recorded()->map(fn($pair) => $pair[0]->url())->values()->all();
    }

    private function changeStatus(Order $order, int $status, ?string $reason = null)
    {
        return $this->postJson('/api/admin/online-order/change-status/' . $order->id, array_filter(['status' => $status, 'reason' => $reason]));
    }

    // ---- the list -------------------------------------------------------

    public function test_the_list_carries_each_rows_parcel_and_courier_record_without_asking_steadfast(): void
    {
        $this->switchOn();
        Http::fake();
        $pending = $this->order();
        SteadfastFraudCheck::create(['phone' => '01711111111', 'total' => 24, 'delivered' => 9, 'cancelled' => 15,
            'success_ratio' => 37.5, 'reports' => 1, 'checked_at' => now()->subHour()]);
        $onHold = $this->order(['status' => OrderStatus::CONFIRMED], '1822222222');
        $this->booked($onHold, ['delivery_status' => 'hold']);
        $pickUp = $this->order(['order_type' => OrderType::PICK_UP], '1933333333');

        DB::enableQueryLog();
        $rows = $this->rowsById($this->list()->assertOk());
        $queries = collect(DB::getQueryLog())->pluck('query');

        $this->assertSame(9, $rows[$pending->id]['courier']['fraud']['delivered']);
        $this->assertSame(15, $rows[$pending->id]['courier']['fraud']['cancelled']);
        $this->assertSame(1, $rows[$pending->id]['courier']['fraud']['reports']);
        $this->assertTrue($rows[$pending->id]['courier']['can_check']);
        $this->assertSame('none', $rows[$pending->id]['courier']['parcel']['status']);

        $this->assertSame('hold', $rows[$onHold->id]['courier']['parcel']['delivery_status']);
        $this->assertSame('1424107', $rows[$onHold->id]['courier']['parcel']['consignment_id']);
        $this->assertTrue($rows[$onHold->id]['courier']['parcel']['can_refresh']);
        $this->assertNull($rows[$onHold->id]['courier']['fraud'], 'never checked: the screen offers Check');

        $this->assertNull($rows[$pickUp->id]['courier'], 'a pick-up order meets no rider');

        // The page's parcels and courier records: one query each, not one a row.
        $this->assertSame(1, $queries->filter(fn($sql) => str_contains($sql, 'steadfast_parcels'))->count());
        $this->assertSame(1, $queries->filter(fn($sql) => str_contains($sql, 'steadfast_fraud_checks'))->count());
        Http::assertNothingSent();
    }

    public function test_the_list_says_nothing_about_steadfast_while_it_is_switched_off(): void
    {
        Http::fake();
        $order = $this->order();
        SteadfastFraudCheck::create(['phone' => '01711111111', 'total' => 2, 'delivered' => 2, 'cancelled' => 0,
            'success_ratio' => 100, 'reports' => 0, 'checked_at' => now()]);

        $rows = $this->rowsById($this->list()->assertOk());

        $this->assertArrayHasKey('courier', $rows[$order->id]);
        $this->assertNull($rows[$order->id]['courier']);
        Http::assertNothingSent();
    }

    public function test_the_list_opens_even_when_the_courier_lookup_fails(): void
    {
        $this->switchOn();
        Http::fake();
        $order = $this->order();
        // As on a server where the migration has not run yet.
        \Illuminate\Support\Facades\Schema::drop('steadfast_fraud_checks');

        $rows = $this->rowsById($this->list()->assertOk());

        $this->assertNull($rows[$order->id]['courier']);
    }

    public function test_only_the_list_carries_the_courier_block(): void
    {
        $this->switchOn();
        $order = $this->order();

        $this->getJson('/api/admin/online-order/show/' . $order->id)->assertOk()->assertJsonMissingPath('data.courier');
    }

    // ---- fraud check ----------------------------------------------------

    public function test_a_fraud_check_asks_steadfasts_score_api_once_a_day_and_reads_keys_in_any_case(): void
    {
        $this->switchOn();
        Http::fake(['portal.packzy.com/api/v1/fraud_check/score/*' => Http::response([
            'Delivered_Count' => 9, 'Cancelled_Count' => 16, 'Delivery_Ratio' => 36, 'Volume_Band' => 'high', 'Total_Reports' => 2,
        ])]);
        $order = $this->order();

        $this->getJson('/api/admin/online-order/fraud-check/' . $order->id)->assertOk()
            ->assertJsonPath('data.fraud.total', 25)
            ->assertJsonPath('data.fraud.delivered', 9)
            ->assertJsonPath('data.fraud.cancelled', 16)
            ->assertJsonPath('data.fraud.success_ratio', 36)
            ->assertJsonPath('data.fraud.reports', 2)
            ->assertJsonPath('data.fraud.volume_band', 'high')
            ->assertJsonPath('data.can_check', true);

        // Only the score API: the older /fraud_check/{phone} said "no
        // parcels" for every customer on the live shop.
        $this->assertSame(['https://portal.packzy.com/api/v1/fraud_check/score/01711111111'], $this->urlsAsked());
        $sent = Http::recorded()->first()[0];
        $this->assertSame('KEY-123', $sent->header('Api-Key')[0]);
        $this->assertSame('SECRET-456', $sent->header('Secret-Key')[0]);
        $this->assertDatabaseHas('steadfast_fraud_checks', ['phone' => '01711111111', 'delivered' => 9, 'cancelled' => 16, 'volume_band' => 'high']);

        // Within the day the stored answer is reused...
        $this->getJson('/api/admin/online-order/fraud-check/' . $order->id)->assertOk()->assertJsonPath('data.fraud.delivered', 9);
        Http::assertSentCount(1);

        // ...unless staff ask again.
        $this->getJson('/api/admin/online-order/fraud-check/' . $order->id . '?fresh=1')->assertOk();
        Http::assertSentCount(2);
    }

    public function test_an_answer_older_than_a_day_is_asked_again(): void
    {
        $this->switchOn();
        Http::fake(['portal.packzy.com/api/v1/fraud_check/score/*' => Http::response(['total_delivered' => 3, 'total_cancelled' => 0, 'volume_band' => 'low'])]);
        $order = $this->order();
        SteadfastFraudCheck::create(['phone' => '01711111111', 'total' => 1, 'delivered' => 0, 'cancelled' => 1,
            'success_ratio' => 0, 'reports' => 0, 'checked_at' => now()->subHours(25)]);

        $this->getJson('/api/admin/online-order/fraud-check/' . $order->id)->assertOk()
            ->assertJsonPath('data.fraud.delivered', 3)
            ->assertJsonPath('data.fraud.success_ratio', 100);
        Http::assertSentCount(1);
    }

    public function test_a_ratio_only_answer_inside_data_is_read(): void
    {
        $this->switchOn();
        Http::fake(['portal.packzy.com/api/v1/fraud_check/score/*' => Http::response(['status' => 200, 'data' => [
            'phone' => '01711111111', 'delivery_ratio' => 92, 'cancellation_ratio' => 8, 'volume_band' => 'medium',
            'total_reports' => 0, 'fraud_categories' => [], 'score' => null, 'level' => null, 'scoring_disabled' => true,
        ]])]);
        $order = $this->order();

        $this->getJson('/api/admin/online-order/fraud-check/' . $order->id)->assertOk()
            ->assertJsonPath('data.fraud.total', null)
            ->assertJsonPath('data.fraud.delivered', null)
            ->assertJsonPath('data.fraud.success_ratio', 92)
            ->assertJsonPath('data.fraud.volume_band', 'medium')
            ->assertJsonPath('data.fraud.reports', 0);
    }

    public function test_parcels_not_finished_yet_are_not_a_clean_record(): void
    {
        $this->switchOn();
        // Steadfast: null ratios when nothing has finished - "don't show null
        // as a clean record". The band says the number HAS parcels.
        Http::fake(['portal.packzy.com/api/v1/fraud_check/score/*' => Http::response([
            'delivery_ratio' => null, 'cancellation_ratio' => null, 'volume_band' => 'low', 'total_reports' => 0,
        ])]);
        $order = $this->order();

        $this->getJson('/api/admin/online-order/fraud-check/' . $order->id)->assertOk()
            ->assertJsonPath('data.fraud.success_ratio', null)
            ->assertJsonPath('data.fraud.volume_band', 'low');
    }

    public function test_a_number_steadfast_never_carried_reads_as_none(): void
    {
        $this->switchOn();
        Http::fake(['portal.packzy.com/api/v1/fraud_check/score/*' => Http::response([
            'delivered_count' => 0, 'cancelled_count' => 0, 'delivery_ratio' => null, 'frauds' => [],
        ])]);
        $order = $this->order();

        $this->getJson('/api/admin/online-order/fraud-check/' . $order->id)->assertOk()
            ->assertJsonPath('data.fraud.total', 0)
            ->assertJsonPath('data.fraud.success_ratio', null)
            ->assertJsonPath('data.fraud.volume_band', 'none')
            ->assertJsonPath('data.fraud.reports', 0);
    }

    public function test_an_answer_that_is_not_a_record_is_refused_not_stored(): void
    {
        $this->switchOn();
        Http::fake(['portal.packzy.com/api/v1/fraud_check/score/*' => Http::response(['status' => 400, 'message' => 'Invalid phone'])]);
        $order = $this->order();

        $this->getJson('/api/admin/online-order/fraud-check/' . $order->id)->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.steadfast_fraud_unreadable'));
        $this->assertDatabaseCount('steadfast_fraud_checks', 0);
    }

    public function test_a_refused_check_says_why_in_plain_words_and_stores_nothing(): void
    {
        $this->switchOn();
        Http::fake(['portal.packzy.com/api/v1/fraud_check/score/*' => Http::sequence()
            ->push(['message' => 'Too many requests'], 429)
            ->push(['message' => 'Unauthenticated'], 401)
            ->push(['message' => 'Server error'], 500)]);
        $order = $this->order();

        $this->getJson('/api/admin/online-order/fraud-check/' . $order->id)->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.steadfast_fraud_throttled'));
        $this->getJson('/api/admin/online-order/fraud-check/' . $order->id)->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.steadfast_fraud_denied', ['code' => 401]));
        $this->getJson('/api/admin/online-order/fraud-check/' . $order->id)->assertStatus(422)
            ->assertJsonPath('message', 'Server error');
        $this->assertDatabaseCount('steadfast_fraud_checks', 0);
    }

    public function test_steadfast_being_down_during_a_check_is_a_plain_message(): void
    {
        $this->switchOn();
        Http::fake(fn() => throw new \Illuminate\Http\Client\ConnectionException('timed out'));
        $order = $this->order();

        $this->getJson('/api/admin/online-order/fraud-check/' . $order->id)->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.steadfast_unreachable'));
    }

    public function test_the_fraud_check_asks_nothing_while_steadfast_is_off(): void
    {
        Http::fake();
        $order = $this->order();

        $this->getJson('/api/admin/online-order/fraud-check/' . $order->id)->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.steadfast_off'));
        Http::assertNothingSent();
    }

    public function test_the_fraud_check_needs_a_delivery_order_and_a_mobile_number(): void
    {
        // Switched on first: the settings package keeps what it read for the
        // rest of the process, so a test cannot switch it on halfway.
        $this->switchOn();
        Http::fake();
        $landline = $this->order([], '25500000');
        $this->getJson('/api/admin/online-order/fraud-check/' . $landline->id)->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.steadfast_bad_phone'));

        $pickUp = $this->order(['order_type' => OrderType::PICK_UP], '1944444444');
        $this->getJson('/api/admin/online-order/fraud-check/' . $pickUp->id)->assertStatus(422);

        Http::assertNothingSent();
    }

    // ---- parcel status --------------------------------------------------

    public function test_booking_keeps_steadfasts_first_word_on_the_parcel(): void
    {
        $this->switchOn();
        Http::fake([
            'portal.packzy.com/api/v1/create_order' => Http::response(['status' => 200, 'consignment' => [
                'consignment_id' => 1424107, 'tracking_code' => '15BAEB8A', 'status' => 'in_review',
            ]]),
        ]);
        $order = $this->order();

        $this->changeStatus($order, OrderStatus::CONFIRMED)->assertOk()
            ->assertJsonPath('data.steadfast.delivery_status', 'in_review');

        $parcel = SteadfastParcel::where('order_id', $order->id)->first();
        $this->assertSame('in_review', $parcel->delivery_status);
        $this->assertNotNull($parcel->status_checked_at);
    }

    public function test_the_refresh_button_reads_where_the_parcel_is_now(): void
    {
        $this->switchOn();
        Http::fake(['portal.packzy.com/api/v1/status_by_cid/1424107' => Http::response([
            'status' => 200, 'delivery_status' => 'Delivered_Approval_Pending',
        ])]);
        $order = $this->order(['status' => OrderStatus::ON_THE_WAY]);
        $this->booked($order, ['status_checked_at' => now()->subMinutes(2)]);

        $this->postJson('/api/admin/online-order/steadfast-status/' . $order->id)->assertOk()
            ->assertJsonPath('data.parcel.delivery_status', 'delivered_approval_pending')
            ->assertJsonPath('data.parcel.can_refresh', true);

        $this->assertSame(['https://portal.packzy.com/api/v1/status_by_cid/1424107'], $this->urlsAsked());
    }

    public function test_a_status_steadfast_cannot_give_keeps_the_last_one(): void
    {
        $this->switchOn();
        Http::fake(['portal.packzy.com/api/v1/status_by_cid/*' => Http::response(['message' => 'Server error'], 500)]);
        $order = $this->order(['status' => OrderStatus::CONFIRMED]);
        $parcel = $this->booked($order, ['delivery_status' => 'hold', 'status_checked_at' => now()->subHours(2)]);

        $this->postJson('/api/admin/online-order/steadfast-status/' . $order->id)->assertOk()
            ->assertJsonPath('data.parcel.delivery_status', 'hold');

        $parcel->refresh();
        $this->assertSame('hold', $parcel->delivery_status);
        $this->assertTrue($parcel->status_checked_at->gt(now()->subMinute()));
    }

    public function test_the_refresh_button_refuses_an_order_with_no_parcel(): void
    {
        $this->switchOn();
        Http::fake();
        $order = $this->order(['status' => OrderStatus::CONFIRMED]);
        SteadfastParcel::create(['order_id' => $order->id, 'status' => SteadfastParcel::FAILED, 'error' => 'No balance']);

        $this->postJson('/api/admin/online-order/steadfast-status/' . $order->id)->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.steadfast_no_parcel'));
        Http::assertNothingSent();
    }

    public function test_the_sync_asks_only_about_parcels_that_can_still_move(): void
    {
        $this->switchOn();
        Http::fake([
            'portal.packzy.com/api/v1/status_by_cid/*'     => Http::response(['status' => 200, 'delivery_status' => 'pending']),
            'portal.packzy.com/api/v1/status_by_invoice/*' => Http::response(['status' => 200, 'delivery_status' => 'delivered']),
        ]);

        $stale     = $this->booked($this->order([], '1711000001'), ['consignment_id' => '501', 'delivery_status' => 'in_review', 'status_checked_at' => now()->subHour()]);
        $settled   = $this->booked($this->order([], '1711000002'), ['consignment_id' => '502', 'delivery_status' => 'delivered', 'status_checked_at' => now()->subHour()]);
        $justAsked = $this->booked($this->order([], '1711000003'), ['consignment_id' => '503', 'status_checked_at' => now()->subMinutes(5)]);
        $old       = $this->booked($this->order([], '1711000004'), ['consignment_id' => '504', 'sent_at' => now()->subDays(60), 'status_checked_at' => now()->subDay()]);
        SteadfastParcel::create(['order_id' => $this->order([], '1711000005')->id, 'status' => SteadfastParcel::FAILED, 'error' => 'No balance']);
        $exists    = SteadfastParcel::create(['order_id' => ($existing = $this->order([], '1711000006'))->id, 'status' => SteadfastParcel::EXISTS, 'sent_at' => now()->subDay()]);

        $this->artisan('steadfast:sync-status')->assertSuccessful();

        $this->assertEqualsCanonicalizing([
            'https://portal.packzy.com/api/v1/status_by_cid/501',
            'https://portal.packzy.com/api/v1/status_by_invoice/' . $existing->order_serial_no,
        ], $this->urlsAsked());
        $this->assertSame('pending', $stale->fresh()->delivery_status);
        $this->assertSame('delivered', $exists->fresh()->delivery_status);
        $this->assertSame('delivered', $settled->fresh()->delivery_status);
        $this->assertSame('in_review', $justAsked->fresh()->delivery_status);
        $this->assertSame('in_review', $old->fresh()->delivery_status);
    }

    public function test_the_sync_asks_nothing_while_steadfast_is_off(): void
    {
        Http::fake();
        $this->booked($this->order(), ['status_checked_at' => null]);

        $this->artisan('steadfast:sync-status')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_the_sync_runs_every_ten_minutes_and_without_the_cron_too(): void
    {
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn($event) => str_contains((string) $event->command, 'steadfast:sync-status'));

        $this->assertNotNull($event, 'steadfast:sync-status is scheduled');
        $this->assertSame('*/10 * * * *', $event->expression);
        $this->assertArrayHasKey('steadfast-status', \App\Support\ScheduleFallback::tasks(), 'runs from page views when the cron is down');
    }

    // ---- delivered at Steadfast = Delivered here -------------------------

    /** Steadfast answers each consignment id with the status given here. */
    private function steadfastSays(array $statusByConsignment): void
    {
        Http::fake(function (SentRequest $request) use ($statusByConsignment) {
            $id = basename(parse_url($request->url(), PHP_URL_PATH));

            return Http::response(['status' => 200, 'delivery_status' => $statusByConsignment[$id] ?? 'pending']);
        });
    }

    private function deliveredMessages(Order $order): int
    {
        return Event::dispatched(SendOrderSms::class, fn(SendOrderSms $event) => $event->info['order_id'] === $order->id
            && (int) $event->info['status'] === OrderStatus::DELIVERED)->count();
    }

    public function test_a_parcel_steadfast_delivered_makes_the_order_delivered(): void
    {
        $this->switchOn();
        $this->steadfastSays(['1424107' => 'delivered']);
        $order = $this->order(['status' => OrderStatus::ON_THE_WAY]);
        $this->booked($order, ['delivery_status' => 'pending']);

        $this->postJson('/api/admin/online-order/steadfast-status/' . $order->id)->assertOk()
            ->assertJsonPath('order_status', OrderStatus::DELIVERED)
            ->assertJsonPath('data.parcel.delivery_status', 'delivered')
            ->assertJsonPath('data.parcel.can_refresh', false);

        $order->refresh();
        $this->assertSame(OrderStatus::DELIVERED, (int) $order->status);
        $this->assertNotNull($order->delivered_at, 'the review reminder clock starts');
        $this->assertSame(PaymentStatus::UNPAID, (int) $order->payment_status, 'the payment status is left to staff');
        $this->assertSame(1, $this->deliveredMessages($order), 'the customer is told, as when staff choose Delivered');
    }

    public function test_the_sync_marks_only_orders_still_on_their_way(): void
    {
        $this->switchOn();
        $this->steadfastSays(['601' => 'delivered', '602' => 'delivered', '603' => 'delivered', '604' => 'delivered']);

        $confirmed = $this->order(['status' => OrderStatus::CONFIRMED], '1711000011');
        $this->booked($confirmed, ['consignment_id' => '601', 'delivery_status' => 'in_review', 'status_checked_at' => now()->subHour()]);
        // Cancelled here although the parcel went out anyway: staff decide.
        $cancelled = $this->order(['status' => OrderStatus::CANCELED], '1711000012');
        $this->booked($cancelled, ['consignment_id' => '602', 'delivery_status' => 'pending', 'status_checked_at' => now()->subHour()]);
        $delivered = $this->order(['status' => OrderStatus::DELIVERED], '1711000013');
        $this->booked($delivered, ['consignment_id' => '603', 'delivery_status' => 'pending', 'status_checked_at' => now()->subHour()]);
        $inactive = $this->order(['status' => OrderStatus::ON_THE_WAY, 'active' => Ask::NO], '1711000014');
        $this->booked($inactive, ['consignment_id' => '604', 'delivery_status' => 'pending', 'status_checked_at' => now()->subHour()]);

        $this->artisan('steadfast:sync-status')->assertSuccessful();

        $this->assertSame(OrderStatus::DELIVERED, (int) $confirmed->fresh()->status);
        $this->assertSame(OrderStatus::CANCELED, (int) $cancelled->fresh()->status);
        $this->assertSame(OrderStatus::DELIVERED, (int) $delivered->fresh()->status);
        $this->assertSame(OrderStatus::ON_THE_WAY, (int) $inactive->fresh()->status);
        $this->assertSame(1, $this->deliveredMessages($confirmed));
        $this->assertSame(0, $this->deliveredMessages($delivered), 'an order already Delivered is not told twice');
        $this->assertSame('delivered', SteadfastParcel::where('order_id', $cancelled->id)->value('delivery_status'));
    }

    public function test_only_steadfasts_final_delivered_moves_the_order(): void
    {
        $this->switchOn();
        $this->steadfastSays(['701' => 'delivered_approval_pending', '702' => 'partial_delivered']);
        $awaiting = $this->order(['status' => OrderStatus::ON_THE_WAY], '1711000021');
        $this->booked($awaiting, ['consignment_id' => '701', 'delivery_status' => 'pending', 'status_checked_at' => now()->subHour()]);
        $partly = $this->order(['status' => OrderStatus::ON_THE_WAY], '1711000022');
        $this->booked($partly, ['consignment_id' => '702', 'delivery_status' => 'pending', 'status_checked_at' => now()->subHour()]);

        $this->artisan('steadfast:sync-status')->assertSuccessful();

        $this->assertSame(OrderStatus::ON_THE_WAY, (int) $awaiting->fresh()->status);
        $this->assertSame(OrderStatus::ON_THE_WAY, (int) $partly->fresh()->status, 'a partial delivery is for staff to settle');
    }

    public function test_staff_who_moved_the_order_back_are_not_overruled(): void
    {
        $this->switchOn();
        $this->steadfastSays(['1424107' => 'delivered']);
        // Delivered at Steadfast earlier; staff have set the order back since.
        $order = $this->order(['status' => OrderStatus::ON_THE_WAY]);
        $this->booked($order, ['delivery_status' => 'delivered']);

        $this->postJson('/api/admin/online-order/steadfast-status/' . $order->id)->assertOk()
            ->assertJsonPath('order_status', OrderStatus::ON_THE_WAY);

        $this->assertSame(OrderStatus::ON_THE_WAY, (int) $order->fresh()->status);
        $this->assertSame(0, $this->deliveredMessages($order));
    }

    // ---- Steadfast's webhook -----------------------------------------------

    /** The token Settings -> Steadfast Courier shows (made on the first visit). */
    private function webhookToken(): string
    {
        return (string) $this->getJson('/api/admin/setting/steadfast')->assertOk()->json('data.webhook_token');
    }

    private function webhook(array $payload, ?string $token)
    {
        return $this->postJson('/api/steadfast/webhook', $payload, $token === null ? [] : ['Authorization' => 'Bearer ' . $token]);
    }

    public function test_steadfasts_webhook_moves_the_parcel_and_delivers_the_order(): void
    {
        $this->switchOn();
        Http::fake();
        Permission::findOrCreate('settings', 'sanctum');
        $this->staff->givePermissionTo('settings');
        $token = $this->webhookToken();
        $order = $this->order(['status' => OrderStatus::ON_THE_WAY]);
        $this->booked($order, ['delivery_status' => 'pending']);

        $this->webhook(['notification_type' => 'delivery_status', 'consignment_id' => 1424107, 'invoice' => $order->order_serial_no,
            'status' => 'Delivered', 'cod_amount' => 1120, 'delivery_charge' => 70,
            'tracking_message' => 'Delivered to the customer.', 'updated_at' => '2026-11-17 12:45:30'], $token)
            ->assertOk()->assertJsonPath('status', 'success');

        $parcel = SteadfastParcel::where('order_id', $order->id)->first();
        $this->assertSame('delivered', $parcel->delivery_status);
        $this->assertSame('Delivered to the customer.', $parcel->tracking_message);
        $this->assertSame(OrderStatus::DELIVERED, (int) $order->fresh()->status);
        $this->assertSame(1, $this->deliveredMessages($order));
        Http::assertNothingSent();
    }

    public function test_a_tracking_update_keeps_the_status_and_shows_the_message(): void
    {
        $this->switchOn();
        Permission::findOrCreate('settings', 'sanctum');
        $this->staff->givePermissionTo('settings');
        $token = $this->webhookToken();
        $order = $this->order(['status' => OrderStatus::CONFIRMED]);
        $this->booked($order, ['delivery_status' => 'pending']);

        $this->webhook(['notification_type' => 'tracking_update', 'consignment_id' => '1424107',
            'tracking_message' => 'Rider assigned: Karim (01800000000)', 'updated_at' => '2026-11-17 10:00:00'], $token)->assertOk();

        $parcel = SteadfastParcel::where('order_id', $order->id)->first();
        $this->assertSame('pending', $parcel->delivery_status);
        $this->assertSame('Rider assigned: Karim (01800000000)', $parcel->tracking_message);
        $this->getJson('/api/admin/online-order/show/' . $order->id)->assertJsonPath('data.steadfast.tracking_message', 'Rider assigned: Karim (01800000000)');
    }

    public function test_the_webhook_refuses_a_wrong_or_missing_token(): void
    {
        $this->switchOn();
        Permission::findOrCreate('settings', 'sanctum');
        $this->staff->givePermissionTo('settings');
        $this->webhookToken();
        $order = $this->order(['status' => OrderStatus::ON_THE_WAY]);
        $this->booked($order, ['delivery_status' => 'pending']);
        $payload = ['consignment_id' => '1424107', 'status' => 'delivered'];

        $this->webhook($payload, 'not-the-token')->assertStatus(401);
        $this->webhook($payload, null)->assertStatus(401);

        $this->assertSame('pending', SteadfastParcel::where('order_id', $order->id)->value('delivery_status'));
        $this->assertSame(OrderStatus::ON_THE_WAY, (int) $order->fresh()->status);
    }

    public function test_the_webhook_ignores_other_shops_parcels_and_late_or_backward_news(): void
    {
        $this->switchOn();
        Permission::findOrCreate('settings', 'sanctum');
        $this->staff->givePermissionTo('settings');
        $token = $this->webhookToken();
        $order = $this->order(['status' => OrderStatus::DELIVERED]);
        $this->booked($order, ['delivery_status' => 'delivered', 'steadfast_updated_at' => '2026-11-17 12:00:00']);

        // Not ours: answered 200, so Steadfast does not send it again.
        $this->webhook(['consignment_id' => '999999', 'status' => 'delivered'], $token)->assertOk();
        // Older than the news kept, and a settled parcel never moves back.
        $this->webhook(['consignment_id' => '1424107', 'status' => 'hold', 'updated_at' => '2026-11-17 09:00:00'], $token)->assertOk();
        $this->webhook(['consignment_id' => '1424107', 'status' => 'pending', 'updated_at' => '2026-11-17 13:00:00'], $token)->assertOk();

        $this->assertSame('delivered', SteadfastParcel::where('order_id', $order->id)->value('delivery_status'));
    }

    public function test_a_parcel_known_only_by_invoice_is_found_and_learns_its_consignment(): void
    {
        $this->switchOn();
        Permission::findOrCreate('settings', 'sanctum');
        $this->staff->givePermissionTo('settings');
        $token = $this->webhookToken();
        $order = $this->order(['status' => OrderStatus::CONFIRMED]);
        SteadfastParcel::create(['order_id' => $order->id, 'status' => SteadfastParcel::EXISTS, 'sent_at' => now()]);

        $this->webhook(['consignment_id' => 555123, 'invoice' => $order->order_serial_no, 'status' => 'in_review'], $token)->assertOk();

        $parcel = SteadfastParcel::where('order_id', $order->id)->first();
        $this->assertSame('555123', $parcel->consignment_id);
        $this->assertSame('in_review', $parcel->delivery_status);
    }

    // ---- the list brings its own rows up to date ----------------------------

    public function test_the_list_asks_steadfast_about_its_stale_rows_only(): void
    {
        $this->switchOn();
        $this->steadfastSays(['801' => 'pending', '802' => 'delivered']);
        $stale   = $this->order(['status' => OrderStatus::CONFIRMED], '1711000031');
        $this->booked($stale, ['consignment_id' => '801', 'delivery_status' => null, 'status_checked_at' => null]);
        $done    = $this->order(['status' => OrderStatus::ON_THE_WAY], '1711000032');
        $this->booked($done, ['consignment_id' => '802', 'delivery_status' => 'pending', 'status_checked_at' => now()->subMinutes(10)]);
        $fresh   = $this->order(['status' => OrderStatus::CONFIRMED], '1711000033');
        $this->booked($fresh, ['consignment_id' => '803', 'delivery_status' => 'in_review', 'status_checked_at' => now()->subMinute()]);
        $settled = $this->order(['status' => OrderStatus::DELIVERED], '1711000034');
        $this->booked($settled, ['consignment_id' => '804', 'delivery_status' => 'delivered', 'status_checked_at' => now()->subDay()]);

        $response = $this->postJson('/api/admin/online-order/steadfast-statuses', ['ids' => [$stale->id, $done->id, $fresh->id, $settled->id]])->assertOk();

        $this->assertEqualsCanonicalizing([
            'https://portal.packzy.com/api/v1/status_by_cid/801',
            'https://portal.packzy.com/api/v1/status_by_cid/802',
        ], $this->urlsAsked());
        $rows = collect($response->json('data'))->keyBy('id');
        $this->assertSame('pending', $rows[$stale->id]['courier']['parcel']['delivery_status']);
        $this->assertSame(OrderStatus::DELIVERED, $rows[$done->id]['status'], 'delivered at Steadfast: the row turns Delivered');
        $this->assertSame('in_review', $rows[$fresh->id]['courier']['parcel']['delivery_status']);
    }

    public function test_the_list_refresh_asks_nothing_while_steadfast_is_off(): void
    {
        Http::fake();
        $order = $this->order(['status' => OrderStatus::CONFIRMED]);
        $this->booked($order, ['status_checked_at' => null]);

        $this->postJson('/api/admin/online-order/steadfast-statuses', ['ids' => [$order->id]])->assertOk()
            ->assertJsonPath('data.0.id', $order->id);
        Http::assertNothingSent();
    }

    // ---- steadfast:check ---------------------------------------------------

    public function test_the_check_command_prints_steadfasts_answers_and_never_the_keys(): void
    {
        $this->switchOn();
        Http::fake([
            'portal.packzy.com/api/v1/get_balance' => Http::response(['status' => 200, 'current_balance' => 4820]),
            'portal.packzy.com/api/v1/fraud_check/score/*' => Http::response(['delivery_ratio' => 92, 'volume_band' => 'medium']),
            'portal.packzy.com/api/v1/fraud_check/*' => Http::response(['total_parcels' => 0]),
            'portal.packzy.com/api/v1/status_by_cid/*' => Http::response(['status' => 200, 'delivery_status' => 'hold']),
        ]);
        $this->booked($this->order(['status' => OrderStatus::CONFIRMED]));

        $this->artisan('steadfast:check', ['phone' => '+880 1711-111111'])
            ->expectsOutputToContain('current_balance')
            ->expectsOutputToContain('Customer record 01711111111 (fraud_check/score, what the list uses): HTTP 200')
            ->expectsOutputToContain('"volume_band":"medium"')
            ->expectsOutputToContain('Newest parcel 1424107 (status_by_cid): HTTP 200')
            ->doesntExpectOutputToContain('KEY-123')
            ->doesntExpectOutputToContain('SECRET-456')
            ->assertSuccessful();
    }

    // ---- accept / reject / cancel ---------------------------------------

    public function test_a_pending_order_is_rejected_with_a_reason(): void
    {
        $order = $this->order();

        $this->changeStatus($order, OrderStatus::REJECTED)->assertStatus(422);
        $this->changeStatus($order, OrderStatus::REJECTED, 'Customer did not answer')->assertOk()
            ->assertJsonPath('data.status', OrderStatus::REJECTED);

        $this->assertSame('Customer did not answer', $order->fresh()->reason);
    }

    public function test_an_accepted_order_is_cancelled_not_rejected(): void
    {
        $order = $this->order(['status' => OrderStatus::CONFIRMED]);

        $this->changeStatus($order, OrderStatus::REJECTED, 'x')->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.order_reject_only_pending'));
        $this->changeStatus($order, OrderStatus::CANCELED)->assertStatus(422);
        $this->changeStatus($order, OrderStatus::CANCELED, 'Customer changed mind')->assertOk()
            ->assertJsonPath('data.status', OrderStatus::CANCELED);

        $this->assertSame('Customer changed mind', $order->fresh()->reason);
    }

    public function test_an_order_on_the_way_can_be_cancelled_and_reminds_about_its_parcel(): void
    {
        $this->switchOn();
        $order = $this->order(['status' => OrderStatus::ON_THE_WAY]);
        $this->booked($order, ['delivery_status' => 'pending']);

        $this->changeStatus($order, OrderStatus::CANCELED, 'Wrong address')->assertOk()
            ->assertJsonPath('data.status', OrderStatus::CANCELED)
            ->assertJsonPath('data.steadfast.cancel_notice', true);
    }

    public function test_the_reminder_goes_once_steadfast_has_cancelled_the_parcel(): void
    {
        $this->switchOn();
        $order = $this->order(['status' => OrderStatus::CANCELED]);
        $this->booked($order, ['delivery_status' => 'cancelled']);

        $this->getJson('/api/admin/online-order/show/' . $order->id)->assertOk()
            ->assertJsonPath('data.steadfast.cancel_notice', false);
    }

    public function test_a_delivered_order_cannot_be_cancelled(): void
    {
        $order = $this->order(['status' => OrderStatus::DELIVERED]);

        $this->changeStatus($order, OrderStatus::CANCELED, 'Too late')->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.order_cancel_not_allowed', ['status' => 'Delivered']));
        $this->assertSame(OrderStatus::DELIVERED, (int) $order->fresh()->status);
    }

    public function test_an_accept_from_a_screen_that_still_showed_pending_is_refused(): void
    {
        $this->switchOn();
        Http::fake();
        $cancelled = $this->order(['status' => OrderStatus::CANCELED]);
        $accepted  = $this->order(['status' => OrderStatus::CONFIRMED], '1766666666');

        // Cancelled, or accepted by someone else, while this list was open.
        $this->postJson('/api/admin/online-order/change-status/' . $cancelled->id, [
            'status' => OrderStatus::CONFIRMED, 'expected_status' => OrderStatus::PENDING,
        ])->assertStatus(422)->assertJsonPath('message', trans('all.message.order_status_changed', ['status' => trans('orderStatus.' . OrderStatus::CANCELED)]));
        $this->postJson('/api/admin/online-order/change-status/' . $accepted->id, [
            'status' => OrderStatus::CONFIRMED, 'expected_status' => OrderStatus::PENDING,
        ])->assertStatus(422);

        $this->assertSame(OrderStatus::CANCELED, (int) $cancelled->fresh()->status);
        $this->assertSame(OrderStatus::CONFIRMED, (int) $accepted->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_an_accept_from_a_screen_that_saw_it_pending_goes_through(): void
    {
        $order = $this->order();

        $this->postJson('/api/admin/online-order/change-status/' . $order->id, [
            'status' => OrderStatus::CONFIRMED, 'expected_status' => OrderStatus::PENDING,
        ])->assertOk()->assertJsonPath('data.status', OrderStatus::CONFIRMED);
    }

    public function test_a_second_reject_or_cancel_is_refused_so_nothing_is_refunded_twice(): void
    {
        $rejected  = $this->order(['status' => OrderStatus::REJECTED]);
        $cancelled = $this->order(['status' => OrderStatus::CANCELED], '1755555555');

        $this->changeStatus($rejected, OrderStatus::REJECTED, 'again')->assertStatus(422);
        $this->changeStatus($cancelled, OrderStatus::CANCELED, 'again')->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.order_cancel_not_allowed', ['status' => 'Canceled']));
    }

    public function test_staff_without_the_online_orders_permission_reach_neither_check(): void
    {
        $this->switchOn();
        Http::fake();
        $order = $this->order(['status' => OrderStatus::CONFIRMED]);
        $this->booked($order);

        $other = User::create([
            'name' => 'Cashier', 'username' => 'cashier' . uniqid(), 'email' => 'cashier' . uniqid() . '@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        $other->assignRole(EnumRole::POS_OPERATOR);
        Sanctum::actingAs($other);

        $this->getJson('/api/admin/online-order/fraud-check/' . $order->id)->assertForbidden();
        $this->postJson('/api/admin/online-order/steadfast-status/' . $order->id)->assertForbidden();
        Http::assertNothingSent();
    }
}
