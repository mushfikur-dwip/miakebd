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

    /**
     * The gallery shows the phone copy below 640px (a <source> in
     * ProductDetailsComponent) and the preview above, so each width preloads
     * only the file it will show.
     */
    public function test_a_product_page_preloads_the_photo_the_gallery_shows_first_at_each_width(): void
    {
        $product = $this->product();
        $product->addMedia(UploadedFile::fake()->image('front.jpg', 800, 800))->toMediaCollection('product');
        $product->addMedia(UploadedFile::fake()->image('back.jpg', 800, 800))->toMediaCollection('product');

        CachePublicResponse::flush();
        $data = $this->getJson('/api/frontend/product/show/toner')->assertOk()->json('data');
        [$shown, $second] = $data['images'];
        [$phone, $secondPhone] = $data['phone_images'];

        $html = $this->get('/product/toner')->assertOk()->getContent();

        $this->assertStringContainsString('-phone.', $phone);
        $this->assertStringContainsString($this->preloadTag($phone, '(max-width: 639px)'), $html);
        $this->assertStringContainsString($this->preloadTag($shown, '(min-width: 640px)'), $html);
        $this->assertSame(1, substr_count($html, 'rel="preload" as="image" href="' . e($shown) . '"'));
        $this->assertSame(1, substr_count($html, 'rel="preload" as="image" href="' . e($phone) . '"'));
        foreach ([$second, $secondPhone] as $other) {
            $this->assertStringNotContainsString('rel="preload" as="image" href="' . e($other) . '"', $html, 'only the first photo');
        }
    }

    /** A photo uploaded before the phone conversion existed: one URL, as before. */
    public function test_a_photo_without_a_phone_copy_preloads_the_preview_for_every_width(): void
    {
        $product = $this->product();
        $product->addMedia(UploadedFile::fake()->image('front.jpg', 800, 800))->toMediaCollection('product');
        $product->getFirstMedia('product')->markAsConversionNotGenerated('phone');

        CachePublicResponse::flush();
        $data = $this->getJson('/api/frontend/product/show/toner')->assertOk()->json('data');

        $html = $this->get('/product/toner')->assertOk()->getContent();

        $this->assertSame($data['images'], $data['phone_images']);
        $this->assertStringContainsString($this->preloadTag($data['images'][0]), $html);
        $this->assertSame(1, substr_count($html, 'rel="preload" as="image" href="' . e($data['images'][0]) . '"'));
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

    /**
     * Phones show the phone images only when every hero slide has one (the
     * slides share one shape). With one missing, every width shows the whole
     * banner, so that is the only file to preload.
     */
    public function test_phone_images_are_preloaded_only_when_every_hero_slide_has_one(): void
    {
        $this->heroSlide(false);
        $this->heroSlide(true);

        $first = $this->firstSlideTheAppShows();
        $html  = $this->get('/')->assertOk()->getContent();

        $this->assertNotEmpty($first['mobile_image'], 'the newest slide has its phone image');
        $this->assertStringContainsString($this->preloadTag($first['image']), $html);
        $this->assertStringNotContainsString('<link rel="preload" as="image" href="' . e($first['mobile_image']), $html);
        $this->assertSame(1, substr_count($html, '<link rel="preload" as="image" href="' . e($first['image'])));
    }

    public function test_only_hero_slides_are_preloaded(): void
    {
        $grid = Slider::create(['title' => 'Grid tile', 'status' => Status::ACTIVE, 'position' => SliderPosition::GRID]);
        $grid->addMedia(UploadedFile::fake()->image('tile.jpg', 800, 600))->toMediaCollection('slider');

        $head = explode('</head>', $this->get('/')->assertOk()->getContent())[0];

        $this->assertStringNotContainsString('tile', $head);
    }
}
