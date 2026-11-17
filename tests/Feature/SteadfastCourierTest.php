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
use App\Models\SteadfastParcel;
use App\Models\User;
use App\Services\SteadfastCourier;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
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
 * Steadfast Courier (2026-11-15): accepting an online order books its parcel
 * with Steadfast, once. A refusal never stops the order; it is kept with its
 * reason and can be sent again from the order page.
 */
class SteadfastCourierTest extends TestCase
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
        Permission::findOrCreate('settings', 'sanctum');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->staff = User::create([
            'name' => 'Staff', 'username' => 'staff' . uniqid(), 'email' => 'staff' . uniqid() . '@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        $this->staff->assignRole(EnumRole::MANAGER);
        $this->staff->givePermissionTo(['online-orders', 'settings']);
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

    private function steadfastAccepts(): void
    {
        Http::fake([
            'portal.packzy.com/api/v1/create_order' => Http::response([
                'status'      => 200,
                'message'     => 'Consignment has been created successfully.',
                'consignment' => ['consignment_id' => 1424107, 'invoice' => 'x', 'tracking_code' => '15BAEB8A', 'status' => 'in_review'],
            ], 200),
            'portal.packzy.com/api/v1/status_by_invoice/*' => Http::response(['status' => 404, 'message' => 'Not found'], 404),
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
        $order->update(['order_serial_no' => '151126' . $order->id]);

        if ((int) $order->order_type === OrderType::DELIVERY) {
            OrderAddress::create([
                'order_id' => $order->id, 'user_id' => $customer->id, 'address_type' => AddressType::SHIPPING,
                'full_name' => 'Rima Akter', 'phone' => $phone, 'country_code' => '+880',
                'address' => 'House 12, Road 3', 'city' => 'Rangpur Sadar', 'state' => 'Rangpur',
            ]);
        }

        return $order->fresh();
    }

    private function accept(Order $order)
    {
        return $this->postJson('/api/admin/online-order/change-status/' . $order->id, ['status' => OrderStatus::CONFIRMED]);
    }

    /** @return list<SentRequest> the parcels posted to Steadfast */
    private function parcelsSent(): array
    {
        return Http::recorded(fn(SentRequest $request) => str_ends_with($request->url(), '/create_order'))
            ->map(fn($pair) => $pair[0])->values()->all();
    }

    public function test_accepting_an_order_books_its_parcel_with_steadfast(): void
    {
        $this->switchOn();
        $this->steadfastAccepts();
        $order = $this->order();

        $response = $this->accept($order)->assertOk();

        $sent = $this->parcelsSent();
        $this->assertCount(1, $sent);
        $this->assertSame('KEY-123', $sent[0]->header('Api-Key')[0]);
        $this->assertSame('SECRET-456', $sent[0]->header('Secret-Key')[0]);
        $this->assertSame([
            'invoice'           => $order->order_serial_no,
            'recipient_name'    => 'Rima Akter',
            // Stored without its leading 0; Steadfast wants all 11 digits.
            'recipient_phone'   => '01711111111',
            'recipient_address' => 'House 12, Road 3, Rangpur Sadar, Rangpur',
            'cod_amount'        => 1120,
            'item_description'  => '',
        ], $sent[0]->data());

        $this->assertDatabaseHas('steadfast_parcels', [
            'order_id' => $order->id, 'status' => SteadfastParcel::BOOKED,
            'consignment_id' => '1424107', 'tracking_code' => '15BAEB8A', 'cod_amount' => 1120,
        ]);

        $response->assertJsonPath('data.status', OrderStatus::CONFIRMED)
            ->assertJsonPath('data.steadfast.status', SteadfastParcel::BOOKED)
            ->assertJsonPath('data.steadfast.consignment_id', '1424107')
            ->assertJsonPath('data.steadfast.tracking_url', 'https://steadfast.com.bd/t/15BAEB8A')
            ->assertJsonPath('data.steadfast.can_send', false);
    }

    public function test_a_paid_order_asks_the_rider_to_collect_nothing(): void
    {
        $this->switchOn();
        $this->steadfastAccepts();

        $this->accept($this->order(['payment_status' => PaymentStatus::PAID]))->assertOk();

        $this->assertSame(0, $this->parcelsSent()[0]->data()['cod_amount']);
    }

    public function test_nothing_is_sent_while_steadfast_is_switched_off(): void
    {
        Http::fake();
        $order = $this->order();

        $this->accept($order)->assertOk()->assertJsonPath('data.steadfast', null);

        Http::assertNothingSent();
        $this->assertDatabaseCount('steadfast_parcels', 0);
    }

    public function test_a_pick_up_order_is_never_sent(): void
    {
        $this->switchOn();
        Http::fake();

        $this->accept($this->order(['order_type' => OrderType::PICK_UP]))->assertOk();

        Http::assertNothingSent();
    }

    public function test_an_order_is_booked_only_once(): void
    {
        $this->switchOn();
        $this->steadfastAccepts();
        $order = $this->order();

        $this->accept($order)->assertOk();
        // The Send button pressed afterwards, and the courier asked directly.
        $this->postJson('/api/admin/online-order/steadfast/' . $order->id)->assertOk();
        app(SteadfastCourier::class)->book($order->fresh());

        $this->assertCount(1, $this->parcelsSent());
        $this->assertDatabaseCount('steadfast_parcels', 1);
    }

    public function test_moving_an_old_order_back_to_confirmed_sends_nothing(): void
    {
        $this->switchOn();
        Http::fake();
        $order = $this->order(['status' => OrderStatus::ON_THE_WAY]);

        $this->accept($order)->assertOk();

        Http::assertNothingSent();
    }

    public function test_a_refusal_keeps_the_order_confirmed_and_shows_the_reason(): void
    {
        $this->switchOn();
        Http::fake([
            'portal.packzy.com/api/v1/create_order' => Http::response([
                'status' => 400, 'errors' => ['recipient_phone' => ['The recipient phone must be 11 digits.']],
            ], 400),
        ]);
        $order = $this->order();

        $this->accept($order)->assertOk()
            ->assertJsonPath('data.status', OrderStatus::CONFIRMED)
            ->assertJsonPath('data.steadfast.status', SteadfastParcel::FAILED)
            ->assertJsonPath('data.steadfast.error', 'The recipient phone must be 11 digits.')
            ->assertJsonPath('data.steadfast.can_send', true);

        $this->assertSame(OrderStatus::CONFIRMED, (int) $order->fresh()->status);
    }

    public function test_a_number_that_is_not_a_mobile_is_not_sent_at_all(): void
    {
        $this->switchOn();
        Http::fake();

        $this->accept($this->order([], '12345'))->assertOk()
            ->assertJsonPath('data.steadfast.status', SteadfastParcel::FAILED)
            ->assertJsonPath('data.steadfast.error', trans('all.message.steadfast_bad_phone'));

        Http::assertNothingSent();
    }

    public function test_steadfast_being_down_does_not_stop_the_order(): void
    {
        $this->switchOn();
        Http::fake(fn() => throw new ConnectionException('timed out'));
        $order = $this->order();

        $this->accept($order)->assertOk()
            ->assertJsonPath('data.status', OrderStatus::CONFIRMED)
            ->assertJsonPath('data.steadfast.error', trans('all.message.steadfast_unreachable'));
    }

    public function test_a_refused_parcel_is_sent_again_from_the_order_page(): void
    {
        $this->switchOn();
        $order = $this->order(['status' => OrderStatus::CONFIRMED]);
        SteadfastParcel::create(['order_id' => $order->id, 'status' => SteadfastParcel::FAILED, 'error' => 'No balance', 'attempts' => 1]);
        $this->steadfastAccepts();

        $this->postJson('/api/admin/online-order/steadfast/' . $order->id)->assertOk()
            ->assertJsonPath('data.steadfast.status', SteadfastParcel::BOOKED)
            ->assertJsonPath('data.steadfast.error', '');

        $this->assertCount(1, $this->parcelsSent());
        $this->assertSame(2, (int) SteadfastParcel::where('order_id', $order->id)->value('attempts'));
    }

    public function test_a_resend_does_not_make_a_second_parcel_when_steadfast_already_has_the_invoice(): void
    {
        $this->switchOn();
        $order = $this->order(['status' => OrderStatus::CONFIRMED]);
        // The first try timed out here, but had reached Steadfast.
        SteadfastParcel::create(['order_id' => $order->id, 'status' => SteadfastParcel::FAILED, 'error' => 'timeout', 'attempts' => 1]);
        Http::fake([
            'portal.packzy.com/api/v1/status_by_invoice/*' => Http::response(['status' => 200, 'delivery_status' => 'in_review'], 200),
        ]);

        $this->postJson('/api/admin/online-order/steadfast/' . $order->id)->assertOk()
            ->assertJsonPath('data.steadfast.status', SteadfastParcel::EXISTS)
            ->assertJsonPath('data.steadfast.can_send', false);

        $this->assertCount(0, $this->parcelsSent());
    }

    public function test_a_parcel_being_sent_by_another_request_is_left_alone(): void
    {
        $this->switchOn();
        Http::fake();
        $order = $this->order(['status' => OrderStatus::CONFIRMED]);
        SteadfastParcel::create(['order_id' => $order->id, 'status' => SteadfastParcel::SENDING, 'attempts' => 1]);

        app(SteadfastCourier::class)->book($order);

        Http::assertNothingSent();
    }

    public function test_the_send_button_refuses_a_cancelled_order(): void
    {
        $this->switchOn();
        Http::fake();
        $order = $this->order(['status' => OrderStatus::CANCELED]);

        $this->postJson('/api/admin/online-order/steadfast/' . $order->id)->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_a_cancelled_order_with_a_parcel_carries_the_reminder(): void
    {
        $this->switchOn();
        $order = $this->order(['status' => OrderStatus::CANCELED]);
        SteadfastParcel::create(['order_id' => $order->id, 'status' => SteadfastParcel::BOOKED, 'consignment_id' => '77', 'tracking_code' => 'AB']);

        $this->getJson('/api/admin/online-order/show/' . $order->id)->assertOk()
            ->assertJsonPath('data.steadfast.cancel_notice', true)
            ->assertJsonPath('data.steadfast.can_send', false);
    }

    public function test_the_keys_are_stored_encrypted_and_never_sent_back(): void
    {
        $response = $this->putJson('/api/admin/setting/steadfast', [
            'steadfast_status' => Ask::YES, 'steadfast_api_key' => 'KEY-123', 'steadfast_secret_key' => 'SECRET-456',
        ])->assertOk();

        $response->assertJsonPath('data.steadfast_status', Ask::YES)
            ->assertJsonPath('data.has_api_key', true)
            ->assertJsonPath('data.has_secret_key', true)
            // What to paste in the Steadfast panel for its webhook (2026-11-17).
            ->assertJsonPath('data.webhook_url', rtrim((string) config('app.url'), '/') . '/api/steadfast/webhook');
        $this->assertSame(['has_api_key', 'has_secret_key', 'steadfast_status', 'webhook_token', 'webhook_url'],
            collect($response->json('data'))->keys()->sort()->values()->all(), 'never the keys themselves');
        $token = (string) $response->json('data.webhook_token');
        $this->assertSame(40, strlen($token));
        $this->assertStringNotContainsString('KEY-123', $response->getContent());

        $rows = DB::table('settings')->get()->toJson();
        $this->assertStringNotContainsString('KEY-123', $rows);
        $this->assertStringNotContainsString('SECRET-456', $rows);
        $this->assertStringNotContainsString($token, $rows, 'the webhook token is stored encrypted too');

        // The same token comes back on the next visit and survives a save.
        $this->getJson('/api/admin/setting/steadfast')->assertJsonPath('data.webhook_token', $token);
        $this->putJson('/api/admin/setting/steadfast', ['steadfast_status' => Ask::YES])
            ->assertJsonPath('data.webhook_token', $token);

        $this->assertTrue(app(SteadfastCourier::class)->enabled());
    }

    public function test_saving_with_the_key_boxes_empty_keeps_the_saved_keys(): void
    {
        $this->switchOn();

        $this->putJson('/api/admin/setting/steadfast', ['steadfast_status' => Ask::YES, 'steadfast_api_key' => '', 'steadfast_secret_key' => null])
            ->assertOk()->assertJsonPath('data.has_secret_key', true);

        $this->steadfastAccepts();
        $this->accept($this->order())->assertOk();
        $this->assertSame('SECRET-456', $this->parcelsSent()[0]->header('Secret-Key')[0]);
    }

    public function test_it_cannot_be_switched_on_without_both_keys(): void
    {
        $this->putJson('/api/admin/setting/steadfast', ['steadfast_status' => Ask::YES, 'steadfast_api_key' => 'KEY-123'])
            ->assertStatus(422);

        $this->assertFalse(app(SteadfastCourier::class)->enabled());
    }

    public function test_check_connection_reports_the_balance_or_steadfasts_answer(): void
    {
        $this->switchOn();
        Http::fake(['portal.packzy.com/api/v1/get_balance' => Http::sequence()
            ->push(['status' => 200, 'current_balance' => 350], 200)
            ->push(['message' => 'Unauthorized'], 401)]);

        $this->postJson('/api/admin/setting/steadfast/check')->assertOk()
            ->assertJsonPath('data.ok', true)->assertJsonPath('data.balance', 350);
        $this->postJson('/api/admin/setting/steadfast/check')->assertOk()
            ->assertJsonPath('data.ok', false)->assertJsonPath('data.message', 'Unauthorized');
    }

    public function test_staff_without_the_permissions_reach_neither_the_keys_nor_the_send_button(): void
    {
        $other = User::create([
            'name' => 'Other', 'username' => 'other' . uniqid(), 'email' => 'other' . uniqid() . '@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        $other->assignRole(EnumRole::MANAGER);
        Sanctum::actingAs($other);
        $order = $this->order(['status' => OrderStatus::CONFIRMED]);

        $this->getJson('/api/admin/setting/steadfast')->assertForbidden();
        $this->putJson('/api/admin/setting/steadfast', ['steadfast_status' => Ask::NO])->assertForbidden();
        $this->postJson('/api/admin/setting/steadfast/check')->assertForbidden();
        $this->postJson('/api/admin/online-order/steadfast/' . $order->id)->assertForbidden();
    }

    /** Delivery areas (2026-11-15): a district may have one whole-district charge and city charges beside it. */
    public function test_a_district_takes_a_city_charge_beside_its_own_but_no_thana_twice(): void
    {
        $area = fn(array $over) => $over + ['country' => 'Bangladesh', 'state' => 'Rangpur', 'city' => '', 'shipping_cost' => '70', 'status' => Status::ACTIVE];

        $this->postJson('/api/admin/setting/order-area', $area([]))->assertSuccessful();
        // A second whole-district charge for the same district.
        $this->postJson('/api/admin/setting/order-area', $area(['shipping_cost' => '80']))->assertStatus(422);

        $city = $this->postJson('/api/admin/setting/order-area', $area(['city' => 'Kotwali, Tajhat', 'shipping_cost' => '50']))->assertSuccessful()->json('data');
        $this->assertSame('Kotwali, Tajhat', $city['city']);
        // Tajhat already has its charge.
        $this->postJson('/api/admin/setting/order-area', $area(['city' => 'Tajhat, Mahiganj', 'shipping_cost' => '55']))->assertStatus(422);
        $this->postJson('/api/admin/setting/order-area', $area(['city' => 'Mahiganj', 'shipping_cost' => '55']))->assertSuccessful();

        // Saving the city area again keeps its thanas.
        $this->putJson('/api/admin/setting/order-area/' . $city['id'], $area(['city' => 'Kotwali, Tajhat, Haragach', 'shipping_cost' => '45']))->assertSuccessful();
        $this->assertSame('Kotwali, Tajhat, Haragach', \App\Models\OrderArea::find($city['id'])->city);
        $this->assertSame(3, \App\Models\OrderArea::count());
    }

    public function test_the_thana_reaches_steadfast_in_the_address(): void
    {
        $this->switchOn();
        $this->steadfastAccepts();
        $order = $this->order();
        OrderAddress::where('order_id', $order->id)->update(['city' => 'Tajhat']);

        $this->accept($order)->assertOk();

        $this->assertSame('House 12, Road 3, Tajhat, Rangpur', $this->parcelsSent()[0]->data()['recipient_address']);
    }
}
