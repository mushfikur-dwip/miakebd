<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\SliderPosition;
use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\Slider;
use App\Models\User;
use App\Support\HomeBootApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The home page carries the hero slides' API answer and a product page the
 * product's (plus the page's own chunk), so a phone draws the banner / the
 * gallery without another round trip after the bundle (see
 * RootController::bootAnswer, ViteAssets::chunkPreloads and
 * resources/js/services/bootApi.js).
 *
 * The home page also hands over what the API has already answered for the
 * sections under the hero - its own stored copies, never a second build - so
 * a phone draws the whole first screen at once (App\Support\HomeBootApi).
 *
 * The rules that matter: an inlined answer is exactly what the API would have
 * said for that URL, and it can never end the <script> it sits in.
 */
class BootApiTest extends TestCase
{
    use RefreshDatabase;

    private const PRODUCT_KEY = 'frontend/product/show/toner?slug=toner&review_limit=3';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    /** The URL SliderComponent asks for (frontendSlider/lists, sliderProps). */
    private function heroKey(): string
    {
        return 'frontend/slider?paginate=0&order_column=id&order_type=desc&status=' . Status::ACTIVE . '&position=' . SliderPosition::HERO;
    }

    private function product(array $overrides = []): Product
    {
        $product = Product::create($overrides + [
            'name' => 'Toner', 'slug' => 'toner', 'sku' => 'TONER1', 'status' => Status::ACTIVE,
            'can_purchasable' => Ask::YES, 'buying_price' => 100, 'selling_price' => 500, 'variation_price' => 500,
            'product_brand_id' => ProductBrand::defaultId(),
        ]);
        $product->addMedia(UploadedFile::fake()->image('front.jpg', 800, 800))->toMediaCollection('product');

        return $product;
    }

    private function heroSlide(string $title, int $position = SliderPosition::HERO): Slider
    {
        $slide = Slider::create(['title' => $title, 'status' => Status::ACTIVE, 'position' => $position]);
        $slide->addMedia(UploadedFile::fake()->image('banner.jpg', 1689, 600))->toMediaCollection('slider');

        return $slide;
    }

    private function bootApi(string $html): ?array
    {
        if (!preg_match('#<script>window\.__BOOT_API__ = (.*?);</script>#s', $html, $match)) {
            return null;
        }

        return json_decode($match[1], true);
    }

    private function apiAnswer(string $key): array
    {
        CachePublicResponse::flush();

        return $this->getJson('/api/' . $key)->assertOk()->json();
    }

    /**
     * The URLs the home page's sections ask for, top to bottom. One list for
     * both sides: tests/js/bootApi.test.js holds the storefront to it.
     */
    private function homeKeys(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/fixtures/home-boot-keys.json')), true);
    }

    private function homeKey(string $part): string
    {
        return collect($this->homeKeys())->first(fn (string $key) => str_contains($key, $part));
    }

    /**
     * The API asked the way a browser asks it: a GET with no body. Not
     * getJson() - that sends "[]" as the body, and the API files its copies
     * by body as well as by URL.
     */
    private function ask(string $key, array $headers = []): TestResponse
    {
        return $this->get('/api/' . $key, $headers + ['Accept' => 'application/json'])->assertOk();
    }

    /** A visitor's browser asking the API for every section of the home page. */
    private function askForTheSections(): array
    {
        $answers = [];
        foreach ($this->homeKeys() as $key) {
            // Not ->json(): {} and [] must stay apart, as they do in a browser.
            $answers[$key] = json_decode($this->ask($key)->getContent());
        }

        return $answers;
    }

    /** The answers in the home page, as a browser parses them. */
    private function homeBoot(): array
    {
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<script>window\.__BOOT_API__ = (.*?);</script>#s', $html, $match));

        return (array) json_decode($match[1])->responses;
    }

    private function manifest(): array
    {
        $path = public_path('build/manifest.json');

        if (!is_file($path) || is_file(public_path('hot'))) {
            $this->markTestSkipped('Needs a production build (npm run build) and no dev server.');
        }

        return json_decode((string) file_get_contents($path), true);
    }

    public function test_the_product_page_inlines_exactly_what_the_api_answers_for_that_url(): void
    {
        $this->product();

        $boot = $this->bootApi($this->get('/product/toner')->assertOk()->getContent());

        $this->assertNotNull($boot);
        $this->assertSame('en', $boot['locale']);
        $this->assertSame([self::PRODUCT_KEY], array_keys($boot['responses']));
        $this->assertEquals($this->apiAnswer(self::PRODUCT_KEY), $boot['responses'][self::PRODUCT_KEY]);
        $this->assertSame('toner', $boot['responses'][self::PRODUCT_KEY]['data']['slug']);
        // Rendered with no login: never anyone's wishlist.
        $this->assertFalse($boot['responses'][self::PRODUCT_KEY]['data']['wishlist']);
    }

