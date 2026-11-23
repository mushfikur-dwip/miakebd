<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\Address;
use App\Models\Product;
use App\Models\User;
use App\Services\MetaConversionsService;
use App\Services\TikTokEventsService;
use App\Support\AnonymousEventHold;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * A guest's checkout and basket events carry the guest once the guest form
 * has said who they are (App\Support\AnonymousEventHold).
 *
 * InitiateCheckout fires as the checkout page opens, before the guest form
 * has asked for a name or a phone number, so its server copy used to reach
 * Meta with nothing but an IP address and the pixel's cookies (matching
 * rated 4.4/10; AddToCart 6.1). Now those copies wait, are filled in with the
 * customer when the guest form is done - under the same event_id, so the
 * browser's copy and this one stay one event - and go out as they were if
 * nobody claims them.
 */
class GuestEventIdentityTest extends TestCase
{
    use RefreshDatabase;

    private const TIKTOK = 'https://business-api.tiktok.com/open_api/v1.3/event/track/';

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.meta_pixel.id'      => '1234567890123456',
            'services.meta_pixel.token'   => 'meta-token',
            'services.tiktok_pixel.id'    => 'DAS4C9RC77U88MSO82I0',
            'services.tiktok_pixel.token' => 'tt-token',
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

    /** What the guest form makes: an is_guest customer and the address it saves. */
    private function guest(): User
    {
        $user = User::create([
            'name' => 'Nusrat Jahan Mim', 'username' => 'nusrat-guest', 'email' => null, 'password' => bcrypt('x'),
            'phone' => '1712345678', 'country_code' => '+880', 'is_guest' => Ask::YES, 'status' => Status::ACTIVE,
        ]);
        $user->assignRole(EnumRole::CUSTOMER);

        Address::create([
            'user_id' => $user->id, 'full_name' => 'Nusrat Jahan Mim', 'phone' => '1712345678', 'country_code' => '+880',
            'country' => 'Bangladesh', 'address' => 'House 7, Road 2', 'state' => 'Gazipur', 'city' => 'Tongi',
        ]);

        return $user;
    }

    private function checkout(string $eventId): void
    {
        $this->withCredentials()
            ->withUnencryptedCookie('_fbp', 'fb.1.1732100000000.987654321')
            ->withServerVariables(['REMOTE_ADDR' => '103.230.104.10'])
            ->postJson('/api/frontend/track', [
                'event' => 'InitiateCheckout', 'event_id' => $eventId,
                'contents' => [['id' => $this->product->id, 'quantity' => 2]],
            ])->assertNoContent();
    }

    private function addToCart(string $eventId): void
    {
        $this->postJson('/api/frontend/track', [
            'event' => 'AddToCart', 'event_id' => $eventId, 'product_id' => $this->product->id,
        ])->assertNoContent();
    }

    private function row(string $table, string $eventId): object
    {
        return DB::table($table)->where('event_id', $eventId)->first();
    }

    private function payload(string $table, string $eventId): array
    {
        return json_decode($this->row($table, $eventId)->payload, true);
    }

    private function fakePlatforms(): void
    {
        Http::fake([
            'graph.facebook.com/*'        => Http::response(['events_received' => 1]),
            'business-api.tiktok.com/*'   => Http::response(['code' => 0, 'message' => 'OK']),
        ]);
    }

    public function test_a_guests_checkout_and_basket_events_wait_for_the_guest_form(): void
    {
        $this->fakePlatforms();

        $this->addToCart('cart-1');
        $this->checkout('chk-1');

        foreach (['meta_events', 'tiktok_events'] as $table) {
            $this->assertFalse((bool) $this->row($table, 'cart-1')->ready, $table);
            $this->assertFalse((bool) $this->row($table, 'chk-1')->ready, $table);
        }

        app(MetaConversionsService::class)->sendPending();
        app(TikTokEventsService::class)->sendPending();
        Http::assertNothingSent();
    }

