<?php

namespace Tests\Feature;

use App\Enums\AddressType;
use App\Enums\Ask;
use App\Enums\OrderType;
use App\Enums\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Enums\Role as EnumRole;
use App\Enums\Source;
use App\Enums\Status;
use App\Models\Order;
use App\Models\OrderAddress;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductAttributeOption;
use App\Models\ProductVariation;
use App\Models\Stock;
use App\Models\User;
use App\Services\MetaConversionsService;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The Conversions API: the same events as the browser pixel, sent from the
 * server so ad blockers and iOS cannot hide them.
 *
 * Rules that are load-bearing:
 *   - money is always priced from the database, never from the request;
 *   - Purchase is server-only, and only for a real sale (cash on delivery, or
 *     an online payment that went through);
 *   - a request only stores the event - nothing talks to Facebook until the
 *     per-minute batch, and a failure there never loses or blocks events.
 */
class MetaConversionsTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.meta_pixel.id'    => '1234567890123456',
            'services.meta_pixel.token' => 'test-token',
        ]);

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->product = Product::create([
            'name' => 'Salicylic Acid Acne Serum', 'slug' => 'serum', 'sku' => 'SERUM1', 'status' => Status::ACTIVE,
            'can_purchasable' => Ask::YES, 'buying_price' => 100, 'selling_price' => 500, 'variation_price' => 500,
        ]);
    }

    private function customer(): User
    {
        $user = User::create([
            'name' => 'Rima Akter', 'username' => 'rima', 'email' => 'Rima@Example.com', 'password' => bcrypt('secret123'),
            'phone' => '1711111111', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $user->assignRole(EnumRole::CUSTOMER);

        return $user;
    }

    /**
     * Placed the way FrontendOrderService places one: the order row first, then
     * its lines and address, all in one transaction.
     */
    private function order(int $source = Source::WEB, int $orderType = OrderType::DELIVERY, int $paymentMethod = PaymentGateway::CASH_ON_DELIVERY, int $active = Ask::YES): Order
    {
        $user = $this->customer();

        return DB::transaction(function () use ($user, $source, $orderType, $paymentMethod, $active) {
            $order = Order::create([
                'user_id' => $user->id, 'order_type' => $orderType, 'subtotal' => 1000, 'total' => 1095,
                'discount' => 0, 'tax' => 0, 'shipping_charge' => 95, 'status' => 1, 'payment_status' => PaymentStatus::UNPAID,
                'source' => $source, 'payment_method' => $paymentMethod, 'active' => $active, 'order_datetime' => now(),
            ]);

            Stock::create([
                'product_id' => $this->product->id, 'model_type' => Order::class, 'model_id' => $order->id,
                'item_type' => Product::class, 'item_id' => $this->product->id, 'variation_names' => '', 'sku' => 'SERUM1',
                'price' => 500, 'quantity' => -2, 'discount' => 0, 'tax' => 0, 'subtotal' => 1000, 'total' => 1000,
                'status' => Status::ACTIVE,
            ]);

            OrderAddress::create([
                'order_id' => $order->id, 'user_id' => $user->id, 'address_type' => AddressType::SHIPPING,
                'full_name' => 'Rima Akter', 'phone' => '1711111111', 'country' => 'Bangladesh',
                'address' => 'House 1', 'state' => 'Rangpur', 'city' => 'Rangpur Sadar', 'zip_code' => '5400',
            ]);

            return $order;
        });
    }

    /** @return array<int,array> stored events, oldest first */
    private function stored(): array
    {
        return DB::table('meta_events')->orderBy('id')->get()
            ->map(fn($row) => json_decode($row->payload, true) + ['_ready' => (bool) $row->ready, '_sent' => $row->sent_at !== null])
            ->all();
    }

    // --- the browser mirror ------------------------------------------------

    public function test_a_product_view_is_stored_with_the_price_from_the_database(): void
    {
        Http::fake();

        $this->postJson('/api/frontend/track', [
            'event'      => 'ViewContent',
            'event_id'   => 'abc-123',
            'product_id' => $this->product->id,
            'source_url' => url('/product/serum?fbclid=IwAR1234567890&q=acne'),
        ])->assertNoContent();

        $event = $this->stored()[0];
        $this->assertSame('ViewContent', $event['event_name']);
        $this->assertSame('abc-123', $event['event_id'], 'the id the browser used must be kept, or Meta counts the event twice');
        $this->assertEquals(500, $event['custom_data']['value']);
        // Health-sounding product names never go to Meta; the catalogue has them.
        $this->assertArrayNotHasKey('content_name', $event['custom_data']);
        $this->assertStringNotContainsString('Acne', json_encode($event));
        // No query string: search terms and click ids stay out of Meta's copy.
        $this->assertSame(url('/product/serum'), $event['event_source_url']);

        // Stored, not sent: nothing talks to Facebook during a request.
        Http::assertNothingSent();
    }

    public function test_the_value_comes_from_the_database_not_the_request(): void
    {
        $this->postJson('/api/frontend/track', [
            'event'      => 'AddToCart',
            'event_id'   => 'abc-124',
            'product_id' => $this->product->id,
            'quantity'   => 2,
            // A crafted request trying to report a huge conversion.
            'value'      => 999999,
            'currency'   => 'USD',
        ])->assertNoContent();

        $event = $this->stored()[0];
        $this->assertEquals(1000, $event['custom_data']['value']);
        $this->assertSame('BDT', $event['custom_data']['currency']);
    }

    public function test_an_offer_price_is_the_one_reported(): void
    {
        $this->product->update([
            'discount' => 10, 'offer_start_date' => now()->subDay(), 'offer_end_date' => now()->addDay(),
        ]);

        $this->postJson('/api/frontend/track', [
            'event' => 'ViewContent', 'event_id' => 'abc-125', 'product_id' => $this->product->id,
        ])->assertNoContent();

        $this->assertEquals(450, $this->stored()[0]['custom_data']['value']);
    }

    public function test_the_catalogue_can_be_keyed_on_sku(): void
    {
        config(['services.meta_pixel.content_id' => 'sku']);

        $this->postJson('/api/frontend/track', [
            'event' => 'ViewContent', 'event_id' => 'abc-sku', 'product_id' => $this->product->id,
        ])->assertNoContent();

        $this->assertSame(['SERUM1'], $this->stored()[0]['custom_data']['content_ids']);
    }

    public function test_a_browser_cannot_report_a_purchase(): void
    {
        $this->postJson('/api/frontend/track', [
            'event' => 'Purchase', 'event_id' => 'abc-126', 'product_id' => $this->product->id,
        ])->assertStatus(422);

        $this->assertSame(0, DB::table('meta_events')->count());
    }

    public function test_selected_variations_keep_the_catalogue_id_and_their_own_price_through_checkout(): void
    {
        config(['services.meta_pixel.content_id' => 'sku']);
        $size = ProductAttribute::create(['name' => 'Size']);
        $variation = ProductVariation::create([
            'product_id' => $this->product->id, 'product_attribute_id' => $size->id,
            'product_attribute_option_id' => ProductAttributeOption::create(['product_attribute_id' => $size->id, 'name' => 'Large'])->id,
            'price' => 850, 'sku' => 'SERUM-LARGE',
        ]);
        $line = ['id' => $this->product->id, 'variation_id' => $variation->id, 'quantity' => 2];
        foreach (['AddToCart', 'InitiateCheckout', 'AddPaymentInfo'] as $event) {
            $body = $event === 'AddToCart' ? ['product_id' => $line['id']] + $line : ['contents' => [$line]];
            $this->postJson('/api/frontend/track', ['event' => $event, 'event_id' => $event] + $body)->assertNoContent();
        }
        $events = $this->stored();
        $this->assertCount(3, $events);
        foreach ($events as $event) {
            $this->assertSame(['SERUM1'], $event['custom_data']['content_ids']);
            $this->assertEquals(850, $event['custom_data']['contents'][0]['item_price']);
            $this->assertEquals(1700, $event['custom_data']['value']);
        }

        // A browser-only pixel can recover the parent SKU for a cart saved
        // by an older build, which only recorded the selected variant SKU.
        config(['services.meta_pixel.token' => null, 'services.tiktok_pixel.token' => null]);
        $this->postJson('/api/frontend/track', [
            'event' => 'InitiateCheckout', 'event_id' => 'older-cart', 'resolve_catalogue' => true, 'contents' => [$line],
        ])->assertOk()->assertJsonPath('contents.0.id', 'SERUM1')->assertJsonPath('contents.0.item_price', 850);
        $this->assertCount(3, $this->stored());
    }

    public function test_checkout_events_use_the_running_campaign_price(): void
    {
        $campaign = \App\Models\Campaign::create([
            'name' => 'Sale', 'slug' => 'sale', 'starts_at' => now()->subDay(),
            'ends_at' => now()->addDay(), 'status' => Status::ACTIVE,
        ]);
        \App\Models\CampaignProduct::create(['campaign_id' => $campaign->id, 'product_id' => $this->product->id, 'special_price' => 350]);
        $this->postJson('/api/frontend/track', [
            'event' => 'InitiateCheckout', 'event_id' => 'sale-checkout',
            'contents' => [['id' => $this->product->id, 'quantity' => 2, 'price_source' => 'campaign:' . $campaign->id]],
        ])->assertNoContent();
        $this->assertEquals(700, $this->stored()[0]['custom_data']['value']);
    }

    public function test_an_unknown_product_reports_nothing(): void
    {
        $this->postJson('/api/frontend/track', [
            'event' => 'ViewContent', 'event_id' => 'abc-127', 'product_id' => 999999,
        ])->assertStatus(422);

        $this->assertSame(0, DB::table('meta_events')->count());
    }

    public function test_nothing_is_stored_without_an_access_token(): void
    {
        config(['services.meta_pixel.token' => null]);

        $this->postJson('/api/frontend/track', [
            'event' => 'ViewContent', 'event_id' => 'abc-128', 'product_id' => $this->product->id,
        ])->assertNoContent();

        $this->assertSame(0, DB::table('meta_events')->count());
    }

    /** Personal details may only ever leave here hashed - and normalised first, or Meta cannot match them. */
    public function test_customer_details_are_normalised_and_hashed(): void
    {
        Sanctum::actingAs($this->customer());

        $this->withCredentials()->withUnencryptedCookie('_fbc', 'fb.1.1727200000000.IwAR1234567890')
            ->withUnencryptedCookie('_fbp', 'fb.1.1727200000000.1234567890')
            ->postJson('/api/frontend/track', [
                'event' => 'ViewContent', 'event_id' => 'abc-129', 'product_id' => $this->product->id,
            ])->assertNoContent();

        $userData = $this->stored()[0]['user_data'];
        $serialised = json_encode($userData);

        $this->assertStringNotContainsString('rima@example.com', strtolower($serialised));
        $this->assertStringNotContainsString('1711111111', $serialised);
        $this->assertStringNotContainsString('Rima', $serialised);
        $this->assertSame(hash('sha256', 'rima@example.com'), $userData['em'], 'email is lowercased before hashing');
        $this->assertSame(hash('sha256', '8801711111111'), $userData['ph']);
        $this->assertSame(hash('sha256', 'rima'), $userData['fn']);
        // The ad click id is what credits a sale to its ad.
        $this->assertSame('fb.1.1727200000000.IwAR1234567890', $userData['fbc']);
        $this->assertSame('fb.1.1727200000000.1234567890', $userData['fbp']);
    }

    public function test_a_malformed_click_cookie_is_not_forwarded(): void
    {
        $this->withCredentials()->withUnencryptedCookie('_fbc', 'not-a-click-id')
            ->postJson('/api/frontend/track', [
                'event' => 'ViewContent', 'event_id' => 'abc-130', 'product_id' => $this->product->id,
            ])->assertNoContent();

        $this->assertArrayNotHasKey('fbc', $this->stored()[0]['user_data']);
    }

    // --- the purchase, from the order --------------------------------------

    public function test_a_cash_on_delivery_order_is_reported_as_a_purchase(): void
    {
        $order = $this->order();

        $events = $this->stored();
        $this->assertCount(1, $events);
        $event = $events[0];

        $this->assertSame('Purchase', $event['event_name']);
        // The browser sends the same id for this order, so Meta keeps one.
        $this->assertSame('order-' . $order->id, $event['event_id']);
        $this->assertTrue($event['_ready'], 'cash on delivery is a sale the moment it is placed');
        $this->assertEquals(1095, $event['custom_data']['value']);
        $this->assertSame('BDT', $event['custom_data']['currency']);
        // Stored after the transaction, so the lines and address are there.
        $this->assertSame([(string) $this->product->id], $event['custom_data']['content_ids']);
        $this->assertSame(2, $event['custom_data']['num_items']);
        // The district (Meta's city) and its division (Meta's state) - the
        // thana in the address's `city` column is no city Meta knows.
        $this->assertSame(hash('sha256', 'rangpur'), $event['user_data']['ct']);
        $this->assertSame(hash('sha256', 'rangpur'), $event['user_data']['st']);
        $this->assertStringNotContainsString(hash('sha256', 'rangpursadar'), json_encode($event));
        $this->assertSame(hash('sha256', 'bd'), $event['user_data']['country']);
    }

    /** Until 2026-11-21 `ct` was the thana and `st` the district: neither matched anyone. */
    public function test_the_city_is_the_district_and_the_state_its_division(): void
    {
        $meta = app(MetaConversionsService::class);

        $data = $meta->userData(null, request(), ['state' => "Cox's Bazar", 'city' => 'Teknaf', 'country' => 'Bangladesh']);
        $this->assertSame(hash('sha256', 'coxsbazar'), $data['ct'], 'lowercase, no spaces or punctuation');
        $this->assertSame(hash('sha256', 'chattogram'), $data['st']);
        $this->assertNotContains(hash('sha256', 'teknaf'), $data);

        $data = $meta->userData(null, request(), ['state' => 'Gazipur', 'city' => 'Tongi']);
        $this->assertSame(hash('sha256', 'gazipur'), $data['ct']);
        $this->assertSame(hash('sha256', 'dhaka'), $data['st']);

        // A district the list does not know still names the city; no state is guessed.
        $data = $meta->userData(null, request(), ['state' => 'Somewhere', 'city' => 'Kotwali']);
        $this->assertSame(hash('sha256', 'somewhere'), $data['ct']);
        $this->assertArrayNotHasKey('st', $data);

        // No district, no city: the thana is never used in its place.
        $data = $meta->userData(null, request(), ['city' => 'Kotwali']);
        $this->assertArrayNotHasKey('ct', $data);
        $this->assertArrayNotHasKey('st', $data);
    }

    public function test_an_online_payment_is_held_until_it_is_paid(): void
    {
        $order = $this->order(Source::WEB, OrderType::DELIVERY, 7);

        $this->assertFalse($this->stored()[0]['_ready'], 'an unpaid online order is not a sale');

        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);
        app(MetaConversionsService::class)->sendPending();
        Http::assertNothingSent();

        $order->update(['payment_status' => PaymentStatus::PAID]);

        $this->assertTrue($this->stored()[0]['_ready']);
        $this->assertSame(1, app(MetaConversionsService::class)->sendPending());
    }

    public function test_a_draft_is_held_until_the_gateway_confirms_cash_on_delivery(): void
    {
        $online = \App\Models\PaymentGateway::create(['slug' => 'bkash', 'name' => 'bKash']);
        $cod = \App\Models\PaymentGateway::create(['slug' => 'cashondelivery', 'name' => 'Cash On Delivery']);
        $order = $this->order(paymentMethod: $online->id, active: Ask::NO);
        $meta = app(MetaConversionsService::class);
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);

        $this->assertFalse($this->stored()[0]['_ready']);
        $this->assertSame(0, $meta->sendPending());
        Settings::group('site')->set(['site_cash_on_delivery' => \App\Enums\Activity::ENABLE]);
        $gateway = app(\App\Http\PaymentGateways\Gateways\Cashondelivery::class);
        $start = $gateway->payment($order, request());
        parse_str(parse_url($start->getTargetUrl(), PHP_URL_QUERY), $confirmation);
        $result = $gateway->success($order, \Illuminate\Http\Request::create('/', 'GET', $confirmation));

        $this->assertSame(route('payment.successful', $order), $result->getTargetUrl());
        $order->refresh();
        $this->assertSame($cod->id, $order->payment_method);
        $this->assertSame(PaymentStatus::UNPAID, $order->payment_status);
        $this->assertTrue($order->isConfirmedPurchase());
        $this->assertTrue($this->stored()[0]['_ready']);
        $this->assertSame(1, $meta->sendPending());
        $this->assertSame(0, $meta->sendPending());
    }

    public function test_an_old_cod_draft_counts_only_when_it_is_confirmed(): void
    {
        config(['services.tiktok_pixel.id' => 'DAS4C9RC77U88MSO82I0', 'services.tiktok_pixel.token' => 'test-token']);
        $order = $this->order(active: Ask::NO);
        $meta = app(MetaConversionsService::class);
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);
        $event = DB::table('meta_events')->where('event_id', 'order-' . $order->id);
        $this->assertFalse((bool) $event->value('ready'));

        // Also covers a Purchase queued under the previous COD rule.
        $event->update(['ready' => true, 'created_at' => now()->subDays(8)]);
        DB::table('tiktok_events')->where('event_name', 'Purchase')->update(['ready' => true, 'created_at' => now()->subDays(8)]);
        (require database_path('migrations/2026_11_23_000002_hold_unconfirmed_ad_purchases.php'))->up();
        $meta->prune();
        app(\App\Services\TikTokEventsService::class)->prune();
        $this->assertDatabaseHas('meta_events', ['event_id' => 'order-' . $order->id, 'ready' => false]);
        $this->assertDatabaseHas('tiktok_events', ['event_id' => 'order-' . $order->id, 'ready' => false]);
        $this->assertSame(0, $meta->sendPending());
        $order->update(['active' => Ask::YES]);
        $this->assertDatabaseHas('tiktok_events', ['event_id' => 'order-' . $order->id, 'ready' => true]);
        $this->assertSame(1, $meta->sendPending());
    }

    public function test_an_online_settlement_replaces_the_cod_draft_method_on_the_customer_receipt(): void
    {
        $cod = \App\Models\PaymentGateway::create(['slug' => 'cashondelivery', 'name' => 'Cash On Delivery']);
        $online = \App\Models\PaymentGateway::create(['slug' => 'bkash', 'name' => 'bKash']);
        $order = $this->order(paymentMethod: $cod->id, active: Ask::NO);
        $this->assertFalse($this->stored()[0]['_ready']);
        app(\App\Services\PaymentService::class)->payment($order, $online->slug, 'test-bkash-receipt');

        $receipt = (new \App\Http\Resources\OrderDetailsResource($order->fresh()))->resolve(request());
        $this->assertSame('bkash', $receipt['payment_method_slug']);
        $this->assertSame('bKash', $receipt['payment_method_name']);
        $this->assertTrue($receipt['purchase_confirmed']);
        $this->assertTrue($this->stored()[0]['_ready']);
    }

    public function test_a_purchase_is_stored_once_per_order(): void
    {
        $order = $this->order();

        $order->update(['payment_status' => PaymentStatus::PAID]);
        $order->update(['payment_status' => PaymentStatus::UNPAID]);
        $order->update(['payment_status' => PaymentStatus::PAID]);

        $this->assertSame(1, DB::table('meta_events')->count());
    }

    public function test_a_till_order_is_not_reported_as_an_ad_conversion(): void
    {
        $this->order(Source::POS, OrderType::POS);

        $this->assertSame(0, DB::table('meta_events')->count());
    }

    // --- the batch ---------------------------------------------------------

    private function viewEvent(string $id): void
    {
        $this->postJson('/api/frontend/track', [
            'event' => 'ViewContent', 'event_id' => $id, 'product_id' => $this->product->id,
        ])->assertNoContent();
    }

    public function test_pending_events_go_to_meta_in_one_batch(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 2])]);
        $this->viewEvent('a-1');
        $this->viewEvent('a-2');

        $this->artisan('meta:send-events')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(function (HttpRequest $request) {
            return str_contains($request->url(), '/1234567890123456/events')
                // The token travels in the body, never in a loggable URL.
                && !str_contains($request->url(), 'test-token')
                && $request['access_token'] === 'test-token'
                && count($request['data']) === 2;
        });

        $this->assertSame(2, DB::table('meta_events')->whereNotNull('sent_at')->count());

        // Already sent: the next run sends nothing.
        $this->artisan('meta:send-events')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_events_wait_when_meta_is_down(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response('unavailable', 503)]);
        $this->viewEvent('b-1');

        $this->artisan('meta:send-events')->assertSuccessful();

        $this->assertSame(1, DB::table('meta_events')->whereNull('sent_at')->count(), 'kept for the next minute');
    }

    public function test_one_bad_event_cannot_block_the_rest(): void
    {
        $this->viewEvent('good-1');
        $this->viewEvent('bad-1');
        $this->viewEvent('good-2');

        // Meta rejects a whole batch over one bad event; singly, only it fails.
        Http::fake(function (HttpRequest $request) {
            $ids = array_column($request['data'], 'event_id');

            return in_array('bad-1', $ids, true)
                ? Http::response(['error' => ['message' => 'Invalid parameter']], 400)
                : Http::response(['events_received' => count($ids)]);
        });

        $this->assertSame(2, app(MetaConversionsService::class)->sendPending());
        $this->assertSame(0, DB::table('meta_events')->whereNull('sent_at')->count(), 'the bad one is dropped, not retried forever');
    }

    // --- refusals that are not about the events ----------------------------

    /** What suglow.com got from Meta from 18 Nov 2026 on, word for word. */
    private const ACCESS_REVOKED = ['error' => [
        'message'       => "Unsupported post request. Object with ID '1234567890123456' does not exist, cannot be loaded due to missing permissions, or does not support this operation. Please read the Graph API documentation at https://developers.facebook.com/docs/graph-api",
        'type'          => 'GraphMethodException',
        'code'          => 100,
        'error_subcode' => 33,
        'fbtrace_id'    => 'Ao67MvXakgCKIwmOvg3Aoek',
    ]];

    /**
     * Meta's answers when the token, or its access to the dataset, is what
     * failed. Every event would be refused the same way, so none is to blame.
     */
    public static function accessRefusals(): array
    {
        return [
            'access to the dataset revoked (18 Nov 2026)' => [400, self::ACCESS_REVOKED],
            'token expired'                               => [400, ['error' => ['message' => 'Error validating access token: Session has expired.', 'type' => 'OAuthException', 'code' => 190, 'error_subcode' => 463]]],
            'permission missing'                          => [403, ['error' => ['message' => '(#200) Permissions error', 'type' => 'OAuthException', 'code' => 200]]],
            'unauthorised, no error body'                 => [401, []],
        ];
    }

    #[DataProvider('accessRefusals')]
    public function test_a_token_or_access_refusal_keeps_every_event(int $status, array $body): void
    {
        $this->viewEvent('k-1');
        $this->viewEvent('k-2');
        $this->viewEvent('k-3');

        Http::fake(['graph.facebook.com/*' => Http::response($body, $status)]);

        $this->assertSame(0, app(MetaConversionsService::class)->sendPending());
        $this->assertSame(3, DB::table('meta_events')->whereNull('sent_at')->count(), 'kept until the token is fixed, not dropped');
        Http::assertSentCount(1);
    }

    public function test_kept_events_go_out_once_meta_accepts_again(): void
    {
        $this->viewEvent('r-1');
        $this->viewEvent('r-2');

        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(self::ACCESS_REVOKED, 400)
            ->push(['events_received' => 2])]);

        $meta = app(MetaConversionsService::class);
        $this->assertSame(0, $meta->sendPending());
        $this->assertSame(2, $meta->sendPending(), 'the new token sends what waited');
        $this->assertSame(0, DB::table('meta_events')->whereNull('sent_at')->count());
    }

    public function test_a_rate_limit_keeps_the_events_without_an_alert(): void
    {
        $this->telegramOn();
        $this->viewEvent('l-1');
        $this->viewEvent('l-2');

        Http::fake([
            'graph.facebook.com/*' => Http::response(['error' => ['message' => 'User request limit reached', 'type' => 'OAuthException', 'code' => 17]], 400),
            'api.telegram.org/*'   => Http::response(['ok' => true]),
        ]);

        $this->assertSame(0, app(MetaConversionsService::class)->sendPending());
        $this->assertSame(2, DB::table('meta_events')->whereNull('sent_at')->count(), 'Meta is busy, the events are fine');
        $this->assertCount(1, $this->metaCalls());
        $this->assertCount(0, $this->telegramMessages());
    }

    public function test_access_lost_part_way_through_keeps_the_rest(): void
    {
        $this->viewEvent('good-1');
        $this->viewEvent('bad-1');
        $this->viewEvent('good-2');

        Http::fake(function (HttpRequest $request) {
            $ids = array_column($request['data'], 'event_id');

            return match (true) {
                count($ids) > 1, $ids === ['bad-1'] => Http::response(['error' => ['message' => 'Invalid parameter', 'code' => 100]], 400),
                $ids === ['good-2']                 => Http::response(self::ACCESS_REVOKED, 400),
                default                             => Http::response(['events_received' => 1]),
            };
        });

        $this->assertSame(1, app(MetaConversionsService::class)->sendPending());
        $this->assertNull(DB::table('meta_events')->where('event_id', 'good-2')->value('sent_at'), 'waits for the token, not dropped');
        $this->assertNotNull(DB::table('meta_events')->where('event_id', 'bad-1')->value('sent_at'), 'the bad event is still dropped');
    }

    public function test_the_shop_is_told_on_telegram_once_a_day_while_meta_refuses(): void
    {
        $this->telegramOn();
        $this->viewEvent('t-1');

        Http::fake([
            'graph.facebook.com/*' => Http::response(self::ACCESS_REVOKED, 400),
            'api.telegram.org/*'   => Http::response(['ok' => true]),
        ]);

        $meta = app(MetaConversionsService::class);
        $meta->sendPending();
        $meta->sendPending();

        $messages = $this->telegramMessages();
        $this->assertCount(1, $messages, 'one message, not one a minute');
        $this->assertStringContainsString('Meta', $messages[0]);
        $this->assertStringContainsString('missing permissions', $messages[0], "Meta's own reason");
        $this->assertStringContainsString('kept', $messages[0]);
        $this->assertStringContainsString('META_CAPI_TOKEN', $messages[0], 'says what to fix');

        $this->travel(25)->hours();
        $meta->sendPending();

        $this->assertCount(2, $this->telegramMessages(), 'reminded the next day');
    }

    public function test_the_shop_is_told_when_meta_accepts_again(): void
    {
        $this->telegramOn();
        $this->viewEvent('w-1');

        Http::fake([
            'graph.facebook.com/*' => Http::sequence()
                ->push(self::ACCESS_REVOKED, 400)
                ->push(['events_received' => 1])
                ->push(['events_received' => 1]),
            'api.telegram.org/*'   => Http::response(['ok' => true]),
        ]);

        $meta = app(MetaConversionsService::class);
        $meta->sendPending();
        $meta->sendPending();

        $messages = $this->telegramMessages();
        $this->assertCount(2, $messages);
        $this->assertStringContainsString('again', $messages[1]);

        $this->viewEvent('w-2');
        $meta->sendPending();
        $this->assertCount(2, $this->telegramMessages(), 'nothing to say while all is well');
    }

    /** The live server keeps only error-level lines (LOG_LEVEL=error): a warning there is never written. */
    public function test_a_refusal_is_logged_as_an_error(): void
    {
        Log::spy();
        $this->viewEvent('e-1');
        Http::fake(['graph.facebook.com/*' => Http::response(self::ACCESS_REVOKED, 400)]);

        $meta = app(MetaConversionsService::class);
        $meta->sendPending();
        $meta->sendPending();

        Log::shouldHaveReceived('error')
            ->withArgs(fn ($message) => str_contains($message, 'Meta') && str_contains($message, 'missing permissions'))
            ->once();
    }

    public function test_a_dropped_event_is_logged_as_an_error(): void
    {
        Log::spy();
        $this->viewEvent('good-1');
        $this->viewEvent('bad-1');

        Http::fake(function (HttpRequest $request) {
            return in_array('bad-1', array_column($request['data'], 'event_id'), true)
                ? Http::response(['error' => ['message' => 'Invalid parameter', 'code' => 100]], 400)
                : Http::response(['events_received' => 1]);
        });

        app(MetaConversionsService::class)->sendPending();

        Log::shouldHaveReceived('error')
            ->withArgs(fn ($message) => str_contains($message, 'dropped') && str_contains($message, 'Invalid parameter'))
            ->once();
    }

    private function telegramOn(): void
    {
        Settings::group('telegram')->set([
            'telegram_status'    => Ask::YES,
            'telegram_bot_token' => 'TEST-TOKEN',
            'telegram_chat_id'   => '-100123',
        ]);
    }

    /** @return array<int,string> texts sent to Telegram, oldest first */
    private function telegramMessages(): array
    {
        return Http::recorded(fn (HttpRequest $request) => str_contains($request->url(), 'api.telegram.org'))
            ->map(fn ($pair) => (string) $pair[0]['text'])
            ->values()
            ->all();
    }

    private function metaCalls(): array
    {
        return Http::recorded(fn (HttpRequest $request) => str_contains($request->url(), 'graph.facebook.com'))->all();
    }

    public function test_old_events_are_pruned(): void
    {
        $this->viewEvent('old-unsent');
        $this->viewEvent('old-sent');
        DB::table('meta_events')->where('event_id', 'old-unsent')->update(['created_at' => now()->subDays(8)]);
        DB::table('meta_events')->where('event_id', 'old-sent')->update(['sent_at' => now()->subDays(2)]);

        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 0])]);
        $this->artisan('meta:send-events')->assertSuccessful();

        // Older than Meta accepts: never sent, just removed.
        Http::assertNothingSent();
        $this->assertSame(0, DB::table('meta_events')->count());
    }
}
