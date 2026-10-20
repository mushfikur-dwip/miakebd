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
 * The largest picture on the two pages ads land on - the home page's first
 * hero slide, a product's first photo - is named in the HTML, so a phone
 * starts downloading it with the bundle instead of ~3s later, after the app
 * has run and asked the API for it (largest paint 4.8s/5.3s on 4G before).
 *
 * The rule that matters: the preloaded URL is exactly the one the app then
 * renders. Any difference and the phone downloads the picture twice.
 */
class LcpPreloadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    private function product(): Product
    {
        return Product::create([
            'name' => 'Toner', 'slug' => 'toner', 'sku' => 'TONER1', 'status' => Status::ACTIVE,
            'can_purchasable' => Ask::YES, 'buying_price' => 100, 'selling_price' => 500, 'variation_price' => 500,
            'product_brand_id' => ProductBrand::defaultId(),
        ]);
    }

    private function heroSlide(bool $withPhoneImage): Slider
    {
        $slide = Slider::create(['title' => 'Puja offer', 'status' => Status::ACTIVE, 'position' => SliderPosition::HERO]);
        $slide->addMedia(UploadedFile::fake()->image('banner.jpg', 1689, 600))->toMediaCollection('slider');

        if ($withPhoneImage) {
            $slide->addMedia(UploadedFile::fake()->image('phone.jpg', 1200, 600))->toMediaCollection('slider-mobile');
        }

        return $slide;
    }

    /** What SliderComponent asks for, and so what it renders first. */
    private function firstSlideTheAppShows(): array
    {
        CachePublicResponse::flush();

        return $this->getJson('/api/frontend/slider?paginate=0&order_column=id&order_type=desc&status=' . Status::ACTIVE . '&position=' . SliderPosition::HERO)
            ->assertOk()
            ->json('data.0');
    }

    /**
     * Default priority: fetchpriority="high" made a product photo compete with
     * the bundle and paint the page later (see master.blade.php).
     */
    private function preloadTag(string $href, ?string $media = null): string
    {
        return '<link rel="preload" as="image" href="' . e($href) . '"' . ($media ? ' media="' . $media . '"' : '') . '>';
    }

    public function test_a_product_page_preloads_the_photo_the_gallery_shows_first(): void
    {
        $product = $this->product();
        $product->addMedia(UploadedFile::fake()->image('front.jpg', 800, 800))->toMediaCollection('product');
        $product->addMedia(UploadedFile::fake()->image('back.jpg', 800, 800))->toMediaCollection('product');

        CachePublicResponse::flush();
        [$shown, $second] = $this->getJson('/api/frontend/product/show/toner')->assertOk()->json('data.images');

        $html = $this->get('/product/toner')->assertOk()->getContent();

        $this->assertStringContainsString($this->preloadTag($shown), $html);
        $this->assertSame(1, substr_count($html, 'rel="preload" as="image" href="' . e($shown) . '"'));
        $this->assertStringNotContainsString('rel="preload" as="image" href="' . e($second) . '"', $html, 'only the first photo');
    }

    public function test_a_product_without_photos_preloads_nothing_extra(): void
    {
        $this->product();

        $html = $this->get('/product/toner')->assertOk()->getContent();

        $this->assertSame(0, substr_count($html, 'rel="preload" as="image"'), 'no logo in this empty shop, and no photo');
    }

    public function test_the_home_page_preloads_the_first_hero_slide(): void
    {
        $this->heroSlide(false);
        $this->heroSlide(false);

        $first = $this->firstSlideTheAppShows();
        $html  = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString($this->preloadTag($first['image']), $html);
        $this->assertSame(1, substr_count($html, '<link rel="preload" as="image" href="' . e($first['image'])));
    }

    /** Below 640px the phone image replaces the banner, so each width gets its own. */
    public function test_a_hero_slide_with_a_phone_image_preloads_each_for_its_own_width(): void
    {
        $this->heroSlide(true);

        $first = $this->firstSlideTheAppShows();
        $html  = $this->get('/')->assertOk()->getContent();

        $this->assertNotEmpty($first['mobile_image']);
        $this->assertStringContainsString($this->preloadTag($first['mobile_image'], '(max-width: 639px)'), $html);
        $this->assertStringContainsString($this->preloadTag($first['image'], '(min-width: 640px)'), $html);
    }

    public function test_only_hero_slides_are_preloaded(): void
    {
        $grid = Slider::create(['title' => 'Grid tile', 'status' => Status::ACTIVE, 'position' => SliderPosition::GRID]);
        $grid->addMedia(UploadedFile::fake()->image('tile.jpg', 800, 600))->toMediaCollection('slider');

        $head = explode('</head>', $this->get('/')->assertOk()->getContent())[0];

        $this->assertStringNotContainsString('tile', $head);
    }
}
