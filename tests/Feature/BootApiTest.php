<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\SliderPosition;
use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\Slider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The home page carries the hero slides' API answer and a product page the
 * product's (plus the page's own chunk), so a phone draws the banner / the
 * gallery without another round trip after the bundle (see
 * RootController::bootAnswer, ViteAssets::chunkPreloads and
 * resources/js/services/bootApi.js).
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