    public function test_the_home_page_inlines_exactly_what_the_slider_api_answers_for_the_hero(): void
    {
        $this->heroSlide('Puja offer');
        $this->heroSlide('Winter care');
        // Another position's banner: not the hero's to show.
        $this->heroSlide('Footer promo', SliderPosition::HERO + 100);

        $boot = $this->bootApi($this->get('/')->assertOk()->getContent());

        $this->assertNotNull($boot);
        $this->assertSame([$this->heroKey()], array_keys($boot['responses']));
        $answer = $boot['responses'][$this->heroKey()];
        $this->assertEquals($this->apiAnswer($this->heroKey()), $answer);
        // Newest first, the hero position only - what the carousel shows.
        $this->assertSame(['Winter care', 'Puja offer'], array_column($answer['data'], 'title'));
    }

    public function test_the_inlined_answers_cannot_close_their_script_tag(): void
    {
        $name = 'Toner</script><script>alert(1)</script>';
        $this->product(['name' => $name]);
        $this->heroSlide('Sale</script><script>alert(2)</script>');

        $product = $this->get('/product/toner')->assertOk()->getContent();
        $home    = $this->get('/')->assertOk()->getContent();

        $this->assertStringNotContainsString('</script><script>alert(1)', $product);
        $this->assertStringNotContainsString('</script><script>alert(2)', $home);
        // Still the real text once the browser has parsed it.
        $this->assertSame($name, $this->bootApi($product)['responses'][self::PRODUCT_KEY]['data']['name']);
        $this->assertSame('Sale</script><script>alert(2)</script>', $this->bootApi($home)['responses'][$this->heroKey()]['data'][0]['title']);
    }

    public function test_pages_without_a_first_screen_answer_carry_none(): void
    {
        $this->product();

        $this->assertNull($this->bootApi($this->get('/brands')->assertOk()->getContent()));

        // A home page with no hero slides still answers - with the empty list
        // the API would give, so the app does not ask again.
        $boot = $this->bootApi($this->get('/')->assertOk()->getContent());
        $this->assertSame([], $boot['responses'][$this->heroKey()]['data']);
    }

    public function test_the_home_sections_are_the_urls_the_storefront_asks_for(): void
    {
        $this->assertSame($this->homeKeys(), HomeBootApi::keys());
    }

    public function test_the_home_page_hands_over_what_the_api_has_already_answered(): void
    {
        $this->heroSlide('Puja offer');
        $this->heroSlide('Three for two', SliderPosition::GRID);
        $this->heroSlide('Free delivery', SliderPosition::WIDE);
        $this->product();

        // Nobody has asked the API yet, so there is nothing to hand over: the
        // hero only, and the sections ask for themselves as they always did.
        $this->assertSame([$this->heroKey()], array_keys($this->homeBoot()));

        $answers = $this->askForTheSections();
        $boot    = $this->homeBoot();

        $this->assertSame(array_merge([$this->heroKey()], $this->homeKeys()), array_keys($boot));
        foreach ($answers as $key => $answer) {
            $this->assertEquals($answer, $boot[$key], $key);
        }
        // Real answers, not eleven empty lists.
        $this->assertSame(['Three for two'], array_column($boot[$this->homeKey('position=' . SliderPosition::GRID)]->data, 'title'));
        $this->assertSame(['Free delivery'], array_column($boot[$this->homeKey('position=' . SliderPosition::WIDE)]->data, 'title'));
        $this->assertSame(['Toner'], array_column($boot[$this->homeKey('popular-products')]->data, 'name'));
    }

    public function test_an_admin_change_takes_the_handed_over_answers_back(): void
    {
        $this->askForTheSections();
        $this->assertCount(12, $this->homeBoot());

        // What every sale and every saved product does (FlushPublicResponses).
        CachePublicResponse::flush();

        $this->assertSame([$this->heroKey()], array_keys($this->homeBoot()));
    }

    public function test_a_handed_over_answer_is_never_older_than_the_apis_own_copy(): void
    {
        $this->askForTheSections();
        $left = fn (array $gone) => array_values(array_diff(array_merge([$this->heroKey()], $this->homeKeys()), $gone));

        // Product rows are kept for a minute: stock and prices move.
        $products = [$this->homeKey('popular-products'), $this->homeKey('flash-sale-products')];
        $this->travel(61)->seconds();
        $this->assertSame($left($products), array_keys($this->homeBoot()));

        // Promotions and the product sections for two.
        $promotions = [$this->homeKey('type=5'), $this->homeKey('product-section'), $this->homeKey('type=10')];
        $this->travel(60)->seconds();
        $this->assertSame($left(array_merge($products, $promotions)), array_keys($this->homeBoot()));

        // Nothing for longer than five.
        $this->travel(180)->seconds();
        $this->assertSame([$this->heroKey()], array_keys($this->homeBoot()));
    }

