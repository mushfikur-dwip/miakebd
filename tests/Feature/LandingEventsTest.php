<?php

namespace Tests\Feature;

use App\Enums\AnalyticSection;
use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Analytic;
use App\Models\Product;
use App\Models\ProductBrand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The landing page reported by the server (App\Support\LandingEvents).
 *
 * The browser pixels load 3-5s after an ad tap on a slow phone, so a visitor
 * who leaves sooner was invisible to both platforms - never in a "visited" or
 * "viewed this product" audience. The server now stores Meta's PageView (and,
 * on a product page, ViewContent for Meta and TikTok) when the page is
 * shown, under the same event ids the page hands the browser, so a visitor
 * whose pixel did fire is still counted once.
 */
class LandingEventsTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = 'Mozilla/5.0 (Linux; Android 13; SM-A145F) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36';

    /** Facebook's in-app browser - the visitor an ad sends. */
    private const FACEBOOK_APP = 'Mozilla/5.0 (Linux; Android 13; SM-A145F Build/TP1A; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/130.0.0.0 Mobile Safari/537.36 [FB_IAB/FB4A;FBAV/480.0.0.0;]';

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.meta_pixel.id'      => '1234567890123456',
            'services.meta_pixel.token'   => 'meta-test-token',
            'services.tiktok_pixel.id'    => 'ABCDEFGHIJ0123456789',
            'services.tiktok_pixel.token' => 'tiktok-test-token',
        ]);

        $this->product = Product::create([
            'name' => 'Salicylic Acid Acne Serum', 'slug' => 'serum', 'sku' => 'SERUM1', 'status' => Status::ACTIVE,
            'can_purchasable' => Ask::YES, 'buying_price' => 100, 'selling_price' => 500, 'variation_price' => 500,
            'product_brand_id' => ProductBrand::defaultId(),
        ]);
    }

    private function events(string $table): array
    {
        return DB::table($table)->orderBy('id')->get()
            ->map(fn($row) => json_decode($row->payload, true))
            ->all();
    }

    private function named(string $table, string $event): ?array
    {
        return collect($this->events($table))->firstWhere($table === 'meta_events' ? 'event_name' : 'event', $event);
    }

    public function test_a_product_page_from_an_ad_is_reported_by_the_server_under_the_browsers_ids(): void
    {
        $html = $this->withHeaders(['User-Agent' => self::FACEBOOK_APP])
            ->get('/product/serum?fbclid=IwAR0abcDEF_123-xyz')
            ->assertOk()
            ->getContent();

        $pageView = $this->named('meta_events', 'PageView');
        $metaView = $this->named('meta_events', 'ViewContent');
        $tiktok   = $this->named('tiktok_events', 'ViewContent');

        $this->assertNotNull($pageView);
        $this->assertNotNull($metaView);
        $this->assertNotNull($tiktok);
        $this->assertNull($this->named('tiktok_events', 'PageView'), 'TikTok counts page views itself; a server copy would double them');

        // The browser's copies carry the same ids, so each platform keeps one.
        $this->assertStringContainsString("fbq('track', 'PageView', {}, {eventID: \"{$pageView['event_id']}\"})", $html);
        $this->assertStringContainsString('window.__LANDING_EVENTS__', $html);
        $this->assertStringContainsString($metaView['event_id'], $html);
        $this->assertSame($metaView['event_id'], $tiktok['event_id']);

        // Priced from the database, under the catalogue id, never the name.
        $this->assertSame(['content_ids' => [(string) $this->product->id], 'content_type' => 'product'], array_intersect_key($metaView['custom_data'], ['content_ids' => 1, 'content_type' => 1]));
        $this->assertEquals(500, $metaView['custom_data']['value']);
        $this->assertStringNotContainsString('Salicylic', json_encode($metaView));
        $this->assertSame(rtrim(config('app.url'), '/') . '/product/serum', $metaView['event_source_url'], 'no click id in the URL Meta keeps');

        // The click that brought them: on this very first hit it exists only as
        // the cookie being set on the response.
        $this->assertMatchesRegularExpression('/^fb\.1\.\d{13}\.IwAR0abcDEF_123-xyz$/', $pageView['user_data']['fbc']);
        $this->assertMatchesRegularExpression('/^fb\.1\.\d{13}\.\d{10}$/', $pageView['user_data']['fbp']);
        $this->assertSame(self::FACEBOOK_APP, $pageView['user_data']['client_user_agent']);
        $this->assertArrayHasKey('client_ip_address', $pageView['user_data']);
    }

    public function test_a_tiktok_ad_click_reaches_the_server_view_content(): void
    {
        $this->withHeaders(['User-Agent' => self::PHONE])->get('/product/serum?ttclid=E.C.P.abcdefgh12345678')->assertOk();

        $this->assertSame('E.C.P.abcdefgh12345678', $this->named('tiktok_events', 'ViewContent')['user']['ttclid']);
    }

    public function test_other_pages_report_a_page_view_only(): void
    {
        $html = $this->withHeaders(['User-Agent' => self::PHONE])->get('/')->assertOk()->getContent();

        $this->assertSame(['PageView'], DB::table('meta_events')->pluck('event_name')->all());
        $this->assertSame(0, DB::table('tiktok_events')->count());
        $this->assertStringNotContainsString('__LANDING_EVENTS__', $html);
    }

    /**
     * Crawlers and link previews are not an audience: WhatsApp and Facebook
     * fetch every shared link, Google every page.
     */
    public function test_crawlers_and_link_previews_are_not_reported(): void
    {
        foreach ([
            'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)',
            'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
            'WhatsApp/2.23.20.0',
            'Mozilla/5.0 (Linux; Android 6.0.1; Nexus 5X Build/MMB29P) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
            'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/130.0.0.0 Safari/537.36',
            'curl/8.4.0',
        ] as $agent) {
            $html = $this->withHeaders(['User-Agent' => $agent])->get('/product/serum')->assertOk()->getContent();

            $this->assertStringContainsString("fbq('track', 'PageView');", $html, $agent);
        }

        $this->assertSame(0, DB::table('meta_events')->count());
        $this->assertSame(0, DB::table('tiktok_events')->count());
    }

    public function test_a_prefetch_nobody_has_opened_is_not_reported(): void
    {
        $this->withHeaders(['User-Agent' => self::PHONE, 'Sec-Purpose' => 'prefetch'])->get('/product/serum')->assertOk();

        $this->assertSame(0, DB::table('meta_events')->count());
    }

    public function test_a_missing_page_is_not_reported(): void
    {
        $this->withHeaders(['User-Agent' => self::PHONE])->get('/product/no-such-product')->assertNotFound();
        $this->withHeaders(['User-Agent' => self::PHONE])->get('/no-such-page')->assertNotFound();

        $this->assertSame(0, DB::table('meta_events')->count());
    }

    /** Without the Conversions API token the page is exactly what it was. */
    public function test_nothing_changes_without_the_server_tokens(): void
    {
        config(['services.meta_pixel.token' => null, 'services.tiktok_pixel.token' => null]);

        $html = $this->withHeaders(['User-Agent' => self::PHONE])->get('/product/serum')->assertOk()->getContent();

        $this->assertStringContainsString("fbq('track', 'PageView');", $html);
        $this->assertStringNotContainsString('__LANDING_EVENTS__', $html);
        $this->assertSame(0, DB::table('meta_events')->count());
        $this->assertSame(0, DB::table('tiktok_events')->count());
    }

    /** Each page load is its own visit: ids are never reused. */
    public function test_every_page_load_gets_its_own_ids(): void
    {
        $this->withHeaders(['User-Agent' => self::PHONE])->get('/product/serum')->assertOk();
        $this->withHeaders(['User-Agent' => self::PHONE])->get('/product/serum')->assertOk();

        $ids = DB::table('meta_events')->pluck('event_id');

        $this->assertCount(4, $ids);
        $this->assertCount(4, $ids->unique());
    }

    /**
     * The token in /rate/{order}/{token} lets anyone holding the link rate
     * that order, so it must not reach Meta's or TikTok's logs: no pixel on
     * that page, and nothing reported by the server.
     */
    public function test_the_rate_page_loads_no_tracker_and_reports_nothing(): void
    {
        $html = $this->withHeaders(['User-Agent' => self::PHONE])
            ->get('/rate/1/' . str_repeat('a1', 16))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString("fbq('init'", $html);
        $this->assertStringNotContainsString('ttq.load', $html);
        $this->assertStringNotContainsString('__LANDING_EVENTS__', $html);
        $this->assertSame(0, DB::table('meta_events')->count());
        $this->assertSame(0, DB::table('tiktok_events')->count());

        $home = $this->withHeaders(['User-Agent' => self::PHONE])->get('/')->assertOk()->getContent();
        $this->assertStringContainsString("fbq('init'", $home);
        $this->assertStringContainsString('ttq.load', $home);
    }

    /** Whatever the owner pasted in Admin > Analytics is a third-party tracker too. */
    public function test_the_rate_page_leaves_out_the_snippets_pasted_in_admin_analytics(): void
    {
        $analytic = Analytic::create(['name' => 'Site tag', 'status' => Status::ACTIVE]);
        foreach ([AnalyticSection::HEAD => 'head', AnalyticSection::BODY => 'body', AnalyticSection::FOOTER => 'footer'] as $section => $name) {
            $analytic->analyticSections()->create([
                'name'    => $name,
                'section' => $section,
                'data'    => "<script>window.__pasted_{$name} = location.href;</script>",
            ]);
        }

        $home = $this->withHeaders(['User-Agent' => self::PHONE])->get('/')->assertOk()->getContent();
        $rate = $this->withHeaders(['User-Agent' => self::PHONE])->get('/rate/1/' . str_repeat('a1', 16))->assertOk()->getContent();

        foreach (['head', 'body', 'footer'] as $name) {
            $this->assertStringContainsString("<script>window.__pasted_{$name} = location.href;</script>", $home, $name);
            $this->assertStringNotContainsString("__pasted_{$name}", $rate, $name);
        }
    }
}
