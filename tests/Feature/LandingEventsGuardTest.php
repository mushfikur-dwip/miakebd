<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Support\LandingEvents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Machine traffic wearing a browser's name is kept out of the server's
 * landing PageViews (App\Support\LandingEvents).
 *
 * On 16 Nov 2026 Meta received 941 server PageViews of the home page from
 * "desktop browsers", none matched by the browser pixel - a script opening
 * the same page all day, past a filter that read only the User-Agent. Two
 * cheap checks now stand behind that filter, and neither may cost the ads
 * the landing hits they rely on: phones and ad clicks are never limited.
 */
class LandingEventsGuardTest extends TestCase
{
    use RefreshDatabase;

    private const DESKTOP = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    private const PHONE = 'Mozilla/5.0 (Linux; Android 13; SM-A145F) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36';

    /** iPhone Safari before 16.4 sends no Sec-Fetch headers at all. */
    private const OLD_IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 15_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/15.6 Mobile/15E148 Safari/604.1';

    private const NAVIGATION = [
        'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
        'Accept-Language' => 'en-US,en;q=0.9,bn;q=0.8',
        'Sec-Fetch-Dest'  => 'document',
        'Sec-Fetch-Mode'  => 'navigate',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.meta_pixel.id'    => '1234567890123456',
            'services.meta_pixel.token' => 'meta-test-token',
        ]);

        Product::create([
            'name' => 'Serum', 'slug' => 'serum', 'sku' => 'SERUM1', 'status' => Status::ACTIVE,
            'can_purchasable' => Ask::YES, 'buying_price' => 100, 'selling_price' => 500, 'variation_price' => 500,
            'product_brand_id' => ProductBrand::defaultId(),
        ]);
    }

    private function pageViews(): int
    {
        return DB::table('meta_events')->where('event_name', 'PageView')->count();
    }

    private function open(string $agent, string $url = '/', array $headers = self::NAVIGATION, string $address = '103.120.0.7'): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => $address])
            ->withHeaders(['User-Agent' => $agent] + $headers)
            ->get($url)
            ->assertOk();
    }

    public function test_a_real_page_open_is_still_reported(): void
    {
        $this->open(self::DESKTOP);
        $this->open(self::PHONE);

        $this->assertSame(2, $this->pageViews());
    }

    public function test_a_browser_without_sec_fetch_headers_is_still_reported(): void
    {
        $this->open(self::OLD_IPHONE, '/', ['Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8']);

        $this->assertSame(1, $this->pageViews());
    }

    /** python's requests and curl with a borrowed User-Agent ask for any type, not a page. */
    public function test_a_script_borrowing_a_browsers_name_is_not_reported(): void
    {
        $html = $this->withHeaders(['User-Agent' => self::DESKTOP, 'Accept' => '*/*'])->get('/')->assertOk()->getContent();

        $this->assertSame(0, $this->pageViews());
        // The page itself is served as ever, browser pixel included.
        $this->assertStringContainsString("fbq('track', 'PageView');", $html);
        $this->assertStringNotContainsString('{eventID: "pv-', $html);
    }

    public function test_a_fetch_from_a_page_is_not_a_visit(): void
    {
        $this->open(self::DESKTOP, '/', ['Accept' => 'text/html,*/*', 'Sec-Fetch-Dest' => 'empty', 'Sec-Fetch-Mode' => 'cors']);
        $this->open(self::DESKTOP, '/', ['Accept' => 'text/html,*/*', 'Sec-Fetch-Dest' => 'iframe', 'Sec-Fetch-Mode' => 'navigate']);

        $this->assertSame(0, $this->pageViews());
    }

    public function test_one_desktop_browser_on_one_address_is_reported_ten_times_a_day(): void
    {
        for ($i = 0; $i < LandingEvents::DESKTOP_DAILY_LIMIT + 5; $i++) {
            $this->open(self::DESKTOP);
        }

        $this->assertSame(LandingEvents::DESKTOP_DAILY_LIMIT, $this->pageViews());

        // Another address, or another browser, is another visitor.
        $this->open(self::DESKTOP, '/', self::NAVIGATION, '103.120.0.8');
        $this->open(str_replace('Chrome/131', 'Chrome/130', self::DESKTOP));
        $this->assertSame(LandingEvents::DESKTOP_DAILY_LIMIT + 2, $this->pageViews());

        // And the next day the first one counts again.
        $this->travel(25)->hours();
        $this->open(self::DESKTOP);
        $this->assertSame(LandingEvents::DESKTOP_DAILY_LIMIT + 3, $this->pageViews());
    }

    /**
     * Carriers put thousands of shoppers behind one address: a phone is never
     * limited, however many share it.
     */
    public function test_phones_are_never_limited(): void
    {
        for ($i = 0; $i < LandingEvents::DESKTOP_DAILY_LIMIT + 5; $i++) {
            $this->open(self::PHONE);
        }

        $this->assertSame(LandingEvents::DESKTOP_DAILY_LIMIT + 5, $this->pageViews());
    }

    /** A visit from an ad is what the ads optimise on: never limited, desktop or not. */
    public function test_ad_clicks_are_never_limited(): void
    {
        for ($i = 0; $i < LandingEvents::DESKTOP_DAILY_LIMIT; $i++) {
            $this->open(self::DESKTOP);
        }

        $this->open(self::DESKTOP, '/?fbclid=IwAR0abcDEF_123-xyz');
        $this->open(self::DESKTOP, '/product/serum?ttclid=E.C.P.abc123');
        $this->open(self::DESKTOP);

        $this->assertSame(LandingEvents::DESKTOP_DAILY_LIMIT + 2, $this->pageViews());
    }

    /** X-Forwarded-For is the visitor's to write, so it cannot reset the count. */
    public function test_a_forged_forwarded_address_does_not_reset_the_count(): void
    {
        for ($i = 0; $i < LandingEvents::DESKTOP_DAILY_LIMIT + 3; $i++) {
            $this->open(self::DESKTOP, '/', self::NAVIGATION + ['X-Forwarded-For' => '198.51.' . $i . '.20']);
        }

        $this->assertSame(LandingEvents::DESKTOP_DAILY_LIMIT, $this->pageViews());
    }
}
