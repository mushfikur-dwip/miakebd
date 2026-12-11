<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\PosPaymentMethod;
use App\Enums\Role as EnumRole;
use App\Enums\Source;
use App\Enums\Status;
use App\Events\SendLowStockTelegram;
use App\Events\SendOrderMail;
use App\Events\SendOrderPush;
use App\Events\SendOrderSms;
use App\Events\SendPosOrderSms;
use App\Events\SendPosOrderTelegram;
use App\Http\Middleware\CaptureMetaClickIds;
use App\Http\Middleware\CaptureTikTokClickId;
use App\Http\Middleware\QueueLandingEvents;
use App\Http\Resources\OrderDetailsResource;
use App\Libraries\AppLibrary;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\PosReceiptLink;
use App\Models\Product;
use App\Models\Stock;
use App\Models\User;
use App\Support\PosReceipt;
use App\Support\ScheduleFallback;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The private receipt page a till sale's SMS links to (App\Support\PosReceipt).
 *
 * Nobody can work out anyone else's address, and the address alone opens
 * nothing: it leads to a lock that asks for the last four digits of the
 * number the SMS went to, and five wrong answers close the link for good.
 * It opens for three days, then destroys itself - the sale and the record
 * that a link was sent stay.
 */
class PosReceiptLinkTest extends TestCase
{
    use RefreshDatabase;

    private const CLOSED = 'This receipt link is closed';

    /** A customer's phone. The test client's own name reads as a robot, and robots are not counted. */
    private const PHONE = 'Mozilla/5.0 (Linux; Android 14; SM-A155F) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36';

    private Outlet $ramc;
    private Product $essence;
    private Product $sunscreen;
    private User $customer;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([SendPosOrderSms::class, SendPosOrderTelegram::class, SendOrderMail::class,
            SendOrderSms::class, SendOrderPush::class, SendLowStockTelegram::class]);

        Settings::group('company')->set([
            'company_name'         => 'Suglow',
            'company_calling_code' => '+880',
            'company_phone'        => '1700000000',
            'company_address'      => 'Level 1, RAMC Shopping Complex, Rangpur',
        ]);

        $this->ramc = Outlet::create([
            'name' => 'RAMC', 'email' => 'ramc@example.test', 'phone' => '01700000001', 'city' => 'Rangpur',
            'state' => 'Rangpur', 'zip_code' => '5400', 'address' => 'Shop 52, RAMC Shopping Complex', 'status' => Status::ACTIVE,
        ]);
        $this->essence   = $this->product('COSRX Advanced Snail 96 Mucin Power Essence', 1300);
        $this->sunscreen = $this->product('Beauty of Joseon Relief Sun SPF50+', 1450);
        $this->customer  = $this->person('Fatema Begum', ['phone' => '1712345678', 'country_code' => '+880']);

