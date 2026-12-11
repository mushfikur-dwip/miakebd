<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Support\CollectionMetaResolver;
use App\Support\StorefrontPaths;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\ReadsSitemap;
use Tests\TestCase;

/**
 * seo-ai-6: /best/{type}-for-{concern}.
 *
 * "best sunscreen for oily skin in bangladesh", "face wash for acne price in
 * bd" - each gets an AI answer listing three to five products. The shop had a
 * page per type and a page per concern but nothing for the intersection, while
 * both columns (products.seo_type, products.seo_concerns) and the combined
 * filter already existed.
 */
class BestForPageTest extends TestCase
{
    use RefreshDatabase;
    use ReadsSitemap;

    private ProductCategory $category;
    private ProductBrand $brand;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config(['app.url' => 'https://suglow.com']);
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

    /** Stock on the shelf, so StorefrontStock::reported() says "in stock". */
    private function withStock(Product $product, int $quantity = 7): Product
    {
        \App\Models\Stock::create([
            'product_id' => $product->id, 'outlet_id' => null, 'model_type' => Product::class,
            'model_id' => $product->id, 'item_type' => Product::class, 'item_id' => $product->id,
            'quantity' => $quantity, 'status' => Status::ACTIVE,
        ]);

        return $product;
    }

    /**
     * Six sunscreens for oily skin from three brands - the least a "best of"
     * page is published for (CollectionMetaResolver::PAIR_MIN_PRODUCTS and
     * PAIR_MIN_BRANDS) - and one sunscreen that is not for oily skin.
     */
    private function catalogue(): array
    {
        $oily = [];

        foreach ([900, 1500, 1200] as $index => $price) {
            $oily[] = $this->withStock($this->product('CeraVe Sunscreen ' . ($index + 1), [
                'seo_type'        => 'sunscreen',
                'seo_concerns'    => ',oil-control,',
                'selling_price'   => $price,
                'variation_price' => $price,
                'show_stock_out'  => \App\Enums\Activity::DISABLE,
            ]));
        }

        // Dearer than the cheapest CeraVe ones, so the answers that name the
        // lowest-priced products still name those.
        foreach (['Cosrx' => [1300, 1350], 'Anua' => [1400]] as $brandName => $prices) {
            $brand = ProductBrand::create(['name' => $brandName, 'slug' => strtolower($brandName), 'status' => Status::ACTIVE]);

            foreach ($prices as $index => $price) {
                $oily[] = $this->withStock($this->product($brandName . ' Sunscreen ' . ($index + 1), [
                    'seo_type'         => 'sunscreen',
                    'seo_concerns'     => ',oil-control,',
                    'selling_price'    => $price,
                    'variation_price'  => $price,
                    'product_brand_id' => $brand->id,
                    'show_stock_out'   => \App\Enums\Activity::DISABLE,
                ]));
            }
        }

        return [
            'oily'  => $oily,
            'other' => $this->product('CeraVe Sunscreen Rich', ['seo_type' => 'sunscreen', 'seo_concerns' => ',hydration,']),
        ];
    }

    private function prerender(string $html): string
    {
        preg_match('/<div id="prerender".*?(?=<div id="app-end")/s', $html, $match);

        return $match[0] ?? '';
    }

