<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Support\StorefrontPaths;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * /product-type/{slug} and /concern/{slug}: landing pages built from the
 * derived product columns, with the same price range, best sellers and
 * questions brand and category pages have. Published only with enough
 * products, and never for a topic that already has a category page.
 */
class CollectionPageTest extends TestCase
{
    use RefreshDatabase;

    private ProductCategory $category;
    private ProductBrand $brand;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->category = ProductCategory::create(['name' => 'Skin Care', 'slug' => 'skin-care', 'status' => Status::ACTIVE]);
        $this->brand    = ProductBrand::create(['name' => 'CeraVe', 'slug' => 'cerave', 'status' => Status::ACTIVE]);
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
            'product_brand_id'    => $this->brand->id,
        ]);
    }

    /** Three serums (one for acne), one toner, three sunscreens. */
    private function catalogue(): array
    {
        return [
            'serums' => [
                $this->product('CeraVe Serum One 30ml', ['seo_type' => 'serum', 'seo_concerns' => ',acne,']),
                $this->product('CeraVe Serum Two 30ml', ['seo_type' => 'serum']),
                $this->product('CeraVe Serum Three 30ml', ['seo_type' => 'serum']),
            ],
            'toner' => $this->product('CeraVe Toner 200ml', ['seo_type' => 'toner']),
            'sunscreens' => [
                $this->product('CeraVe Sunscreen One', ['seo_type' => 'sunscreen']),
                $this->product('CeraVe Sunscreen Two', ['seo_type' => 'sunscreen']),
                $this->product('CeraVe Sunscreen Three', ['seo_type' => 'sunscreen']),
            ],
        ];
    }

    private function graphTypes(string $html): array
    {
        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $matches);
        $types = [];
        foreach ($matches[1] as $json) {
            foreach (json_decode($json, true)['@graph'] ?? [] as $node) {
                $types[] = $node['@type'];
            }
        }

        return $types;
    }

    private function prerender(string $html): string
    {
        preg_match('/<div id="prerender".*?(?=<div id="app-end")/s', $html, $match);

        return $match[0] ?? '';
    }

    public function test_a_type_with_three_products_has_a_page_with_schema_and_questions(): void
    {
        $catalogue = $this->catalogue();
        $html      = $this->get('/product-type/serum')->assertOk()->getContent();

        $this->assertStringContainsString('<title>Serum Price in Bangladesh | Buy Online — Suglow</title>', $html);
        $this->assertStringContainsString('<link rel="canonical" href="' . rtrim(config('app.url'), '/') . '/product-type/serum">', $html);
        foreach (['CollectionPage', 'ItemList', 'BreadcrumbList', 'FAQPage'] as $type) {
            $this->assertContains($type, $this->graphTypes($html), $type);
        }
        $prerender = $this->prerender($html);
        $this->assertStringContainsString('<h1>Serum Price in Bangladesh</h1>', $prerender);
        foreach ($catalogue['serums'] as $serum) {
            $this->assertStringContainsString('/product/' . $serum->slug . '"', $prerender);
        }
        $this->assertStringContainsString('How much do Serum products cost in Bangladesh?', $prerender);
        $this->assertStringNotContainsString('/product/' . $catalogue['toner']->slug . '"', $prerender);
    }

    public function test_a_concern_with_three_products_has_a_page_of_its_own(): void
    {
        foreach (['One', 'Two', 'Three'] as $n) {
            $this->product("CeraVe Acne Gel {$n}", ['seo_type' => 'moisturizer', 'seo_concerns' => ',acne,']);
        }

        $html = $this->get('/concern/acne')->assertOk()->getContent();

        $this->assertStringContainsString('<title>Acne &amp; Pimples Products in Bangladesh | Suglow</title>', $html);
        $this->assertStringContainsString('<h1>Acne &amp; Pimples products in Bangladesh</h1>', $this->prerender($html));
        $this->assertContains('FAQPage', $this->graphTypes($html));
    }

    public function test_a_type_or_concern_below_three_products_is_not_found(): void
    {
        $this->catalogue();

        $this->get('/concern/acne')->assertNotFound();
        $this->get('/product-type/toner')->assertNotFound();
        $this->get('/product-type/no-such-type')->assertNotFound();
        $this->get('/concern/no-such-concern')->assertNotFound();
    }

    public function test_a_type_whose_topic_is_a_category_never_gets_a_page(): void
    {
        $catalogue = $this->catalogue();

        $this->get('/product-type/sunscreen')->assertNotFound();
        $names = array_column($this->getJson('/api/frontend/collection/type')->assertOk()->json('data'), 'name');
        $this->assertNotContains('Sunscreen', $names);

        $facts = $this->getJson('/api/frontend/product/show/' . $catalogue['sunscreens'][0]->slug)->assertOk()->json('data.facts');
        $type  = array_column($facts, null, 'key')['Type'];
        $this->assertSame('Sunscreen', $type['value']);
        $this->assertNull($type['url']);
    }

    public function test_the_collection_seo_api_serves_type_pages_and_the_nav_api_lists_only_published_ones(): void
    {
        $this->catalogue();

        $serum = $this->getJson('/api/frontend/collection-seo/type/serum')->assertOk()->json('data');
        $this->assertSame('Serum', $serum['name']);
        $this->assertGreaterThanOrEqual(4, count($serum['faqs']));
        $this->assertContains('CeraVe', array_column($serum['related'], 'name'));

        $this->getJson('/api/frontend/collection-seo/type/toner')->assertNotFound();

        $this->assertSame(
            [['name' => 'Serum', 'path' => '/product-type/serum', 'count' => 3]],
            $this->getJson('/api/frontend/collection/type')->assertOk()->json('data')
        );
        $this->assertSame([], $this->getJson('/api/frontend/collection/concern')->assertOk()->json('data'));
    }

    public function test_category_and_brand_pages_list_their_types(): void
    {
        $this->catalogue();

        $category = $this->getJson('/api/frontend/collection-seo/category/skin-care')->assertOk()->json('data');
        $this->assertSame('Shop Skin Care by type', $category['types_heading']);
        $this->assertSame([['name' => 'Serum', 'path' => '/product-type/serum', 'count' => 3]], $category['types']);

        $brand = $this->getJson('/api/frontend/collection-seo/brand/cerave')->assertOk()->json('data');
        $this->assertSame('Shop CeraVe by type', $brand['types_heading']);
        $this->assertSame('Serum', $brand['types'][0]['name']);

        $this->assertStringContainsString('/product-type/serum"', $this->prerender($this->get('/product-category/skin-care')->getContent()));
    }

    public function test_the_listing_filters_by_type_and_by_concern(): void
    {
        $this->catalogue();
        // JSON bodies: the public response cache keys a POST by its raw body,
        // which form-encoded test requests leave empty.
        $count = fn (array $filter) => count($this->postJson('/api/frontend/product/category-wise-products', $filter)->assertOk()->json('data.products'));

        $this->assertSame(3, $count(['type' => 'serum']));
        $this->assertSame(1, $count(['concern' => 'acne']));
        $this->assertSame(0, $count(['type' => 'no-such-type']));
        $this->assertSame(0, $count(['type' => 'serum', 'concern' => 'dandruff']));
        $this->assertSame(7, $count([]));
    }

    public function test_listing_a_pages_types_reads_the_cached_published_list_instead_of_building_each_page(): void
    {
        $this->catalogue();
        \App\Support\CollectionMetaResolver::all(\App\Support\CollectionMetaResolver::TYPE);   // warm, as any earlier request would

        \Illuminate\Support\Facades\DB::enableQueryLog();
        $types = \App\Support\CollectionMetaResolver::typesIn([$this->category->id]);
        $queries = count(\Illuminate\Support\Facades\DB::getQueryLog());
        \Illuminate\Support\Facades\DB::disableQueryLog();

        $this->assertSame(['Serum'], array_column($types, 'name'));
        $this->assertLessThanOrEqual(2, $queries, 'one count per category, no per-type page build');
    }

    public function test_the_spa_paths_are_known_to_the_server(): void
    {
        $this->assertSame(StorefrontPaths::INDEX, StorefrontPaths::classify('product-type/serum'));
        $this->assertSame(StorefrontPaths::INDEX, StorefrontPaths::classify('concern/acne'));
    }

    public function test_product_facts_link_a_published_type_and_not_an_unpublished_one(): void
    {
        $catalogue = $this->catalogue();

        $serumFacts = array_column($this->getJson('/api/frontend/product/show/' . $catalogue['serums'][1]->slug)->json('data.facts'), null, 'key');
        $this->assertStringEndsWith('/product-type/serum', $serumFacts['Type']['url']);

        $tonerFacts = array_column($this->getJson('/api/frontend/product/show/' . $catalogue['toner']->slug)->json('data.facts'), null, 'key');
        $this->assertSame('Toner', $tonerFacts['Type']['value']);
        $this->assertNull($tonerFacts['Type']['url']);

        $acneFacts = array_column($this->getJson('/api/frontend/product/show/' . $catalogue['serums'][0]->slug)->json('data.facts'), null, 'key');
        $this->assertSame('Acne & Pimples', $acneFacts['Concern']['value']);
        $this->assertNull($acneFacts['Concern']['url'], 'one acne product: no concern page yet');
    }
}