    public function test_only_answers_given_in_english_are_handed_over(): void
    {
        $brands = $this->homeKey('product-brand');

        // Somebody reading the shop in Bangla asked; the page speaks English.
        $this->ask($brands, ['x-localization' => 'bn']);
        $this->assertArrayNotHasKey($brands, $this->homeBoot());

        // A returning visitor's browser says "en" out loud, a first visit says
        // nothing - English as well (bootApi.js). Either copy will do.
        $this->ask($brands, ['x-localization' => 'en']);
        $this->assertArrayHasKey($brands, $this->homeBoot());
    }

    public function test_a_signed_in_visitors_product_row_is_never_handed_to_the_page(): void
    {
        $this->product();
        $popular = $this->homeKey('popular-products');
        $user    = User::create([
            'name' => 'Rima', 'username' => 'rima', 'phone' => '1711111111', 'country_code' => '+880',
            'is_guest' => Ask::NO, 'status' => Status::ACTIVE, 'password' => bcrypt('x'),
        ]);

        // Her row carries her own wishlist hearts; the API keeps no copy of it.
        $this->ask($popular, ['Authorization' => 'Bearer ' . $user->createToken('auth_token')->plainTextToken]);
        $this->app['auth']->forgetGuards();

        $this->assertArrayNotHasKey($popular, $this->homeBoot());
    }

    public function test_a_handed_over_answer_cannot_close_its_script_tag(): void
    {
        $title = 'Deal</script><script>alert(3)</script>';
        $this->heroSlide($title, SliderPosition::GRID);
        $grid = $this->homeKey('position=' . SliderPosition::GRID);
        $this->ask($grid);

        $home = $this->get('/')->assertOk()->getContent();

        $this->assertStringNotContainsString('</script><script>alert(3)', $home);
        $this->assertSame($title, $this->bootApi($home)['responses'][$grid]['data'][0]['title']);
    }

    public function test_the_page_reads_the_apis_own_slot_and_leaves_rubbish_out(): void
    {
        $key  = $this->homeKey('mobile-section');
        // CachePublicResponse::key() for an anonymous GET with no language header:
        // method | route | route parameters | whitelisted inputs | x-localization | locale.
        $slot = 'public-api:1:' . sha1(implode('|', ['GET', 'api/' . $key, '', '', '', 'en']));

        // The slot really is the API's: what sits in it is what the API says...
        Cache::put($slot, ['body' => '{"data":{},"planted":true}', 'type' => 'application/json'], 60);
        $this->ask($key)->assertHeader('X-Cache', 'HIT')->assertJson(['planted' => true]);
        // ...and what the page hands over, {} still an object.
        $this->assertSame('{"data":{},"planted":true}', json_encode($this->homeBoot()[$key]));

        $rubbish = [
            ['body' => '<h1>Down for maintenance</h1>', 'type' => 'text/html'],
            ['body' => '"a text is not an answer"'],
            ['body' => '[1,2,3]'],
            ['body' => ['not' => 'text']],
            'not an entry',
        ];
        foreach ($rubbish as $entry) {
            Cache::put($slot, $entry, 60);
            $this->assertSame([$this->heroKey()], array_keys($this->homeBoot()));
        }
    }

    public function test_a_cache_that_is_down_costs_the_page_nothing(): void
    {
        Cache::shouldReceive('get')->andThrow(new \RuntimeException('The cache is down'));
        Cache::shouldReceive('many')->andThrow(new \RuntimeException('The cache is down'));

        $this->assertSame([], app(HomeBootApi::class)->answers());
    }

    public function test_the_product_page_preloads_its_own_chunk_and_nothing_the_bundle_already_loads(): void
    {
        $manifest = $this->manifest();
        $this->product();

        $html  = $this->get('/product/toner')->assertOk()->getContent();
        $chunk = $manifest['resources/js/components/frontend/product/ProductDetailsComponent.vue']['file'];

        $this->assertStringContainsString('<link rel="modulepreload" href="' . asset('build/' . $chunk) . '">', $html);

        // The bundle's own files are @vite's to name; not a second time here.
        preg_match_all('#<link rel="modulepreload" href="([^"]+)">#', $html, $extra);
        $entryFiles = [$manifest['resources/js/app.js']['file']];
        foreach ($manifest['resources/js/app.js']['imports'] ?? [] as $import) {
            $entryFiles[] = $manifest[$import]['file'];
        }
        foreach ($entryFiles as $file) {
            $this->assertNotContains(asset('build/' . $file), $extra[1]);
        }
    }

    public function test_other_pages_preload_no_page_chunk(): void
    {
        $this->manifest();
        $this->product();

        $this->assertDoesNotMatchRegularExpression('#<link rel="modulepreload" href="[^"]+">#', $this->get('/')->assertOk()->getContent());
    }
}
