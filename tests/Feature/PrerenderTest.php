<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * The crawler-visible content is real HTML inside the app container, not a
 * <noscript> block: extractors that drop noscript (and answer engines using
 * them) read it, and a visitor sees the page's text before the bundle runs.
 * Vue empties #app when it mounts, so nothing renders twice.
 */
class PrerenderTest extends TestCase
{
    use RefreshDatabase;

    private ProductCategory $category;
    private ProductBrand $brand;

    protected function setUp(): void
    {
        parent::setUp();

        // The resolvers cache their lists across requests; the array cache
        // outlives RefreshDatabase, so one test's empty brand list would be
        // served to the next.
        Cache::flush();

        $this->category = ProductCategory::create(['name' => 'Sunscreen', 'slug' => 'sunscreen', 'status' => Status::ACTIVE]);
        $this->brand    = ProductBrand::create(['name' => 'CeraVe', 'slug' => 'cerave', 'status' => Status::ACTIVE]);
    }

    private function product(string $name, string $slug): Product
    {
        return Product::create([
            'name'                => $name,
            'slug'                => $slug,
            'sku'                 => 'SKU-' . $slug,
            'status'              => Status::ACTIVE,
            'can_purchasable'     => Ask::YES,
            'buying_price'        => 800,
            'selling_price'       => 1220,
            'variation_price'     => 1220,
            'product_category_id' => $this->category->id,
            'product_brand_id'    => $this->brand->id,
        ]);
    }

    /** The content block inside #app, up to the marker that follows the container. */
    private function prerender(string $html): string
    {
        $this->assertStringContainsString('<div id="app-end"></div>', $html, 'the marker after #app is missing');
        preg_match('/<div id="prerender".*?(?=<div id="app-end")/s', $html, $match);

        return $match[0] ?? '';
    }

    public function test_product_brand_and_category_pages_carry_their_content_inside_the_app_container(): void
    {
        $product = $this->product('CeraVe Mineral Sunscreen SPF 50 50ml', 'cerave-mineral-sunscreen');

        foreach ([
            '/product/cerave-mineral-sunscreen' => 'CeraVe Mineral Sunscreen SPF 50 50ml',
            '/brand/cerave'                     => 'CeraVe Price in Bangladesh',
            '/product-category/sunscreen'       => 'Sunscreen Price in Bangladesh',
        ] as $path => $heading) {
            $html = $this->get($path)->assertOk()->getContent();
            $this->assertStringNotContainsString('<noscript>', $html, $path);
            $prerender = $this->prerender($html);
            $this->assertStringContainsString('<h1', $prerender, $path);
            $this->assertStringContainsString($heading, $prerender, $path);
            $this->assertMatchesRegularExpression('/<div id="app">\s*<div id="prerender"/', $html, 'the block sits inside #app');
        }

        $this->assertStringContainsString('Frequently asked questions', $this->prerender($this->get('/product/cerave-mineral-sunscreen')->getContent()));
    }

    public function test_the_404_page_and_private_screens_render_only_their_own_text(): void
    {
        $notFound = $this->prerender($this->get('/no-such-page')->assertNotFound()->getContent());
        $this->assertStringContainsString('Page not found', $notFound);
        $this->assertStringNotContainsString('<h2>About', $notFound);
        $this->assertStringNotContainsString('Frequently asked questions', $notFound);

        $private = $this->prerender($this->get('/account/order-history')->assertOk()->getContent());
        $this->assertStringNotContainsString('<h2>About', $private);
        $this->assertStringNotContainsString('Frequently asked questions', $private);
        $this->assertStringNotContainsString('/product/', $private);
    }

    public function test_the_homepage_prerender_lists_categories_and_brands(): void
    {
        $this->product('CeraVe Mineral Sunscreen SPF 50 50ml', 'cerave-mineral-sunscreen');

        $home = $this->prerender($this->get('/')->assertOk()->getContent());

        $site = rtrim((string) config('app.url'), '/');
        $this->assertStringContainsString('href="' . $site . '/product-category/sunscreen"', $home);
        $this->assertStringContainsString('href="' . $site . '/brand/cerave"', $home);
        $this->assertStringContainsString('Frequently asked questions', $home);
    }
}
