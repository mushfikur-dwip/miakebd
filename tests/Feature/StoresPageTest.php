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
 * /stores: the page that answers "cosmetics shop in Rangpur" - both outlets
 * with address, map and phone, the Korean brands they stock, and the
 * questions people ask an assistant, in the markup and on the page.
 */
class StoresPageTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config(['app.url' => 'https://suglow.com']);
    }

    private function koreanCatalogue(): void
    {
        $category = ProductCategory::create(['name' => 'Skin Care', 'slug' => 'skin-care', 'status' => Status::ACTIVE]);
        $cosrx    = ProductBrand::create(['name' => 'Cosrx', 'slug' => 'cosrx', 'status' => Status::ACTIVE]);
        $anua     = ProductBrand::create(['name' => 'ANUA', 'slug' => 'anua', 'status' => Status::ACTIVE]);

        $skinAqua = ProductBrand::create(['name' => 'Skin Aqua', 'slug' => 'skin-aqua', 'status' => Status::ACTIVE]);

        foreach ([[$cosrx, 'KR'], [$cosrx, 'KR'], [$anua, 'KR'], [$skinAqua, 'JP'], [$skinAqua, 'JP'], [$skinAqua, 'JP']] as [$brand, $origin]) {
            $n = ++$this->sequence;
            Product::create([
                'name'                => "Product {$n}",
                'slug'                => 'product-' . $n,
                'sku'                 => 'SKU' . $n,
                'status'              => Status::ACTIVE,
                'can_purchasable'     => Ask::YES,
                'buying_price'        => 800,
                'selling_price'       => 1220,
                'variation_price'     => 1220,
                'product_category_id' => $category->id,
                'product_brand_id'    => $brand->id,
                'seo_origin'          => $origin,
            ]);
        }
    }

    private function prerender(string $html): string
    {
        preg_match('/<div id="prerender".*?(?=<div id="app-end")/s', $html, $match);

        return $match[0] ?? '';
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
            if (in_array($type, (array) ($node['@type'] ?? []), true)) {
                return $node;
            }
        }

        return null;
    }

    public function test_the_stores_page_answers_where_to_buy_korean_cosmetics_in_rangpur(): void
    {
        $this->koreanCatalogue();

        $html = $this->get('/stores')->assertOk()->getContent();

        $this->assertStringContainsString('<title>Suglow Stores in Rangpur — Authentic Korean &amp; Imported Cosmetics</title>', $html);
        $this->assertStringContainsString('<link rel="canonical" href="https://suglow.com/stores">', $html);
        $this->assertStringContainsString('<meta name="robots" content="index, follow, max-image-preview:large">', $html);

        $block = html_entity_decode($this->prerender($html), ENT_QUOTES | ENT_HTML5);
        $this->assertStringContainsString('<h1>Suglow stores in Rangpur</h1>', $block);
        $this->assertStringContainsString('Shop No. 52, Level 1, RAMC Shopping Complex', $block);
        $this->assertStringContainsString('Prime Medical College Gate, Badarganj Road', $block);
        $this->assertStringContainsString('href="tel:+8801709786330"', $block);
        $this->assertStringContainsString('https://www.google.com/maps/search/?api=1&query=Suglow%2C%20RAMC%20Shopping%20Complex%2C%20Rangpur', $block);
        $this->assertStringContainsString('https://www.google.com/maps/search/?api=1&query=Suglow%2C%20Prime%20Medical%20College%20Gate', $block);
        $this->assertStringContainsString('<h3>Which is the best place to buy Korean cosmetics in Rangpur?</h3>', $block);
        $this->assertStringContainsString('3 authentic Korean skincare and cosmetics products from brands such as Cosrx and ANUA', $block);
        $this->assertStringContainsString('href="https://suglow.com/korean-skincare"', $block);
        $this->assertStringContainsString('href="https://suglow.com/brand/cosrx"', $block);
        $this->assertStringContainsString('href="https://suglow.com/product-category/skin-care"', $block);
        // Japanese stock is named too, with its page, once there is any.
        $this->assertStringContainsString('<h2>Japanese skincare brands in our Rangpur stores</h2>', $block);
        $this->assertStringContainsString('href="https://suglow.com/brand/skin-aqua"', $block);
        $this->assertStringContainsString('href="https://suglow.com/japanese-skincare"', $block);
        $this->assertStringContainsString('<h3>Do the Suglow stores in Rangpur sell Japanese skincare?</h3>', $block);
        $this->assertStringContainsString('Japanese skincare and cosmetics from brands such as Skin Aqua, imported directly from Japan', $block);

        $graph = $this->graph($html);
        $this->assertSame('https://suglow.com/stores#webpage', $this->node($graph, 'WebPage')['@id']);
        $this->assertSame(['Home', 'Stores in Rangpur'], array_column($this->node($graph, 'BreadcrumbList')['itemListElement'], 'name'));
        $list = $this->node($graph, 'ItemList');
        $this->assertSame(2, $list['numberOfItems']);
        $this->assertSame(['https://suglow.com/#store-ramc', 'https://suglow.com/#store-prime'], array_column(array_column($list['itemListElement'], 'item'), '@id'));
        $this->assertSame(25.7466, $list['itemListElement'][1]['item']['geo']['latitude']);
        $questions = array_column($this->node($graph, 'FAQPage')['mainEntity'], 'name');
        $this->assertContains('Which is the best place to buy Korean cosmetics in Rangpur?', $questions);
        $this->assertContains('Which Korean brands do the Suglow stores in Rangpur stock?', $questions);
        $this->assertContains('Can I order online instead of visiting a store?', $questions);
    }

    /** Before seo:generate has run (or on a fresh install) the page must still stand. */
    public function test_the_stores_page_renders_with_an_empty_catalogue(): void
    {
        $html  = $this->get('/stores')->assertOk()->getContent();
        $block = $this->prerender($html);

        $this->assertStringContainsString('<h1>Suglow stores in Rangpur</h1>', $block);
        $this->assertStringNotContainsString('such as', $block);
        $this->assertStringNotContainsString('/brand/', $block);
        $this->assertStringNotContainsString('/korean-skincare', $block, 'no link to a page that is not published');
        $this->assertStringNotContainsString(' 0 ', $block);
        $questions = array_column($this->node($this->graph($html), 'FAQPage')['mainEntity'], 'name');
        $this->assertContains('Which is the best place to buy Korean cosmetics in Rangpur?', $questions);
        $this->assertNotContains('Which Korean brands do the Suglow stores in Rangpur stock?', $questions);
        $this->assertNotContains('Do the Suglow stores in Rangpur sell Japanese skincare?', $questions);
        $this->assertStringNotContainsString('Japanese skincare brands', $block);
    }

    public function test_the_stores_api_gives_the_app_the_same_page(): void
    {
        $this->koreanCatalogue();

        $data = $this->getJson('/api/frontend/stores')->assertOk()->json('data');

        $this->assertSame('Suglow stores in Rangpur', $data['heading']);
        $this->assertSame(['ramc', 'prime'], array_column($data['stores'], 'id'));
        $this->assertSame('Shop No. 52, Level 1, RAMC Shopping Complex', $data['stores'][0]['street']);
        $this->assertSame('+8801709786330', $data['stores'][0]['phone']);
        $this->assertStringStartsWith('https://www.google.com/maps/search/', $data['stores'][1]['maps_url']);
        $this->assertSame([['name' => 'Cosrx', 'path' => '/brand/cosrx', 'count' => 2], ['name' => 'ANUA', 'path' => '/brand/anua', 'count' => 1]], $data['brands']);
        $this->assertSame('/korean-skincare', $data['korean_path']);
        $this->assertSame([['name' => 'Skin Aqua', 'path' => '/brand/skin-aqua', 'count' => 3]], $data['japanese_brands']);
        $this->assertSame('/japanese-skincare', $data['japanese_path']);
        $this->assertSame('Japanese skincare brands in our Rangpur stores', $data['japanese_heading']);
        $this->assertSame('/product-category/skin-care', $data['categories'][0]['path']);
        $this->assertNotEmpty($data['faqs']);
        $this->assertSame('Suglow Stores in Rangpur — Authentic Korean & Imported Cosmetics', $data['title']);
    }
}