    /** Only the two events before the guest form wait; the rest go as before. */
    public function test_other_events_and_signed_in_customers_go_at_once(): void
    {
        $this->postJson('/api/frontend/track', [
            'event' => 'ViewContent', 'event_id' => 'view-1', 'product_id' => $this->product->id,
        ])->assertNoContent();
        $this->assertTrue((bool) $this->row('meta_events', 'view-1')->ready);

        Sanctum::actingAs($this->guest());
        $this->checkout('chk-2');

        $this->assertTrue((bool) $this->row('meta_events', 'chk-2')->ready);
        $this->assertTrue((bool) $this->row('tiktok_events', 'chk-2')->ready);
        $this->assertSame(hash('sha256', '8801712345678'), $this->payload('meta_events', 'chk-2')['user_data']['ph']);
    }

    public function test_the_guest_form_fills_the_held_events_in_with_the_customer(): void
    {
        $this->addToCart('cart-3');
        $this->checkout('chk-3');
        $before = $this->payload('meta_events', 'chk-3');

        $guest = $this->guest();
        Sanctum::actingAs($guest);

        $this->withServerVariables(['REMOTE_ADDR' => '103.230.104.99'])
            ->postJson('/api/frontend/track/identify', ['event_ids' => ['cart-3', 'chk-3']])
            ->assertNoContent();

        // Still one row per event, under the browser's id: Meta and TikTok
        // dedupe the browser copy against it, so nothing is counted twice.
        $this->assertSame(2, DB::table('meta_events')->count());
        $this->assertSame(2, DB::table('tiktok_events')->count());

        $meta = $this->payload('meta_events', 'chk-3');
        $user = $meta['user_data'];
        $this->assertTrue((bool) $this->row('meta_events', 'chk-3')->ready);
        $this->assertSame('chk-3', $meta['event_id']);
        $this->assertSame($before['event_time'], $meta['event_time'], 'it happened when the checkout opened');
        $this->assertSame(hash('sha256', '8801712345678'), $user['ph']);
        $this->assertSame(hash('sha256', 'nusrat'), $user['fn']);
        $this->assertSame(hash('sha256', 'jahanmim'), $user['ln']);
        $this->assertSame(hash('sha256', (string) $guest->id), $user['external_id']);
        // The district and its division - never the thana.
        $this->assertSame(hash('sha256', 'gazipur'), $user['ct']);
        $this->assertSame(hash('sha256', 'dhaka'), $user['st']);
        $this->assertStringNotContainsString(hash('sha256', 'tongi'), json_encode($meta));
        // The browser signals are the ones from when the event happened.
        $this->assertSame('fb.1.1732100000000.987654321', $user['fbp']);
        $this->assertSame('103.230.104.10', $user['client_ip_address']);
        $this->assertStringNotContainsString('1712345678', json_encode($meta), 'only ever hashed');

        $this->assertTrue((bool) $this->row('meta_events', 'cart-3')->ready);
        $this->assertSame(hash('sha256', '8801712345678'), $this->payload('meta_events', 'cart-3')['user_data']['ph']);

        $tiktok = $this->payload('tiktok_events', 'chk-3')['user'];
        $this->assertTrue((bool) $this->row('tiktok_events', 'chk-3')->ready);
        $this->assertSame(hash('sha256', '+8801712345678'), $tiktok['phone']);
        $this->assertSame(hash('sha256', (string) $guest->id), $tiktok['external_id']);

        // And they leave with the next batch.
        $this->fakePlatforms();
        $this->assertSame(2, app(MetaConversionsService::class)->sendPending());
        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'graph.facebook.com')
            && collect($request['data'])->every(fn ($event) => ($event['user_data']['ph'] ?? null) === hash('sha256', '8801712345678')));
    }

    /** Identify can only claim AnonymousEventHold events: never a Purchase waiting for its payment. */
    public function test_a_held_purchase_cannot_be_released_by_naming_it(): void
    {
        $meta = app(MetaConversionsService::class);
        $meta->queue('Purchase', 'order-41', [], ['value' => 1095, 'currency' => 'BDT'], null, false);
        app(TikTokEventsService::class)->queue('Purchase', 'order-41', [], ['value' => 1095], null, false);

        Sanctum::actingAs($this->guest());
        $this->postJson('/api/frontend/track/identify', ['event_ids' => ['order-41']])->assertNoContent();

        $this->assertFalse((bool) $this->row('meta_events', 'order-41')->ready);
        $this->assertFalse((bool) $this->row('tiktok_events', 'order-41')->ready);
        $this->assertSame([], $this->payload('meta_events', 'order-41')['user_data']);
    }

    /**
     * Without a session nothing changes - and the answer is never a 401,
     * which would sign the storefront out (services/sessionGuard.js).
     */
    public function test_identify_without_a_session_changes_nothing(): void
    {
        $this->checkout('chk-5');

        $this->postJson('/api/frontend/track/identify', ['event_ids' => ['chk-5']])->assertNoContent();

        $this->assertFalse((bool) $this->row('meta_events', 'chk-5')->ready);
        $this->assertArrayNotHasKey('ph', $this->payload('meta_events', 'chk-5')['user_data']);
    }

    public function test_identify_takes_event_ids_only(): void
    {
        Sanctum::actingAs($this->guest());

        $this->postJson('/api/frontend/track/identify', [])->assertStatus(422);
        $this->postJson('/api/frontend/track/identify', ['event_ids' => ['bad id; drop table']])->assertStatus(422);
        $this->postJson('/api/frontend/track/identify', ['event_ids' => array_map(fn ($i) => 'e-' . $i, range(1, 21))])->assertStatus(422);
    }

    /** An event that already went, or never waited, is left exactly as it was. */
    public function test_events_not_held_are_left_alone(): void
    {
        $this->postJson('/api/frontend/track', [
            'event' => 'ViewContent', 'event_id' => 'view-6', 'product_id' => $this->product->id,
        ])->assertNoContent();
        $before = $this->payload('meta_events', 'view-6');

        Sanctum::actingAs($this->guest());
        $this->postJson('/api/frontend/track/identify', ['event_ids' => ['view-6', 'no-such-event']])->assertNoContent();

        $this->assertSame($before, $this->payload('meta_events', 'view-6'));
        $this->assertSame(1, DB::table('meta_events')->count());
    }

    /** Someone who leaves at the guest form is still a checkout: it goes out as it was. */
    public function test_unclaimed_events_go_out_as_they_were_after_the_hold(): void
    {
        $this->fakePlatforms();
        $this->checkout('chk-7');

        $this->travel(AnonymousEventHold::MINUTES - 1)->minutes();
        $this->assertSame(0, app(MetaConversionsService::class)->sendPending());
        $this->assertSame(0, app(TikTokEventsService::class)->sendPending());
        Http::assertNothingSent();

        $this->travel(2)->minutes();
        $this->assertSame(1, app(MetaConversionsService::class)->sendPending());
        $this->assertSame(1, app(TikTokEventsService::class)->sendPending());

        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'graph.facebook.com')
            && $request['data'][0]['event_id'] === 'chk-7'
            && !isset($request['data'][0]['user_data']['ph'])
            && $request['data'][0]['user_data']['fbp'] === 'fb.1.1732100000000.987654321');
        Http::assertSent(fn (HttpRequest $request) => $request->url() === self::TIKTOK && $request['data'][0]['event_id'] === 'chk-7');
    }

    /** The per-minute command releases them too, not only a direct call. */
    public function test_the_send_command_lets_unclaimed_events_go(): void
    {
        $this->fakePlatforms();
        $this->checkout('chk-8');
        $this->travel(AnonymousEventHold::MINUTES + 1)->minutes();

        $this->artisan('meta:send-events')->assertSuccessful();
        $this->artisan('tiktok:send-events')->assertSuccessful();

        $this->assertNotNull($this->row('meta_events', 'chk-8')->sent_at);
        $this->assertNotNull($this->row('tiktok_events', 'chk-8')->sent_at);
    }

    /** A Purchase waiting for its payment is never let go by the hold's clock. */
    public function test_the_hold_clock_never_releases_a_purchase(): void
    {
        app(MetaConversionsService::class)->queue('Purchase', 'order-42', [], ['value' => 1095, 'currency' => 'BDT'], null, false);

        $this->travel(AnonymousEventHold::MINUTES + 60)->minutes();
        app(MetaConversionsService::class)->releaseUnclaimed();

        $this->assertFalse((bool) $this->row('meta_events', 'order-42')->ready);
    }
}
