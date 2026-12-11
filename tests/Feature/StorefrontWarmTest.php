<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\SliderPosition;
use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use App\Models\Language;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\Slider;
use App\Support\HomeBootApi;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Event;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The storefront's first-load answers are kept ready (2026-11-13).
 *
 * The home page hands its sections' API answers over with the HTML - but only
 * the copies the API happens to hold (App\Support\HomeBootApi), and those last
 * one to five minutes. At night nobody keeps them warm: PageSpeed at 00:18
 * found 1 of 12 in the page, every section waited for its own request, and
 * Speed Index stayed at 4.9 s. `storefront:warm` (every minute) asks the API
 * for them the way a visitor's browser does, so the copies are always there.
 *
 * The same goes for what every page's header and menus ask for first - the
 * language, the category tree, the pages, the collections: those answers are
 * handed over with every storefront page now, read from the same copies.
 */
class StorefrontWarmTest extends TestCase
{
    use RefreshDatabase;

    /** The shop's default language, whose words the header asks for. */
    private int $language;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $this->language = Language::create(['name' => 'English', 'code' => 'en', 'display_mode' => 5, 'status' => Status::ACTIVE])->id;
        Settings::group('site')->set(['site_default_language' => $this->language]);
    }

    private function product(string $name = 'Toner'): Product
    {
        $product = Product::create([
            'name' => $name, 'slug' => 'toner', 'sku' => 'TONER1', 'status' => Status::ACTIVE,
            'can_purchasable' => Ask::YES, 'buying_price' => 100, 'selling_price' => 500, 'variation_price' => 500,
            'product_brand_id' => ProductBrand::defaultId(),
        ]);
        $product->addMedia(UploadedFile::fake()->image('front.jpg', 800, 800))->toMediaCollection('product');

        return $product;
    }

    private function slide(string $title, int $position): void
    {
        $slide = Slider::create(['title' => $title, 'status' => Status::ACTIVE, 'position' => $position]);
        $slide->addMedia(UploadedFile::fake()->image('banner.jpg', 1689, 600))->toMediaCollection('slider');
    }

    /** The answers a page hands over, as a browser parses them. */
    private function boot(string $path): array
    {
        $html = $this->get($path)->assertOk()->getContent();

        if (!preg_match('#<script>window\.__BOOT_API__ = (.*?);</script>#s', $html, $match)) {
            return [];
        }

        return (array) json_decode($match[1])->responses;
    }

    /** What a visitor's browser gets from the API for that URL right now. */
    private function ask(string $key): mixed
    {
        return json_decode($this->get('/api/' . $key, ['Accept' => 'application/json'])->assertOk()->getContent());
    }

    public function test_after_the_warm_up_a_page_nobody_has_visited_carries_the_whole_first_screen(): void
    {
        $this->slide('Three for two', SliderPosition::GRID);
        $this->product();

        $cold = $this->boot('/');
        foreach (HomeBootApi::keys() as $key) {
            $this->assertArrayNotHasKey($key, $cold, 'nothing held yet: ' . $key);
        }

        $this->artisan('storefront:warm')->assertSuccessful();

        $boot = $this->boot('/');
        foreach (array_merge(HomeBootApi::keys(), HomeBootApi::shellKeys($this->language)) as $key) {
            $this->assertArrayHasKey($key, $boot, $key);
            // Word for word what the API says for that URL.
            $this->assertEquals($this->ask($key), $boot[$key], $key);
        }
        $this->assertSame(['Toner'], array_column($boot['frontend/product/popular-products?paginate=1&per_page=8']->data, 'name'));
    }

    public function test_the_warm_up_replaces_a_copy_that_is_still_held(): void
    {
        $this->product();
        $key = 'frontend/product/popular-products?paginate=1&per_page=8';
        $this->ask($key);

        // A change that does not go through the admin (a sale's stock, say):
        // the API keeps answering its copy until it runs out.
        DB::table('products')->update(['name' => 'Toner 2']);
        $this->assertSame(['Toner'], array_column($this->ask($key)->data, 'name'));

        $this->artisan('storefront:warm')->assertSuccessful();

        $this->assertSame(['Toner 2'], array_column($this->ask($key)->data, 'name'));
        $this->assertSame(['Toner 2'], array_column($this->boot('/')[$key]->data, 'name'));
    }

    /**
     * Some answers build links from the address they were asked at. The
     * warm-up asks from the console, where there is no visitor's address:
     * what it files must carry the shop's own, or every visitor would be
     * handed links to nowhere.
     */
    public function test_the_warm_up_asks_at_the_shops_own_address(): void
    {
        config(['app.url' => 'https://shop.example']);
        $asked = [];
        Event::listen(RequestHandled::class, function (RequestHandled $event) use (&$asked) {
            $asked[] = $event->request->getSchemeAndHttpHost() . ' ' . $event->response->getStatusCode();
        });

        $this->artisan('storefront:warm')->assertSuccessful();

        $this->assertCount(count(HomeBootApi::warmKeys($this->language)), $asked);
        $this->assertSame(['https://shop.example 200'], array_values(array_unique($asked)));
    }

    public function test_the_warm_up_runs_every_minute(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'storefront:warm'));

        $this->assertCount(1, $events);
        $this->assertSame('* * * * *', $events->first()->expression);
    }

    public function test_every_storefront_page_carries_the_header_and_menu_answers(): void
    {
        $this->product();
        $this->artisan('storefront:warm')->assertSuccessful();

        $boot = $this->boot('/brands');

        foreach (HomeBootApi::shellKeys($this->language) as $key) {
            $this->assertArrayHasKey($key, $boot, $key);
            $this->assertEquals($this->ask($key), $boot[$key], $key);
        }
        // The home page's sections stay on the home page.
        foreach (HomeBootApi::keys() as $key) {
            $this->assertArrayNotHasKey($key, $boot, $key);
        }
    }

    public function test_the_language_answer_is_the_shops_default_language(): void
    {
        $this->assertContains('frontend/language/show/1', HomeBootApi::shellKeys(1));
        $this->assertContains('frontend/language/show/3', HomeBootApi::shellKeys(3));
        $this->assertNotContains('frontend/language/show/0', HomeBootApi::shellKeys(0), 'no default language: nothing to hand over');
    }

    public function test_without_a_warm_up_and_without_visitors_pages_hand_over_nothing_extra(): void
    {
        $this->product();

        $this->assertSame([], array_values(array_intersect(array_keys($this->boot("/brands")), HomeBootApi::shellKeys($this->language))));
    }

    public function test_an_admin_change_is_handed_over_within_the_minute(): void
    {
        $this->product();
        $this->artisan('storefront:warm')->assertSuccessful();
        $key = 'frontend/product/popular-products?paginate=1&per_page=8';
        $this->assertArrayHasKey($key, $this->boot('/'));

        // What every saved product does (FlushPublicResponses).
        CachePublicResponse::flush();
        $this->assertArrayNotHasKey($key, $this->boot('/'));

        $this->artisan('storefront:warm')->assertSuccessful();
        $this->assertArrayHasKey($key, $this->boot('/'));
    }
}
