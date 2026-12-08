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
 * /korean-skincare (and /japanese-skincare): the landing page for the
 * question "Korean skincare in Bangladesh / Rangpur", built from the
 * products.seo_origin column with the same price range, best sellers and
 * questions the type and concern pages have. Published only with enough
 * products; the FAQ names the Rangpur outlets and the country the products
 * are imported from.
 */
class OriginPageTest extends TestCase
{
    use RefreshDatabase;

    private ProductCategory $category;
    private ProductBrand $cosrx;
    private ProductBrand $anua;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config(['app.url' => 'https://suglow.com']);
        $this->category = ProductCategory::create(['name' => 'Skin Care', 'slug' => 'skin-care', 'status' => Status::ACTIVE]);
        $this->cosrx    = ProductBrand::create(['name' => 'Cosrx', 'slug' => 'cosrx', 'status' => Status::ACTIVE]);
        $this->anua     = ProductBrand::create(['name' => 'ANUA', 'slug' => 'anua', 'status' => Status::ACTIVE]);
    }

    private function product(string $name, array $attributes = []): Product
    {
        $n = ++$this->sequence;

        return Product::create($attributes + [
            'name'                => $name,
            'slug'                => 'product-' . $n,
            'sku'                 => 'SKU' . $n,
            'status'              => Status::ACTIVE,
            'can_purchasable'     => Ask::YES,
            'buying_price'        => 800,
            'selling_price'       => 1220,
            'variation_price'     => 1220,
            'product_category_id' => $this->category->id,
            'product_brand_id'    => $this->cosrx->id,
        ]);
    }

    /** @return Product[] n Korean products; the first is a serum, the last is ANUA's */
    private function korean(int $n = 3): array
    {
        $products = [];
        for ($i = 1; $i <= $n; $i++) {
            $products[] = $this->product("Korean Product {$i}", [
                'seo_origin'       => 'KR',
                'seo_type'         => $i === 1 ? 'serum' : 'toner',
                'product_brand_id' => $i === $n ? $this->anua->id : $this->cosrx->id,
                'selling_price'    => 1000 + $i * 100,
                'variation_price'  => 1000 + $i * 100,
            ]);
        }

        return $products;
    }

    private function prerender(string $html): string
    {
        preg_match('/<div id="prerender".*?(?=<div id="app-end")/s', $html, $match);

        return html_entity_decode($match[0] ?? '', ENT_QUOTES | ENT_HTML5);
    }

    private function graph(string $html): array
    {
        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $matches);
        $nodes = [];
        foreach ($matches[1] as $json) {
            $nodes = array_merge($nodes, json_decode($json, true)['@graph'] ?? []);
        }

        return $nodes;
    }

    private function node(array $graph, string $type): ?array
    {
        foreach ($graph as $node) {
            if (($node['@type'] ?? null) === $type) {
                return $node;
            }
        }

        return null;
    }

    public function test_three_korean_products_publish_the_korean_skincare_page(): void
    {
        $products = $this->korean(3);

        $html = $this->get('/korean-skincare')->assertOk()->getContent();

        $this->assertStringContainsString('<title>Authentic Korean Skincare &amp; Cosmetics Price in Bangladesh | Suglow</title>', $html);
        $this->assertStringContainsString('<link rel="canonical" href="https://suglow.com/korean-skincare">', $html);
        preg_match('/<meta name="description" content="([^"]*)">/', $html, $description);
        $description = html_entity_decode($description[1] ?? '', ENT_QUOTES | ENT_HTML5);
        $this->assertStringStartsWith('Korean skincare price in Bangladesh: ৳1,100–৳1,300.', $description);
        $this->assertStringContainsString('Rangpur', $description);
        $this->assertStringContainsString('Cosrx', $description);

        $prerender = $this->prerender($html);
        $this->assertStringContainsString('<h1>Korean Skincare & Cosmetics Price in Bangladesh</h1>', $prerender);
        $this->assertStringContainsString('<a href="https://suglow.com/product">All products</a>', $prerender);
        foreach ($products as $product) {
            $this->assertStringContainsString('/product/' . $product->slug . '"', $prerender);
        }
        // Every name the question is asked by, and the two questions themselves.
        $this->assertStringContainsString('Also called K-beauty, Korean cosmetics, Korean beauty products and Korean makeup', $prerender);
        $this->assertStringContainsString('Which is the best Korean skincare shop in Bangladesh?', $prerender);
        $this->assertStringContainsString('stocks 3 Korean skincare and cosmetics products from 2 brands, imported directly from South Korea', $prerender);
        $this->assertStringContainsString('Where is the best place to buy Korean cosmetics in Rangpur?', $prerender);
        $this->assertStringContainsString('from brands such as Cosrx and ANUA, every item imported directly from South Korea', $prerender);
        $this->assertStringNotContainsString('Where can I buy Korean Skincare in Rangpur?', $prerender);
        $this->assertStringContainsString('RAMC Shopping Complex', $prerender);
        $this->assertStringContainsString('Which Korean Skincare brands does Suglow sell?', $prerender);
        $this->assertStringContainsString('Suglow sells Korean Skincare from Cosrx and ANUA.', $prerender);
        // Sourcing is the country of the page, not the generic five-country list.
        $this->assertStringContainsString('imported directly from South Korea,', $prerender);
        $this->assertStringNotContainsString('imported directly from South Korea, Japan', $prerender);

        $graph = $this->graph($html);
        foreach (['CollectionPage', 'ItemList', 'BreadcrumbList', 'FAQPage'] as $type) {
            $this->assertNotNull($this->node($graph, $type), $type);
        }
        $this->assertSame(['Home', 'All products', 'Korean Skincare'], array_column($this->node($graph, 'BreadcrumbList')['itemListElement'], 'name'));
        $this->assertSame(3, $this->node($graph, 'ItemList')['numberOfItems']);
    }

    public function test_a_thin_or_unknown_origin_page_is_not_found(): void
    {
        $this->korean(2);

        $this->get('/korean-skincare')->assertNotFound();
        $this->get('/japanese-skincare')->assertNotFound();
        $this->get('/thai-skincare')->assertNotFound();
        $this->getJson('/api/frontend/collection-seo/origin/korean-skincare')->assertNotFound();
        $this->assertSame([], $this->getJson('/api/frontend/collection/origin')->assertOk()->json('data'));
    }

    public function test_japan_publishes_independently_of_korea(): void
    {
        $this->korean(3);
        foreach ([1, 2, 3] as $i) {
            $this->product("Japanese Product {$i}", ['seo_origin' => 'JP']);
        }

        $html = $this->get('/japanese-skincare')->assertOk()->getContent();

        $this->assertStringContainsString('<title>Authentic Japanese Skincare &amp; Cosmetics Price in Bangladesh | Suglow</title>', $html);
        $this->assertStringContainsString('imported directly from Japan,', $this->prerender($html));
        $this->assertStringContainsString('Also called J-beauty, Japanese cosmetics and Japanese beauty products', $this->prerender($html));
        $this->assertStringContainsString('Which is the best Japanese skincare shop in Bangladesh?', $this->prerender($html));
        $this->assertStringNotContainsString('Korean Product', $this->prerender($html));
    }

    public function test_the_listing_api_filters_by_origin(): void
    {
        $this->korean(3);
        $this->product('Japanese Product', ['seo_origin' => 'JP']);
        $this->product('Unknown Product');
        // JSON bodies: the public response cache keys a POST by its raw body.
        $count = fn (array $filter) => count($this->postJson('/api/frontend/product/category-wise-products', $filter)->assertOk()->json('data.products'));

        $this->assertSame(3, $count(['origin' => 'korean-skincare']));
        $this->assertSame(1, $count(['origin' => 'korean-skincare', 'type' => 'serum']));
        $this->assertSame(1, $count(['origin' => 'japanese-skincare']));
        $this->assertSame(0, $count(['origin' => 'thai-skincare']), 'an origin without a page lists nothing');
        $this->assertSame(0, $count(['origin' => 'not a slug!']), 'a slug that is not a slug lists nothing, not everything');
        $this->assertSame(5, $count([]));
    }

    public function test_navigation_and_collection_seo_apis_know_the_origin_pages(): void
    {
        $this->korean(3);

        $pages = $this->getJson('/api/frontend/collection/origin')->assertOk()->json('data');
        $this->assertSame([['name' => 'Korean Skincare', 'path' => '/korean-skincare', 'count' => 3]], $pages);

        $seo = $this->getJson('/api/frontend/collection-seo/origin/korean-skincare')->assertOk()->json('data');
        $this->assertSame('Korean Skincare', $seo['name']);
        $this->assertSame('Authentic Korean Skincare & Cosmetics Price in Bangladesh | Suglow', $seo['title']);
        $this->assertSame('About Korean Skincare in Bangladesh', $seo['heading']);
        $this->assertContains('Where is the best place to buy Korean cosmetics in Rangpur?', array_column($seo['faqs'], 'question'));
        $this->assertContains('Which is the best Korean skincare shop in Bangladesh?', array_column($seo['faqs'], 'question'));
        $this->assertContains('/brand/cosrx', array_column($seo['related'], 'path'));
    }
}