    /** @return array<int,array<string,mixed>> */
    private function graph(string $html): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches);
        $nodes = [];

        foreach ($matches[1] as $json) {
            foreach (json_decode($json, true)['@graph'] ?? [] as $node) {
                $nodes[] = $node;
            }
        }

        return $nodes;
    }

    private function node(string $html, string $type): ?array
    {
        foreach ($this->graph($html) as $node) {
            if (($node['@type'] ?? null) === $type) {
                return $node;
            }
        }

        return null;
    }

    public function test_a_combination_with_enough_products_has_its_own_page(): void
    {
        $catalogue = $this->catalogue();

        $html = $this->get('/best/sunscreen-for-oil-control')->assertOk()->getContent();

        $this->assertStringContainsString('<title>Best Sunscreen for Oil Control in Bangladesh | Suglow</title>', $html);
        $this->assertStringContainsString('<link rel="canonical" href="https://suglow.com/best/sunscreen-for-oil-control">', $html);

        $prerender = $this->prerender($html);
        $this->assertStringContainsString('<h1>Best Sunscreen for Oil Control in Bangladesh</h1>', $prerender);
        $this->assertStringContainsString('৳900–৳1,500', $prerender, 'the price range of the products that match both');

        foreach ($catalogue['oily'] as $product) {
            $this->assertStringContainsString('/product/' . $product->slug . '"', $prerender);
        }
        $this->assertStringNotContainsString('/product/' . $catalogue['other']->slug . '"', $prerender);
    }

    public function test_the_page_carries_the_same_markup_the_other_collection_pages_do(): void
    {
        $this->catalogue();

        $html = $this->get('/best/sunscreen-for-oil-control')->assertOk()->getContent();

        $list = $this->node($html, 'ItemList');
        $this->assertNotNull($list);
        $this->assertSame(6, $list['numberOfItems']);
        $this->assertCount(6, $list['itemListElement']);

        $collection = $this->node($html, 'CollectionPage');
        $this->assertSame('https://suglow.com/best/sunscreen-for-oil-control#collection', $collection['@id']);

        $trail = array_column($this->node($html, 'BreadcrumbList')['itemListElement'], 'name');
        $this->assertSame('Best Sunscreen for Oil Control', end($trail));

        $faq = array_column($this->node($html, 'FAQPage')['mainEntity'], 'name');
        $this->assertContains('Which sunscreen is best for oil control?', $faq);
    }

    public function test_the_best_question_names_the_cheapest_products_in_stock(): void
    {
        $this->catalogue();

        $prerender = $this->prerender($this->get('/best/sunscreen-for-oil-control')->assertOk()->getContent());

        $this->assertStringContainsString('Which sunscreen is best for oil control?', $prerender);
        $this->assertStringContainsString('CeraVe Sunscreen 1 (৳900)', $prerender);
        $this->assertStringContainsString('CeraVe Sunscreen 3 (৳1,200)', $prerender);
    }

    public function test_a_product_the_shop_cannot_sell_is_not_named_as_the_cheapest(): void
    {
        $this->catalogue();
        // A fourth, cheaper one that the website shows as "stock out".
        $this->product('CeraVe Sunscreen Hidden', [
            'seo_type' => 'sunscreen', 'seo_concerns' => ',oil-control,',
            'selling_price' => 400, 'variation_price' => 400,
        ]);

        $prerender = $this->prerender($this->get('/best/sunscreen-for-oil-control')->assertOk()->getContent());

        $this->assertStringContainsString('CeraVe Sunscreen 1 (৳900)', $prerender);
        $this->assertStringNotContainsString('CeraVe Sunscreen Hidden (৳400)', $prerender);
    }

    public function test_a_combination_with_too_few_products_is_a_real_404(): void
    {
        foreach ([1, 2] as $n) {
            $this->product('CeraVe Face Wash ' . $n, ['seo_type' => 'face-wash', 'seo_concerns' => ',acne,']);
        }

        $this->get('/best/face-wash-for-acne')->assertNotFound();
    }

    public function test_a_combination_that_does_not_exist_is_a_real_404(): void
    {
        $this->catalogue();

        $this->get('/best/no-such-type-for-no-such-concern')->assertNotFound();
    }

    public function test_a_malformed_best_address_is_a_real_404(): void
    {
        $this->catalogue();

        $this->get('/best/sunscreen')->assertNotFound();
    }

    public function test_the_storefront_knows_the_new_address(): void
    {
        $this->assertSame(StorefrontPaths::INDEX, StorefrontPaths::classify('/best/sunscreen-for-oil-control'));
    }

    public function test_the_published_combinations_are_advertised(): void
    {
        $this->catalogue();

        $published = array_column(CollectionMetaResolver::all(CollectionMetaResolver::PAIR), 'slug');
        $this->assertSame(['sunscreen-for-oil-control'], $published);

        $this->assertStringContainsString(
            'https://suglow.com/best/sunscreen-for-oil-control',
            $this->sitemapText($this->generateSitemapInto())
        );

        $this->artisan('seo:llms')->assertSuccessful();
        $this->assertStringContainsString(
            'https://suglow.com/best/sunscreen-for-oil-control',
            (string) file_get_contents(public_path('llms.txt'))
        );
    }

    /**
     * The page a human lands on is the SPA, which asks this API for the
     * collection's own heading, intro and questions. Without it the listing
     * was headed "Explore All Products" on a page titled "Best Sunscreen for
     * Oil Control in Bangladesh".
     */
    public function test_the_collection_seo_api_heads_a_published_combination(): void
    {
        $this->catalogue();

        $response = $this->getJson('/api/frontend/collection-seo/best/sunscreen-for-oil-control')->assertOk();
        $seo      = $response->json('data');

        $this->assertSame('Best Sunscreen for Oil Control', $seo['name'], 'the h1 the listing shows');
        // The intro block's own h2, as on every other collection page.
        $this->assertSame('About Sunscreen for Oil Control in Bangladesh', $seo['heading']);
        $this->assertSame('Best Sunscreen for Oil Control in Bangladesh | Suglow', $seo['title']);
        $this->assertNotEmpty($seo['intro']);
        $this->assertContains('Which sunscreen is best for oil control?', array_column($seo['faqs'], 'question'));

        // The public response cache must still be able to key this request:
        // route parameters only, nothing typed.
        $response->assertHeader('X-Cache', 'MISS');
        $this->getJson('/api/frontend/collection-seo/best/sunscreen-for-oil-control')->assertOk()->assertHeader('X-Cache', 'HIT');
    }

    /** Too few products: no page, so no intro either. */
    public function test_the_collection_seo_api_does_not_head_an_unpublished_combination(): void
    {
        foreach ([1, 2] as $n) {
            $this->product('CeraVe Face Wash ' . $n, ['seo_type' => 'face-wash', 'seo_concerns' => ',acne,']);
        }

        $this->getJson('/api/frontend/collection-seo/best/face-wash-for-acne')->assertNotFound();
    }

    public function test_the_concern_page_links_the_combinations_it_has(): void
    {
        $this->catalogue();

        $prerender = $this->prerender($this->get('/concern/oil-control')->assertOk()->getContent());

        $this->assertStringContainsString('https://suglow.com/best/sunscreen-for-oil-control', $prerender);
        $this->assertStringContainsString('Best Sunscreen for Oil Control', $prerender);
    }
}
