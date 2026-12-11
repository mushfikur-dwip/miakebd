<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\ProductVariation;
use App\Support\SeoSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The facts the product and collection markup states - every one of them
 * something the page or the database really holds.
 */
class SeoStructuredDataTest extends TestCase
{
    use RefreshDatabase;

    private ProductCategory $category;
    private ProductBrand $brand;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://suglow.com']);
        $this->category = ProductCategory::create(['name' => 'Skin Care', 'slug' => 'skin-care', 'status' => Status::ACTIVE]);
        $this->brand    = ProductBrand::create(['name' => 'Care:Nel', 'slug' => 'carenel', 'status' => Status::ACTIVE]);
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

    private function withPhoto(Product $product): Product
    {
        $product->addMedia(UploadedFile::fake()->image('photo.jpg', 800, 800))->toMediaCollection('product');

        return $product->refresh();
    }

    /** @return array<string,mixed> the node of that @type in the page's @graph */
    private function node(string $html, string $type): array
    {
        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $matches);

        foreach ($matches[1] as $json) {
            foreach (json_decode($json, true)['@graph'] ?? [] as $node) {
                if (($node['@type'] ?? null) === $type) {
                    return $node;
                }
            }
        }

        $this->fail('no ' . $type . ' markup on the page');
    }

    // --- seo-tech-1: the stock placeholder is not a photo of anything -------

    public function test_a_product_without_a_photo_publishes_no_image(): void
    {
        $product = $this->product('Cleanser');

        $schema = SeoSchema::product($product->fresh());

        $this->assertArrayNotHasKey('image', $schema, 'the stock placeholder is not this product');
    }

    public function test_a_product_with_a_photo_publishes_it(): void
    {
        Storage::fake('public');

        $product = $this->withPhoto($this->product('Toner'));

        $images = SeoSchema::product($product)['image'] ?? [];

        $this->assertCount(1, $images);
        $this->assertStringNotContainsString('/images/default/', $images[0]);
    }

    // --- seo-tech-7: a product sold in two sizes has a price range ----------

    private function sized(Product $product, array $prices): Product
    {
        $attribute = \App\Models\ProductAttribute::create(['name' => 'Size']);

        foreach ($prices as $option => $price) {
            ProductVariation::create([
                'product_id'                  => $product->id,
                'product_attribute_id'        => $attribute->id,
                'product_attribute_option_id' => \App\Models\ProductAttributeOption::create(
                    ['product_attribute_id' => $attribute->id, 'name' => $option]
                )->id,
                'price'                       => $price,
                'sku'                         => $product->sku . '-' . $option,
            ]);
        }

        $product->update(['variation_price' => min($prices)]);

        return $product->fresh();
    }

    public function test_a_product_sold_in_two_sizes_publishes_the_whole_price_range(): void
    {
        $product = $this->sized($this->product('Serum'), ['30ml' => 300, '50ml' => 500]);

        $offers = SeoSchema::product($product)['offers'];

        $this->assertSame('AggregateOffer', $offers['@type']);
        $this->assertSame('300.00', $offers['lowPrice']);
        $this->assertSame('500.00', $offers['highPrice']);
        $this->assertSame(2, $offers['offerCount']);
        $this->assertSame('BDT', $offers['priceCurrency']);
        $this->assertArrayNotHasKey('price', $offers, 'a range, not one price contradicting the page');
    }

    public function test_a_discount_moves_both_ends_of_the_range(): void
    {
        $product = $this->sized($this->product('Toner', [
            'discount' => 10, 'offer_start_date' => now()->subDay(), 'offer_end_date' => now()->addDays(5),
        ]), ['30ml' => 300, '50ml' => 500]);

        $offers = SeoSchema::product($product)['offers'];

        $this->assertSame('270.00', $offers['lowPrice']);
        $this->assertSame('450.00', $offers['highPrice']);
    }

    public function test_a_product_without_variations_keeps_its_single_offer(): void
    {
        $offers = SeoSchema::product($this->product('Cleanser'))['offers'];

        $this->assertSame('Offer', $offers['@type']);
        $this->assertSame('1220.00', $offers['price']);
    }

    public function test_a_link_preview_still_carries_the_lowest_price_of_a_sized_product(): void
    {
        $product = $this->sized($this->product('Lotion'), ['30ml' => 300, '50ml' => 500]);

        $html = $this->get('/product/' . $product->slug)->assertOk()->getContent();

        $this->assertStringContainsString('<meta property="product:price:amount" content="300.00">', $html);
    }

    // --- seo-ai-8: when the facts were last confirmed -----------------------

    public function test_a_product_states_when_it_last_changed(): void
    {
        $product = $this->product('Cleanser');
        $product->forceFill(['updated_at' => now()->subDays(3)])->saveQuietly();

        $schema = SeoSchema::product($product->fresh());

        $this->assertSame(now()->subDays(3)->toIso8601String(), $schema['dateModified']);
        // No offer is running, so no expiry date is published: the shop does
        // not promise an ordinary price for any number of days.
        $this->assertArrayNotHasKey('priceValidUntil', $schema['offers']);
    }

    public function test_a_running_offer_still_states_its_own_end_date(): void
    {
        $product = $this->product('Toner', [
            'discount' => 10, 'offer_start_date' => now()->subDay(), 'offer_end_date' => now()->addDays(5),
        ]);

        $this->assertSame(
            now()->addDays(5)->toDateString(),
            SeoSchema::product($product)['offers']['priceValidUntil'],
            'the offer price really does expire then'
        );
    }

    public function test_a_category_page_states_when_its_products_last_changed(): void
    {
        $this->product('Cica Toner')->forceFill(['updated_at' => now()->subDays(9)])->saveQuietly();
        $newest = $this->product('Cica Serum');
        $newest->forceFill(['updated_at' => now()->subDays(2)])->saveQuietly();

        $collection = $this->node($this->get('/product-category/skin-care')->assertOk()->getContent(), 'CollectionPage');

        $this->assertSame(now()->subDays(2)->toIso8601String(), $collection['dateModified'] ?? null);
    }

    // --- seo-ai-3: a list entry states the price, not just a link ----------

    public function test_a_category_list_entry_states_the_price_image_brand_and_stock(): void
    {
        Storage::fake('public');

        $product = $this->withStock($this->withPhoto($this->product('Cica Serum', ['show_stock_out' => \App\Enums\Activity::DISABLE])));

        $entry = $this->node($this->get('/product-category/skin-care')->assertOk()->getContent(), 'ItemList')['itemListElement'][0];

        $this->assertSame(1, $entry['position']);
        $this->assertSame('Cica Serum', $entry['name'], 'the plain list entry is unchanged');
        $this->assertSame('https://suglow.com/product/' . $product->slug, $entry['url']);

        $item = $entry['item'];
        $this->assertSame('Product', $item['@type']);
        $this->assertSame('1220.00', $item['offers']['price']);
        $this->assertSame('BDT', $item['offers']['priceCurrency']);
        $this->assertSame('https://schema.org/InStock', $item['offers']['availability']);
        $this->assertSame('Care:Nel', $item['brand']['name']);
        $this->assertStringNotContainsString('/images/default/', $item['image']);
    }

    public function test_a_list_entry_of_a_photoless_out_of_stock_product_claims_neither(): void
    {
        $this->product('Cica Toner');

        $item = $this->node($this->get('/product-category/skin-care')->assertOk()->getContent(), 'ItemList')['itemListElement'][0]['item'];

        $this->assertArrayNotHasKey('image', $item);
        $this->assertSame('https://schema.org/OutOfStock', $item['offers']['availability']);
    }

    public function test_a_brand_list_entry_carries_the_same_facts(): void
    {
        $this->withStock($this->product('Cica Mask', ['show_stock_out' => \App\Enums\Activity::DISABLE]));

        $item = $this->node($this->get('/brand/carenel')->assertOk()->getContent(), 'ItemList')['itemListElement'][0]['item'];

        $this->assertSame('1220.00', $item['offers']['price']);
        $this->assertSame('Care:Nel', $item['brand']['name']);
        // Pins the select()-before-withSum() order: the other way round the
        // stock subquery is dropped and every row reads "out of stock".
        $this->assertSame('https://schema.org/InStock', $item['offers']['availability']);
    }

    public function test_a_concern_list_entry_carries_the_same_facts(): void
    {
        foreach (range(1, 3) as $n) {
            $this->withStock($this->product('Acne Serum ' . $n, ['seo_concerns' => ',acne,', 'show_stock_out' => \App\Enums\Activity::DISABLE]));
        }

        $item = $this->node($this->get('/concern/acne')->assertOk()->getContent(), 'ItemList')['itemListElement'][0]['item'];

        $this->assertSame('1220.00', $item['offers']['price']);
        $this->assertSame('https://schema.org/InStock', $item['offers']['availability']);
    }

    // --- seo-tech-6: the hubs had no structured data at all ----------------

    public function test_the_all_products_hub_lists_its_products(): void
    {
        $product = $this->withStock($this->product('Cica Serum', ['show_stock_out' => \App\Enums\Activity::DISABLE]));

        $html = $this->get('/product')->assertOk()->getContent();

        $this->assertSame('https://suglow.com/product#collection', $this->node($html, 'CollectionPage')['@id']);
        $this->assertSame('Home', $this->node($html, 'BreadcrumbList')['itemListElement'][0]['name']);

        $list = $this->node($html, 'ItemList');
        $this->assertSame(1, $list['numberOfItems']);
        $this->assertSame('https://suglow.com/product/' . $product->slug, $list['itemListElement'][0]['url']);
        $this->assertSame('1220.00', $list['itemListElement'][0]['item']['offers']['price']);
    }

    public function test_the_brand_directory_lists_its_brands(): void
    {
        $this->product('Cica Serum');

        $list = $this->node($this->get('/brands')->assertOk()->getContent(), 'ItemList');

        $this->assertSame('Care:Nel', $list['itemListElement'][0]['name']);
        $this->assertSame('Brand', $list['itemListElement'][0]['item']['@type']);
        $this->assertSame('https://suglow.com/brand/carenel', $list['itemListElement'][0]['item']['url']);
    }

    public function test_the_offers_hub_lists_only_what_is_on_offer(): void
    {
        $onOffer = $this->product('Cica Serum', [
            'discount' => 10, 'offer_start_date' => now()->subDay(), 'offer_end_date' => now()->addDays(5),
        ]);
        $this->product('Cica Toner');

        $list = $this->node($this->get('/offers')->assertOk()->getContent(), 'ItemList');

        $this->assertSame(1, $list['numberOfItems']);
        $this->assertSame('https://suglow.com/product/' . $onOffer->slug, $list['itemListElement'][0]['url']);
        $this->assertSame('1098.00', $list['itemListElement'][0]['item']['offers']['price']);
    }

    public function test_the_most_popular_hub_has_a_collection_page_and_a_trail(): void
    {
        $product = $this->product('Cica Serum');

        $html = $this->get('/most-popular')->assertOk()->getContent();

        $this->assertSame('https://suglow.com/most-popular#collection', $this->node($html, 'CollectionPage')['@id']);
        $this->assertSame(
            ['Home', 'All products', 'Most popular'],
            array_column($this->node($html, 'BreadcrumbList')['itemListElement'], 'name')
        );
        // The hub really lists its products: the ordering subquery
        // (withCount('orderCountable')) must survive the select() the row
        // query applies, or the whole answer is lost to the try/catch and the
        // page renders with no markup at all.
        $list = $this->node($html, 'ItemList');
        $this->assertSame(1, $list['numberOfItems']);
        $this->assertSame('https://suglow.com/product/' . $product->slug, $list['itemListElement'][0]['url']);
    }

    /**
     * SQLite happily sorts by a name nothing selects; MySQL answers 1054
     * "Unknown column 'order_countable_count' in order clause", and the hub's
     * whole markup then disappears into HubSchema's try/catch - on the live
     * site only. So the select list itself is pinned here, the way
     * ProductService::mostPopularProducts builds it.
     */
    public function test_the_most_popular_hub_selects_the_count_it_orders_by(): void
    {
        $this->product('Cica Serum');

        $queries = [];
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->get('/most-popular')->assertOk();

        $ordered = array_values(array_filter(
            $queries,
            fn (string $sql) => str_contains($sql, 'order by "order_countable_count"')
        ));

        $this->assertNotEmpty($ordered, 'the hub must list its products most-ordered first');

        foreach ($ordered as $sql) {
            $this->assertStringContainsString('as "order_countable_count"', $sql,
                'MySQL rejects an ORDER BY on an alias the select list does not carry');
        }
    }

    public function test_an_empty_hub_emits_no_item_list(): void
    {
        $html = $this->get('/offers')->assertOk()->getContent();

        $this->assertStringContainsString('"@type":"CollectionPage"', $html);
        $this->assertStringNotContainsString('"@type":"ItemList"', $html, 'an empty list is worse than none');
    }

    // --- seo-ai-7: the rating a crawler can read without JavaScript --------

    private function prerender(string $html): string
    {
        preg_match('/<div id="prerender"(.*?)(?=<div id="app-end")/s', explode('<body>', $html)[1] ?? '', $match);

        return $match[1] ?? '';
    }

    private function review(Product $product, int $star, string $text, int $daysAgo = 0): void
    {
        $n    = ++$this->sequence;
        $user = \App\Models\User::create([
            'name' => 'Shopper ' . $n, 'username' => 'shopper' . $n, 'email' => 'shopper' . $n . '@example.com',
            'password' => bcrypt('secret123'), 'phone' => '0170000' . str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);

        \App\Models\ProductReview::create([
            'product_id' => $product->id,
            'user_id'    => $user->id,
            'star'       => $star,
            'review'     => $text,
        ])->forceFill(['created_at' => now()->subDays($daysAgo)])->saveQuietly();
    }

    public function test_a_reviewed_product_states_its_rating_in_the_crawler_html(): void
    {
        $product = $this->product('Cica Cleanser');
        $this->review($product, 5, 'Skin feels calm after two weeks.', 9);
        $this->review($product, 4, 'Good but the bottle is small.', 5);
        $this->review($product, 5, 'Gentle and it really works.', 1);

        $html = $this->get('/product/' . $product->slug)->assertOk()->getContent();
        $text = $this->prerender($html);

        $this->assertStringContainsString('out of 5 from 3 customer reviews', $text);
        $this->assertStringContainsString('What do customers say about Cica Cleanser?', $text);
        $this->assertStringContainsString('Gentle and it really works.', $text, 'the newest review in its own words');
        $this->assertSame(4.67, $this->node($html, 'Product')['aggregateRating']['ratingValue']);
    }

    public function test_a_product_with_no_reviews_claims_no_rating(): void
    {
        $product = $this->product('Cica Toner');

        $html = $this->get('/product/' . $product->slug)->assertOk()->getContent();

        $this->assertStringNotContainsString('out of 5 from', $html);
        $this->assertStringNotContainsString('What do customers say', $html);
        $this->assertArrayNotHasKey('aggregateRating', $this->node($html, 'Product'));
    }

    // --- seo-ai-10: this product's own how-to-use, not the type's ----------

    /** @return array<string,string> answers keyed by question */
    private function faqs(Product $product): array
    {
        return collect(\App\Support\ProductSeoContent::build($product->fresh())['faqs'])
            ->pluck('answer', 'question')
            ->all();
    }

    public function test_a_written_how_to_use_block_answers_the_usage_question(): void
    {
        $product = $this->product('Cica Serum', ['seo_type' => 'serum']);
        \App\Models\ProductSeo::create([
            'product_id'  => $product->id,
            'title'       => 'Cica Serum | Suglow',
            'description' => "A calming serum.\n\nHow to use — Press two drops onto damp skin morning and night, before moisturiser.\n\nProduct details — Brand: Care:Nel",
            'meta_keyword' => '["serum"]',
        ]);

        $faqs = $this->faqs($product);

        $this->assertSame(
            'Press two drops onto damp skin morning and night, before moisturiser.',
            $faqs['How do I use Cica Serum?'] ?? null
        );
        $this->assertArrayNotHasKey('How do I use a serum?', $faqs, 'the generic sentence is replaced, not repeated');
    }

    public function test_a_product_without_its_own_block_keeps_the_type_sentence(): void
    {
        $product = $this->product('Plain Serum', ['seo_type' => 'serum']);

        $this->assertArrayHasKey('How do I use a serum?', $this->faqs($product));
    }

    // --- seo-ai-4 (step 1): no hreflang for a language we do not serve -----

    public function test_a_page_claims_no_bangla_version_it_does_not_have(): void
    {
        $product = $this->product('Cica Serum');

        $html = $this->get('/product/' . $product->slug)->assertOk()->getContent();

        preg_match_all('/<link rel="alternate" hreflang="([^"]+)"/', $html, $matches);

        $this->assertSame(['en', 'x-default'], $matches[1]);
        $this->assertStringContainsString('<html dir="ltr" lang="en"', $html, 'the HTML really is English');
    }

    public function test_a_photoless_product_page_shares_the_brand_card_not_the_placeholder(): void
    {
        $product = $this->product('Mask');

        $html = $this->get('/product/' . $product->slug)->assertOk()->getContent();

        preg_match('/<meta property="og:image" content="([^"]*)"/', $html, $image);
        $this->assertStringNotContainsString('/images/default/', (string) ($image[1] ?? ''));
        $this->assertStringContainsString('og-suglow.jpg', (string) ($image[1] ?? ''));
    }
}