        $this->withHeader('User-Agent', self::PHONE);
    }

    private function product(string $name, int $price): Product
    {
        $n = ++$this->sequence;

        return Product::create([
            'name' => $name, 'slug' => 'product-' . $n, 'sku' => 'SKU' . $n, 'status' => Status::ACTIVE,
            'can_purchasable' => Ask::YES, 'buying_price' => $price - 200, 'selling_price' => $price, 'variation_price' => $price,
        ]);
    }

    private function person(string $name, array $attributes = []): User
    {
        $n = ++$this->sequence;

        return User::create($attributes + [
            'name' => $name, 'username' => 'person' . $n, 'email' => 'person' . $n . '@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
    }

    /**
     * A till sale with its lines, as OrderService::posOrderStore leaves it:
     * each line is a stock row holding MINUS the quantity sold.
     *
     * @param array<int, array{0: Product, 1: int}>|null $lines
     */
    private function sale(?array $lines = null, ?User $customer = null): Order
    {
        $lines ??= [[$this->essence, 2], [$this->sunscreen, 1]];
        $total   = array_sum(array_map(fn (array $line) => $line[0]->selling_price * $line[1], $lines));

        $order = Order::create([
            'order_serial_no'    => '131126' . (1000 + ++$this->sequence),
            'user_id'            => ($customer ?? $this->customer)->id,
            'outlet_id'          => $this->ramc->id,
            'subtotal'           => $total,
            'tax'                => 0,
            'discount'           => 0,
            'total'              => $total,
            'order_type'         => OrderType::POS,
            'source'             => Source::POS,
            'order_datetime'     => now()->format('Y-m-d H:i:s'),
            'status'             => OrderStatus::CONFIRMED,
            'payment_status'     => PaymentStatus::PAID,
            'pos_payment_method' => PosPaymentMethod::CASH,
            'active'             => Ask::YES,
        ]);

        foreach ($lines as [$product, $quantity]) {
            Stock::create([
                'product_id' => $product->id, 'outlet_id' => $this->ramc->id, 'model_type' => Order::class,
                'model_id' => $order->id, 'item_type' => Product::class, 'item_id' => $product->id,
                'quantity' => -$quantity, 'price' => $product->selling_price, 'discount' => 0, 'tax' => 0,
                'subtotal' => $product->selling_price * $quantity, 'total' => $product->selling_price * $quantity,
                'status' => Status::ACTIVE,
            ]);
        }

        return $order;
    }

    /** The address in the SMS, as the path a browser asks this site for. */
    private function path(Order $order): string
    {
        [, $url] = PosReceipt::issue($order, '+8801712345678');

        return (string) parse_url($url, PHP_URL_PATH);
    }

    private function token(string $path): string
    {
        return substr($path, strlen('/r/'));
    }

    /**
     * What the customer does: opens the link, then types the last four
     * digits of the number its SMS came to (+880 1712 34 5678).
     */
    private function unlock(string $path, string $digits = '5678'): TestResponse
    {
        return $this->post($path, ['digits' => $digits]);
    }

    // ---- the link ---------------------------------------------------------

    public function test_a_link_ends_in_sixteen_random_characters_and_no_two_are_alike(): void
    {
        $order = $this->sale();

        $tokens = [];
        for ($i = 0; $i < 25; $i++) {
            [, $url] = PosReceipt::issue($order, '+8801712345678');

            $this->assertStringStartsWith(rtrim(config('app.url'), '/') . '/r/', $url);
            $tokens[] = $token = substr($url, strrpos($url, '/') + 1);
            // Letters and digits only, so no SMS app cuts the link short; no
            // vowels, so chance never spells a word in a customer's message.
            $this->assertMatchesRegularExpression('/^[2-9BCDFGHJKMNPQRSTVWXYZbcdfghjkmnpqrstvwxyz]{16}$/', $token);
            // Nothing to count up from: the invoice number is not in it.
            $this->assertStringNotContainsString($order->order_serial_no, $url);
        }

        $this->assertCount(25, array_unique($tokens));
    }

    public function test_the_secret_itself_is_never_stored_only_a_fingerprint_of_it(): void
    {
        $token = $this->token($this->path($this->sale()));

        $row = (array) DB::table('pos_receipt_links')->first();

        foreach ($row as $column => $value) {
            $this->assertStringNotContainsString($token, (string) $value, "the secret sits in `{$column}`");
        }
        // Keyed with the site's own secret: a copy of the table alone cannot
        // be searched for a working link.
        $this->assertSame(hash_hmac('sha256', 'pos-receipt|' . $token, (string) config('app.key')), $row['token_hash']);
        $this->assertNotSame(hash('sha256', $token), $row['token_hash']);
    }

    public function test_a_link_lives_for_three_days_from_the_moment_it_is_made(): void
    {
        $this->travelTo('2026-11-13 19:47:00');

        [$link] = PosReceipt::issue($this->sale(), '+8801712345678');

        $this->assertSame('2026-11-16 19:47:00', $link->fresh()->expires_at->format('Y-m-d H:i:s'));
        $this->assertSame('+8801712345678', $link->fresh()->phone);
        $this->assertNull($link->fresh()->destroyed_at);
    }

    // ---- the page ---------------------------------------------------------

    public function test_the_link_opens_the_receipt_with_every_product_and_its_quantity(): void
    {
        $this->travelTo('2026-11-13 19:47:00');
        $order = $this->sale();

        $this->unlock($this->path($order))
            ->assertOk()
            ->assertSee('Suglow')
            ->assertSee('#' . $order->order_serial_no)
            ->assertSee('13 Nov 2026')
            ->assertSee('07:47 PM')
            ->assertSee('COSRX Advanced Snail 96 Mucin Power Essence')
            ->assertSee('2 × ' . AppLibrary::currencyAmountFormat(1300))
            ->assertSee(AppLibrary::currencyAmountFormat(2600))
            ->assertSee('Beauty of Joseon Relief Sun SPF50+')
            ->assertSee('1 × ' . AppLibrary::currencyAmountFormat(1450))
            ->assertSee(AppLibrary::currencyAmountFormat(4050))
            ->assertSee('Cash')
            // When it closes, so the customer knows to save it if they need it.
            ->assertSee('16 Nov 2026');
    }

    public function test_the_receipt_keeps_the_customers_contact_details_off_the_page(): void
    {
        $this->customer->addresses()->create([
            'full_name' => 'Fatema Begum', 'email' => 'fatema@example.test', 'country_code' => '+880', 'phone' => '1712345678',
            'country' => 'Bangladesh', 'address' => 'House 9, Dhap, Rangpur', 'state' => 'Rangpur', 'city' => 'Rangpur',
            'zip_code' => '5400',
        ]);

        $this->unlock($this->path($this->sale()))
            ->assertOk()
            ->assertDontSee('1712345678')
            ->assertDontSee($this->customer->email)
            ->assertDontSee('House 9');
    }

    public function test_a_link_shows_its_own_sale_and_never_another(): void
    {
        $hers = $this->sale([[$this->essence, 2]]);
        $his  = $this->sale([[$this->sunscreen, 1]], $this->person('Karim', ['phone' => '1811111111', 'country_code' => '+880']));

        $this->unlock($this->path($hers))
            ->assertOk()
            ->assertSee('COSRX Advanced Snail 96 Mucin Power Essence')
            ->assertSee('#' . $hers->order_serial_no)
            ->assertDontSee('Beauty of Joseon Relief Sun SPF50+')
            ->assertDontSee($his->order_serial_no)
            ->assertDontSee('Karim');
    }

    public function test_a_guessed_or_altered_link_opens_nothing(): void
    {
        $path  = $this->path($this->sale());
        $token = $this->token($path);

        // One character changed, and one of the right shape made up whole.
        $altered = substr($token, 0, 15) . ($token[15] === 'B' ? 'C' : 'B');

        foreach (['/r/' . $altered, '/r/BCDFGHJKMNPQRSTV', '/r/' . $token . 'x', '/r/' . substr($token, 0, 15)] as $guess) {
            $this->get($guess)
                ->assertNotFound()
                ->assertSee(self::CLOSED)
                ->assertDontSee('name="digits"', false)
                ->assertDontSee('COSRX');
            $this->unlock($guess)->assertNotFound()->assertSee(self::CLOSED)->assertDontSee('COSRX');
        }
    }

    public function test_the_link_still_opens_in_the_last_second_of_its_three_days(): void
    {
        $this->travelTo('2026-11-13 19:47:00');
        $path = $this->path($this->sale());

        $this->travelTo('2026-11-16 19:46:59');

        $this->unlock($path)->assertOk()->assertSee('COSRX Advanced Snail 96 Mucin Power Essence');
    }

    public function test_after_three_days_the_link_destroys_itself_and_the_sale_stays_on_record(): void
    {
        $this->travelTo('2026-11-13 19:47:00');
        $order = $this->sale();
        $path  = $this->path($order);

        $this->travelTo('2026-11-16 19:47:00');

        $this->get($path)->assertNotFound()->assertSee(self::CLOSED)->assertDontSee('COSRX');
        $this->unlock($path)->assertNotFound()->assertSee(self::CLOSED)->assertDontSee('COSRX');

        $link = PosReceiptLink::where('order_id', $order->id)->firstOrFail();
        $this->assertNull($link->token_hash, 'the fingerprint is erased: this link can never open again');
        $this->assertSame('2026-11-16 19:47:00', $link->destroyed_at->format('Y-m-d H:i:s'));
        // The history: the sale, its lines and the record that a link went out.
        $this->assertNotNull(Order::find($order->id));
        $this->assertSame(2, $order->orderProducts()->count());
        $this->assertSame('+8801712345678', $link->phone);
    }

    public function test_the_hourly_sweep_destroys_every_link_past_its_three_days_and_no_other(): void
    {
        $this->travelTo('2026-11-13 10:00:00');
        $old     = $this->sale();
        $oldPath = $this->path($old);

        $this->travelTo('2026-11-15 10:00:00');
        $fresh     = $this->sale();
        $freshPath = $this->path($fresh);

        $this->travelTo('2026-11-16 10:30:00');

        $this->artisan('receipts:destroy-expired')
            ->expectsOutput('Destroyed 1 expired receipt link(s).')
            ->assertSuccessful();

        $gone = PosReceiptLink::where('order_id', $old->id)->firstOrFail();
        $this->assertNull($gone->token_hash);
        $this->assertNotNull($gone->destroyed_at);
        $this->get($oldPath)->assertNotFound();

        $this->assertNull(PosReceiptLink::where('order_id', $fresh->id)->firstOrFail()->destroyed_at);
        $this->unlock($freshPath)->assertOk()->assertSee('COSRX Advanced Snail 96 Mucin Power Essence');

        // Nobody opened the old one, and the sweep did not need them to.
        $this->assertSame(2, PosReceiptLink::count(), 'destroyed links stay as history');
    }

    public function test_a_destroyed_link_stays_shut_even_inside_its_three_days(): void
    {
        $order = $this->sale();
        $path  = $this->path($order);

        PosReceipt::destroy(PosReceiptLink::where('order_id', $order->id)->firstOrFail());

        $this->get($path)->assertNotFound()->assertSee(self::CLOSED);
    }

    public function test_every_opening_is_counted_for_the_history(): void
    {
        $this->travelTo('2026-11-13 19:47:00');
        $order = $this->sale();
        $path  = $this->path($order);

        $link = PosReceiptLink::where('order_id', $order->id)->firstOrFail();
        $this->assertSame(0, (int) $link->open_count);
        $this->assertNull($link->first_opened_at);

        $this->travelTo('2026-11-13 20:00:00');
        // Reaching the lock is not opening the receipt ...
        $this->get($path)->assertOk();
        $this->assertSame(0, (int) $link->fresh()->open_count);
        // ... the right digits are.
        $this->unlock($path)->assertOk();
        $this->travelTo('2026-11-14 09:15:00');
        $this->unlock($path)->assertOk();

        $link->refresh();
        $this->assertSame(2, (int) $link->open_count);
        $this->assertSame('2026-11-13 20:00:00', $link->first_opened_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-14 09:15:00', $link->last_opened_at->format('Y-m-d H:i:s'));
    }

    public function test_a_reversed_sale_is_shown_as_cancelled_not_as_a_valid_receipt(): void
    {
        $order = $this->sale();
        $path  = $this->path($order);

        $order->status = OrderStatus::CANCELED;
        $order->save();

        $this->unlock($path)
            ->assertOk()
            ->assertSee('This sale was cancelled')
            ->assertSee('COSRX Advanced Snail 96 Mucin Power Essence');
    }

    public function test_a_full_stop_an_sms_app_swallowed_into_the_link_still_opens_it(): void
    {
        $path = $this->path($this->sale());

        $this->get($path . '.')->assertOk()->assertSee('name="digits"', false);
        $this->unlock($path . '.')->assertOk()->assertSee('COSRX Advanced Snail 96 Mucin Power Essence');
        $this->unlock($path . ',')->assertOk();
    }

    public function test_nothing_under_the_receipt_address_falls_through_to_the_shops_own_pages(): void
    {
        // The shop's pages carry the ad pixels, which report the address they
        // are on. A receipt address must never get there, whatever follows it.
        foreach (['/r/hello', '/r/a/b/c', '/r/' . str_repeat('B', 64), '/r/%3Cscript%3E'] as $stray) {
            $response = $this->get($stray);

            $response->assertNotFound()->assertSee(self::CLOSED);
            $this->assertStringNotContainsString('<script', $response->getContent(), $stray);
            $this->assertStringNotContainsString('build/assets', $response->getContent(), $stray);
        }
    }

    public function test_the_page_is_private_uncached_and_tells_nobody_its_address(): void
    {
        $path   = $this->path($this->sale());
        $lock   = $this->get($path)->assertOk();
        $open   = $this->unlock($path)->assertOk();
        $wrong  = $this->unlock($path, '0000')->assertStatus(422);
        $closed = $this->get('/r/BCDFGHJKMNPQRSTV')->assertNotFound();

        foreach ([$lock, $open, $wrong, $closed] as $response) {
            $cache = (string) $response->headers->get('Cache-Control');
            $this->assertStringContainsString('no-store', $cache);
            $this->assertStringContainsString('private', $cache);

            $this->assertStringContainsString('noindex', (string) $response->headers->get('X-Robots-Tag'));
            // Not even the site's own name goes out with a tap on a link here.
            $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));

            $policy = (string) $response->headers->get('Content-Security-Policy');
            $this->assertStringContainsString("default-src 'none'", $policy);
            $this->assertStringContainsString("frame-ancestors 'none'", $policy);
            $this->assertStringNotContainsString('script-src', $policy, 'no script may run on a receipt');
            $this->assertStringNotContainsString("frame-ancestors 'self'", $policy);

            $this->assertSame([], $response->headers->getCookies(), 'a receipt sets no cookie');

            $html = $response->getContent();
            $this->assertStringNotContainsString('<script', $html);
            $this->assertStringNotContainsString('<iframe', $html);
            $this->assertStringNotContainsString('<link', $html, 'no stylesheet, font or icon is fetched from anywhere');
            $this->assertDoesNotMatchRegularExpression('/\ssrc\s*=/i', $html, 'nothing is loaded from another address');
            $this->assertStringContainsString('name="robots" content="noindex', $html);
            $this->assertStringContainsString('name="referrer" content="no-referrer"', $html);
        }
    }

    public function test_the_page_runs_none_of_the_shops_session_or_ad_tracking(): void
    {
        $route   = Route::getRoutes()->match(Request::create('/r/BCDFGHJKMNPQRSTV', 'GET'));
        $running = app('router')->gatherRouteMiddleware($route);

        $this->assertSame('pos.receipt', $route->getName());

        foreach ([QueueLandingEvents::class, CaptureMetaClickIds::class, CaptureTikTokClickId::class,
            StartSession::class, EncryptCookies::class] as $never) {
            $this->assertNotContains($never, $running, $never . ' runs on the receipt page');
        }

        // The lock's form posts to the same address, and stays just as bare.
        $lock    = Route::getRoutes()->match(Request::create('/r/BCDFGHJKMNPQRSTV', 'POST'));
        $running = app('router')->gatherRouteMiddleware($lock);

        $this->assertSame('pos.receipt.unlock', $lock->getName());

        foreach ([QueueLandingEvents::class, CaptureMetaClickIds::class, CaptureTikTokClickId::class,
            StartSession::class, EncryptCookies::class] as $never) {
            $this->assertNotContains($never, $running, $never . ' runs on the receipt lock');
        }
    }

    public function test_the_page_stays_outside_the_shop_when_the_routes_are_cached_as_on_the_live_site(): void
    {
        $path = $this->path($this->sale());

        // What `php artisan route:cache` does on every deploy.
        $routes = Route::getRoutes();
        foreach ($routes as $route) {
            $route->prepareForSerialization();
        }
        app('router')->setCompiledRoutes($routes->compile());

        $route   = Route::getRoutes()->match(Request::create($path, 'GET'));
        $running = app('router')->gatherRouteMiddleware($route);

        $this->assertSame('pos.receipt', $route->getName());
        foreach ([QueueLandingEvents::class, CaptureMetaClickIds::class, CaptureTikTokClickId::class,
            StartSession::class, EncryptCookies::class] as $never) {
            $this->assertNotContains($never, $running, $never . ' runs on the receipt page once routes are cached');
        }
        $this->assertContains(\Illuminate\Routing\Middleware\ThrottleRequests::class . ':receipt-page', $running);

        $posted = app('router')->gatherRouteMiddleware(Route::getRoutes()->match(Request::create($path, 'POST')));
        foreach ([StartSession::class, EncryptCookies::class, \App\Http\Middleware\VerifyCsrfToken::class] as $never) {
            $this->assertNotContains($never, $posted, $never . ' runs on the receipt lock once routes are cached');
        }
        $this->assertContains(\Illuminate\Routing\Middleware\ThrottleRequests::class . ':receipt-unlock', $posted);

        $this->get($path)->assertOk()->assertSee('name="digits"', false)->assertDontSee('COSRX');
        $response = $this->unlock($path)->assertOk()->assertSee('COSRX Advanced Snail 96 Mucin Power Essence');
        $this->assertSame([], $response->headers->getCookies());
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));

        $this->get('/r/BCDFGHJKMNPQRSTV')->assertNotFound()->assertSee(self::CLOSED);

        // The fallback is a closure, stored in the cache as text and rebuilt:
        // its guard for odd shapes must come back with it.
        $odd = $this->get(rtrim((string) config('app.url'), '/') . '/R/' . $this->token($path));
        $odd->assertNotFound()->assertSee(self::CLOSED);
        $this->assertStringNotContainsString('<script', $odd->getContent());
    }

    public function test_one_machine_cannot_hammer_the_page(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->get('/r/BCDFGHJKMNPQRSTV')->assertNotFound();
        }

        $this->get('/r/BCDFGHJKMNPQRSTV')->assertStatus(429);
    }

    public function test_the_sweep_runs_every_hour_and_from_page_views_when_the_cron_is_down(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'receipts:destroy-expired'));

        $this->assertCount(1, $events);
        $this->assertSame('0 * * * *', $events->first()->expression);

        $tasks = ScheduleFallback::tasks();
        $this->assertArrayHasKey('receipt-links', $tasks);
        $this->assertSame(3600, $tasks['receipt-links'][0]);
    }

    public function test_the_shops_exchange_and_refund_footer_is_not_printed_on_the_receipt_page(): void
    {
        // The paper receipt prints Settings > Site > "Receipt footer text".
        // The page leaves it out (owner, 2026-11-14).
        Settings::group('site')->set(['site_receipt_footer' => "Exchange within 3 days with this receipt.\nNo cash refund."]);

        $this->unlock($this->path($this->sale()))
            ->assertOk()
            ->assertSee('COSRX Advanced Snail 96 Mucin Power Essence')
            ->assertDontSee('Exchange within 3 days')
            ->assertDontSee('No cash refund')
            ->assertDontSee('refund')
            ->assertDontSee('xchange');
    }

    public function test_a_receipt_address_in_any_odd_shape_still_never_gets_the_shops_page(): void
    {
        // "/R/..." or "//r/..." is not the address in the SMS, so it opens
        // nothing - but it carries a real secret, and the shop's own 404 page
        // would hand that to the ad pixels. It gets this page's answer instead.
        $token = $this->token($this->path($this->sale()));
        $site  = rtrim((string) config('app.url'), '/');

        foreach ([$site . '/R/' . $token, $site . '//r/' . $token, $site . '/R//' . $token, $site . '///r/' . $token . '.'] as $odd) {
            $response = $this->get($odd);

            $response->assertNotFound()->assertSee(self::CLOSED)->assertDontSee('COSRX');
            $this->assertStringNotContainsString('<script', $response->getContent(), $odd);
            $this->assertStringNotContainsString('build/assets', $response->getContent(), $odd);
        }
    }

    public function test_a_link_preview_robot_is_not_counted_as_the_customer_opening_it(): void
    {
        $order = $this->sale();
        $path  = $this->path($order);
        $link  = fn () => PosReceiptLink::where('order_id', $order->id)->firstOrFail();

        // What fetches a link by itself when an SMS is forwarded into a chat.
        foreach (['facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)', 'WhatsApp/2.23.20.0 A',
            'TelegramBot (like TwitterBot)', 'curl/8.4.0', ''] as $robot) {
            // It reaches the lock and nothing of the sale - there is no
            // receipt in it to preview.
            $this->withHeader('User-Agent', $robot)->get($path)->assertOk()->assertDontSee('COSRX');
        }

        $this->assertSame(0, (int) $link()->open_count);
        $this->assertNull($link()->first_opened_at);

        $this->withHeader('User-Agent', self::PHONE)->get($path)->assertOk();
        $this->assertSame(0, (int) $link()->open_count, 'the lock alone is not an opening');

        // Whoever answers the lock has both keys: that is the opening.
        $this->withHeader('User-Agent', self::PHONE)->post($path, ['digits' => '5678'])->assertOk();

        $this->assertSame(1, (int) $link()->open_count);
    }

    /** The database dropping out for a moment, as this host's does now and then. */
    private function databaseFailsOnReceiptLinks(): void
    {
        DB::beforeExecuting(function (string $query) {
            if (str_contains($query, 'pos_receipt_links')) {
                throw new \RuntimeException('SQLSTATE[HY000] [2002] The database went away.');
            }
        });
    }

    public function test_a_failure_while_opening_asks_the_customer_to_try_again_and_writes_no_secret_to_the_log(): void
    {
        $path  = $this->path($this->sale());
        $token = $this->token($path);

        // The real log file format, stack traces included, into a file of its own.
        $log = tempnam(sys_get_temp_dir(), 'receipt-log');
        config(['logging.default' => 'single', 'logging.channels.single.path' => $log]);
        Log::swap(new \Illuminate\Log\LogManager($this->app));

        $this->databaseFailsOnReceiptLinks();

        try {
            $response = $this->get($path);
            $written  = (string) file_get_contents($log);
        } finally {
            @unlink($log);
        }

        // Not "closed": the link is still good, and saying otherwise would
        // send the customer away from a receipt that opens a minute later.
        $response->assertStatus(503)
            ->assertSee('cannot be shown right now')
            ->assertDontSee(self::CLOSED)
            ->assertDontSee('COSRX');
        $this->assertSame('60', $response->headers->get('Retry-After'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        $this->assertSame([], $response->headers->getCookies());

        // The failure is on record ...
        $this->assertStringContainsString('Receipt page failed', $written);
        $this->assertStringContainsString('The database went away', $written);
        // ... without the secret: PHP prints the first 15 characters of every
        // text argument in a stack trace, and the secret is 16 long.
        for ($i = 0; $i <= 8; $i++) {
            $this->assertStringNotContainsString(substr($token, $i, 8), $written, 'part of the secret reached the log');
        }
        $this->assertStringNotContainsString('[stacktrace]', $written);
    }

    public function test_the_secret_is_left_out_of_any_stack_trace_it_is_part_of(): void
    {
        if (filter_var(ini_get('zend.exception_ignore_args'), FILTER_VALIDATE_BOOLEAN)) {
            $this->markTestSkipped('This PHP already leaves every argument out of stack traces.');
        }

        $token = $this->token($this->path($this->sale()));
        $this->databaseFailsOnReceiptLinks();

        try {
            PosReceipt::find($token);
            $this->fail('The database failure did not reach the caller.');
        } catch (\RuntimeException $exception) {
            $trace = $exception->getTraceAsString();

            $this->assertStringContainsString('PosReceipt', $trace, 'the trace does pass through the link code');
            for ($i = 0; $i <= 8; $i++) {
                $this->assertStringNotContainsString(substr($token, $i, 8), $trace, 'part of the secret is in the stack trace');
            }
        }
    }

    // ---- the lock: the link alone opens nothing ----------------------------

    /** The page without its style block, whose random nonce could spell anything. */
    private function words(TestResponse $response): string
    {
        return (string) preg_replace('#<style.*?</style>#s', '', $response->getContent());
    }

    public function test_the_link_alone_shows_a_lock_and_nothing_of_the_sale(): void
    {
        $order = $this->sale();

        $response = $this->get($this->path($order))->assertOk()
            // The owner's wording (2026-12-05): "apner mobile number er last 4 digit din".
            ->assertSee('Enter the last 4 digits of your mobile number.')
            ->assertSee('আপনার মোবাইল নম্বরের শেষ ৪ ডিজিট দিন।')
            ->assertDontSee('this SMS was sent to')
            ->assertSee('name="digits"', false)
            ->assertSee('method="post"', false);

        $words = $this->words($response);
        foreach (['COSRX', 'Beauty of Joseon', $order->order_serial_no, 'Fatema', '4050', '2600',
            // Not a digit of the number it is waiting for.
            '5678', '1712'] as $private) {
            $this->assertStringNotContainsString($private, $words, "the lock gives away \"{$private}\"");
        }

        $link = PosReceiptLink::where('order_id', $order->id)->firstOrFail();
        $this->assertSame(0, (int) $link->open_count, 'looking at the lock is not opening the receipt');
        $this->assertNull($link->first_opened_at);
    }

    public function test_the_last_four_digits_of_the_customers_number_open_the_receipt(): void
    {
        $order = $this->sale();

        $this->unlock($this->path($order), '5678')
            ->assertOk()
            ->assertSee('#' . $order->order_serial_no)
            ->assertSee('COSRX Advanced Snail 96 Mucin Power Essence');
    }

    public function test_wrong_digits_show_nothing_and_say_how_many_tries_are_left(): void
    {
        $order = $this->sale();
        $path  = $this->path($order);

        $this->unlock($path, '1234')
            ->assertStatus(422)
            ->assertSee('does not match')
            ->assertSee('4 tries left')
            ->assertSee('name="digits"', false)
            ->assertDontSee('COSRX')
            ->assertDontSee($order->order_serial_no);

        $link = PosReceiptLink::where('order_id', $order->id)->firstOrFail();
        $this->assertSame(1, (int) $link->wrong_tries);
        $this->assertSame(0, (int) $link->open_count);

        // A slip is forgiven: the right digits still open it.
        $this->unlock($path)->assertOk()->assertSee('COSRX Advanced Snail 96 Mucin Power Essence');
    }

    public function test_five_wrong_tries_lock_the_link_for_good(): void
    {
        $this->travelTo('2026-11-13 20:00:00');
        $order = $this->sale();
        $path  = $this->path($order);

        foreach (['0000', '1111', '2222', '3333'] as $guess) {
            $this->unlock($path, $guess)->assertStatus(422);
        }
        $this->unlock($path, '4444')
            ->assertNotFound()
            ->assertSee('This receipt link is locked')
            ->assertDontSee('COSRX');

        // Not even the right digits open it now.
        $this->unlock($path)->assertNotFound()->assertSee(self::CLOSED)->assertDontSee('COSRX');
        $this->get($path)->assertNotFound()->assertSee(self::CLOSED);

        $link = PosReceiptLink::where('order_id', $order->id)->firstOrFail();
        $this->assertNull($link->token_hash, 'the fingerprint is erased: this link can never open again');
        $this->assertSame(5, (int) $link->wrong_tries);
        $this->assertSame('2026-11-13 20:00:00', $link->locked_at->format('Y-m-d H:i:s'));
        $this->assertSame(PosReceiptLink::LOCKED, $link->state());
        $this->assertNotNull(Order::find($order->id), 'the sale stays on record');
    }

    public function test_digits_typed_on_a_bangla_keyboard_open_it_too(): void
    {
        $this->unlock($this->path($this->sale()), '৫৬৭৮')
            ->assertOk()
            ->assertSee('COSRX Advanced Snail 96 Mucin Power Essence');
    }

    public function test_anything_that_is_not_four_digits_is_asked_again_without_using_up_a_try(): void
    {
        $order = $this->sale();
        $path  = $this->path($order);

        foreach (['', '567', '56789', 'abcd', '56 78x'] as $typed) {
            $this->unlock($path, $typed)->assertStatus(422)->assertSee('exactly 4 digits')->assertDontSee('COSRX');
        }
        // A list where the digits belong is not a guess either.
        $this->post($path, ['digits' => ['5678']])->assertStatus(422)->assertDontSee('COSRX');

        $this->assertSame(0, (int) PosReceiptLink::where('order_id', $order->id)->firstOrFail()->wrong_tries);
    }

    public function test_a_link_with_no_number_on_record_can_never_be_opened(): void
    {
        [, $url] = PosReceipt::issue($this->sale());
        $path    = (string) parse_url($url, PHP_URL_PATH);

        $this->get($path)->assertNotFound()->assertSee(self::CLOSED);
        $this->unlock($path, '0000')->assertNotFound()->assertDontSee('COSRX');
    }

    public function test_one_machine_cannot_keep_guessing_digits(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->unlock('/r/BCDFGHJKMNPQRSTV', '0000')->assertNotFound();
        }

        $this->unlock('/r/BCDFGHJKMNPQRSTV', '0000')->assertStatus(429);
    }

    public function test_the_lock_sends_its_digits_only_to_its_own_address_and_leaves_nothing_on_the_phone(): void
    {
        $path = $this->path($this->sale());

        $lock = $this->get($path)->assertOk();
        $this->assertStringContainsString("form-action 'self'", (string) $lock->headers->get('Content-Security-Policy'));
        // The form names no address: it posts back to the one it is on.
        $this->assertDoesNotMatchRegularExpression('/<form[^>]*\saction\s*=/i', $lock->getContent());
        $this->assertSame([], $lock->headers->getCookies());

        $receipt = $this->unlock($path)->assertOk();
        $this->assertStringContainsString("form-action 'none'", (string) $receipt->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('<form', $receipt->getContent());
        $this->assertSame([], $receipt->headers->getCookies(), 'opening it leaves nothing on the phone');
        $this->assertStringContainsString('no-store', (string) $receipt->headers->get('Cache-Control'));
    }

    public function test_the_sale_page_says_how_many_wrong_numbers_were_typed_and_when_they_locked_the_link(): void
    {
        $owner = $this->owner();

        $this->travelTo('2026-11-13 20:00:00');
        $order = $this->sale();
        $path  = $this->path($order);
        PosReceiptLink::where('order_id', $order->id)->firstOrFail()->forceFill(['sent_at' => now()])->save();

        $this->unlock($path, '0000')->assertStatus(422);

        Sanctum::actingAs($owner);
        $one = $this->getJson('/api/admin/pos-order/show/' . $order->id)->assertOk();
        $one->assertJsonPath('data.receipt_links.0.state', 'open');
        $one->assertJsonPath('data.receipt_links.0.wrong_tries', 1);
        $one->assertJsonPath('data.receipt_links.0.locked_at', null);

        foreach (['1111', '2222', '3333', '4444'] as $guess) {
            $this->unlock($path, $guess);
        }

        $after = $this->getJson('/api/admin/pos-order/show/' . $order->id)->assertOk();
        $after->assertJsonPath('data.receipt_links.0.state', 'locked');
        $after->assertJsonPath('data.receipt_links.0.wrong_tries', 5);
        $after->assertJsonPath('data.receipt_links.0.locked_at', AppLibrary::datetime('2026-11-13 20:00:00'));
        $after->assertJsonPath('data.receipt_links.0.open_count', 0);
    }

    // ---- the history the shop keeps ---------------------------------------

    /** A manager who may open POS orders in the admin. */
    private function owner(): User
    {
        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        Permission::findOrCreate('pos', 'sanctum');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $owner = $this->person('Owner');
        $owner->assignRole(EnumRole::MANAGER);
        $owner->givePermissionTo('pos');

        return $owner;
    }

    public function test_the_sale_page_in_the_admin_shows_the_links_history_and_never_its_secret(): void
    {
        $owner = $this->owner();

        $this->travelTo('2026-11-13 19:47:00');
        $order = $this->sale();
        $path  = $this->path($order);
        $link  = PosReceiptLink::where('order_id', $order->id)->firstOrFail();
        $link->forceFill(['sent_at' => now()])->save();
        $hash = $link->token_hash;

        $this->travelTo('2026-11-13 20:00:00');
        $this->unlock($path)->assertOk();

        Sanctum::actingAs($owner);
        $response = $this->getJson('/api/admin/pos-order/show/' . $order->id)->assertOk();

        $response->assertJsonCount(1, 'data.receipt_links');
        $response->assertJsonPath('data.receipt_links.0.state', 'open');
        $response->assertJsonPath('data.receipt_links.0.phone', '+8801712345678');
        $response->assertJsonPath('data.receipt_links.0.open_count', 1);
        $response->assertJsonPath('data.receipt_links.0.sent_at', AppLibrary::datetime('2026-11-13 19:47:00'));
        $response->assertJsonPath('data.receipt_links.0.expires_at', AppLibrary::datetime('2026-11-16 19:47:00'));
        $response->assertJsonPath('data.receipt_links.0.last_opened_at', AppLibrary::datetime('2026-11-13 20:00:00'));
        $response->assertJsonPath('data.receipt_links.0.destroyed_at', null);
        $response->assertJsonPath('data.receipt_links.0.failure', null);

        $this->assertStringNotContainsString($this->token($path), $response->getContent());
        $this->assertStringNotContainsString($hash, $response->getContent());

        // Three days on: the same record, now closed for good.
        $this->travelTo('2026-11-16 19:47:00');
        $this->artisan('receipts:destroy-expired')->assertSuccessful();

        $after = $this->getJson('/api/admin/pos-order/show/' . $order->id)->assertOk();
        $after->assertJsonPath('data.receipt_links.0.state', 'destroyed');
        $after->assertJsonPath('data.receipt_links.0.destroyed_at', AppLibrary::datetime('2026-11-16 19:47:00'));
        $after->assertJsonPath('data.receipt_links.0.open_count', 1);
    }

    public function test_the_sale_page_says_that_an_sms_was_refused_and_what_the_sms_company_answered(): void
    {
        $owner = $this->owner();
        $order = $this->sale();
        [$link] = PosReceipt::issue($order, '+8801712345678');

        // What the till's SMS does when the SMS company answers no.
        PosReceipt::destroy($link, null, '1007: Balance Insufficient');

        Sanctum::actingAs($owner);
        $response = $this->getJson('/api/admin/pos-order/show/' . $order->id)->assertOk();

        $response->assertJsonPath('data.receipt_links.0.state', 'failed');
        $response->assertJsonPath('data.receipt_links.0.failure', '1007: Balance Insufficient');
        $response->assertJsonPath('data.receipt_links.0.sent_at', null);
    }

    public function test_a_reason_longer_than_the_history_keeps_is_cut_not_refused_by_the_database(): void
    {
        [$link] = PosReceipt::issue($this->sale(), '+8801712345678');

        PosReceipt::destroy($link, null, '1005: ' . str_repeat('Internal Error. ', 40));

        $kept = (string) $link->fresh()->failure;
        $this->assertSame(190, mb_strlen($kept));
        $this->assertStringStartsWith('1005: Internal Error.', $kept);
    }

    public function test_the_links_history_is_the_shops_own_and_never_part_of_a_customers_order_page(): void
    {
        $order = $this->sale();
        $this->path($order);

        $shown = (new OrderDetailsResource($order))->resolve(Request::create('/api/frontend/order/show/' . $order->id));

        $this->assertArrayNotHasKey('receipt_links', $shown);
    }
}
