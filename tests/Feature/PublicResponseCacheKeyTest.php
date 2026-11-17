<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * What the public catalogue cache is allowed to store a copy under.
 *
 * The cache store on the server is the MySQL `cache` table, and the key used
 * to hash the whole request URI and body: an anonymous caller could append
 * ?nonce=<random> in a loop and each request wrote another row of product JSON
 * into the production database. The key is built from the route and the
 * parameters the storefront really sends now, and a request carrying anything
 * else is answered without touching the cache at all.
 */
class PublicResponseCacheKeyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // On the server the store is the MySQL `cache` table and each stored
        // copy is a row; the array store counts the same copies in memory
        // (this worktree's vendor has no DatabaseStore).
        config(['cache.default' => 'array']);

        ProductCategory::create(['name' => 'Skin Care', 'slug' => 'skin-care', 'status' => Status::ACTIVE]);
    }

    private function product(string $name, int $n): Product
    {
        return Product::create([
            'name'            => $name,
            'slug'            => 'p-' . $n,
            'sku'             => 'SKU' . $n,
            'status'          => Status::ACTIVE,
            'can_purchasable' => Ask::YES,
            'buying_price'    => 100,
            'selling_price'   => 100 + $n,
            'variation_price' => 100 + $n,
        ]);
    }

    /** Stored copies of public responses, the version counter excluded. */
    private function storedCopies(): int
    {
        $keys = array_keys(Cache::store('array')->getStore()->all(false));

        return count(array_filter(
            $keys,
            fn ($key) => str_contains($key, 'public-api:') && !str_contains($key, 'public-api:version')
        ));
    }

    /** The whole attack: one anonymous loop, a row of product JSON per request. */
    public function test_an_unknown_query_parameter_stores_nothing(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $response = $this->getJson('/api/frontend/product-category?paginate=0&status=5&nonce=' . $i)->assertOk();

            $this->assertFalse($response->headers->has('X-Cache'), 'nonce request ' . $i);
        }

        $this->assertSame(0, $this->storedCopies());
    }

    /** A typed search term is a new value on every keystroke, so it is not stored either. */
    public function test_a_search_term_stores_nothing(): void
    {
        $this->product('Lipstick', 1);

        foreach (['lip', 'lips', 'lipst', 'lipstick'] as $term) {
            $response = $this->getJson('/api/frontend/product?paginate=0&name=' . $term)->assertOk();

            $this->assertFalse($response->headers->has('X-Cache'), $term);
        }

        $this->assertSame(0, $this->storedCopies());
    }

    /** An over-long value cannot be a legitimate slug or id. */
    public function test_an_over_long_value_stores_nothing(): void
    {
        $response = $this->getJson('/api/frontend/product-category?paginate=0&status=' . str_repeat('9', 300))->assertOk();

        $this->assertFalse($response->headers->has('X-Cache'));
        $this->assertSame(0, $this->storedCopies());
    }

    /** The point of the cache: the same request twice is one copy and one query. */
    public function test_the_same_request_twice_is_one_stored_copy(): void
    {
        $this->getJson('/api/frontend/product-category?paginate=0&status=5')->assertOk()->assertHeader('X-Cache', 'MISS');
        $this->getJson('/api/frontend/product-category?paginate=0&status=5')->assertOk()->assertHeader('X-Cache', 'HIT');

        $this->assertSame(1, $this->storedCopies());
    }

    /** An over-narrow whitelist would serve page 1 to a shopper asking for page 2. */
    public function test_each_page_keeps_its_own_copy(): void
    {
        $this->product('Alpha Cream', 1);
        $this->product('Beta Cream', 2);

        $first  = $this->getJson('/api/frontend/product?paginate=1&per_page=1&page=1&order_column=id&order_type=asc')->assertOk();
        $second = $this->getJson('/api/frontend/product?paginate=1&per_page=1&page=2&order_column=id&order_type=asc')->assertOk();

        $this->assertSame('Alpha Cream', $first->json('data.0.name'));
        $this->assertSame('Beta Cream', $second->json('data.0.name'));
        $this->assertSame(2, $this->storedCopies());

        $again = $this->getJson('/api/frontend/product?paginate=1&per_page=1&page=1&order_column=id&order_type=asc')
            ->assertOk()->assertHeader('X-Cache', 'HIT');
        $this->assertSame('Alpha Cream', $again->json('data.0.name'));
    }

    /** The listing POST: the body the shop sends is cached, junk in it is not. */
    public function test_the_listing_post_caches_the_body_the_storefront_sends(): void
    {
        $this->product('Alpha Cream', 1);

        $body = [
            'page' => 1, 'paginate' => 1, 'per_page' => 30, 'status' => 5, 'name' => null,
            'brand' => [], 'brand_slug' => null, 'type' => null, 'concern' => null, 'origin' => null,
            'variation' => [], 'min_price' => null, 'max_price' => null, 'sort_by' => null, 'category' => null,
        ];

        $this->postJson('/api/frontend/product/category-wise-products', $body)->assertOk()->assertHeader('X-Cache', 'MISS');
        $this->postJson('/api/frontend/product/category-wise-products', $body)->assertOk()->assertHeader('X-Cache', 'HIT');

        $this->assertSame(1, $this->storedCopies());

        // A typed term, and then a key the storefront never sends.
        $this->postJson('/api/frontend/product/category-wise-products', ['paginate' => 1, 'name' => 'alpha'] + $body)->assertOk();
        $this->postJson('/api/frontend/product/category-wise-products', ['nonce' => 'x'] + $body)->assertOk();

        $this->assertSame(1, $this->storedCopies());
    }

    /** Two shoppers on different price filters must not share a copy. */
    public function test_a_different_filter_keeps_its_own_copy(): void
    {
        $this->product('Alpha Cream', 1);

        $base = ['paginate' => 1, 'per_page' => 30, 'status' => 5];

        $this->postJson('/api/frontend/product/category-wise-products', $base + ['min_price' => 100])
            ->assertOk()->assertHeader('X-Cache', 'MISS');
        $this->postJson('/api/frontend/product/category-wise-products', $base + ['min_price' => 500])
            ->assertOk()->assertHeader('X-Cache', 'MISS');
        $this->postJson('/api/frontend/product/category-wise-products', $base + ['brand' => json_encode(['3'])])
            ->assertOk()->assertHeader('X-Cache', 'MISS');

        $this->assertSame(3, $this->storedCopies());
    }

    /**
     * The home page and the product page, exactly as the SPA calls them.
     *
     * HomeBannerComponent sends `vuex=false` (a client-only flag telling the
     * store not to commit the rows) with both hero carousels, and the flash
     * sale and related-products rails send `rand=8`. A whitelist that does not
     * know those two keys answers the busiest requests in the shop uncached -
     * which is the MySQL connection pressure this middleware exists to remove.
     */
    public function test_the_requests_the_home_page_really_sends_are_cached(): void
    {
        $this->product('Alpha Cream', 1);

        // HomeBannerComponent: the GRID and WIDE carousels.
        $slider = '/api/frontend/slider?paginate=0&order_column=id&order_type=asc&status=5&position=10&vuex=false';
        $this->getJson($slider)->assertOk()->assertHeader('X-Cache', 'MISS');
        $this->getJson($slider)->assertOk()->assertHeader('X-Cache', 'HIT');

        // ProductSectionComponent: the big promotion strip.
        $promotion = '/api/frontend/promotion?paginate=0&order_column=id&order_type=asc&type=10&status=5&vuex=false';
        $this->getJson($promotion)->assertOk()->assertHeader('X-Cache', 'MISS');
        $this->getJson($promotion)->assertOk()->assertHeader('X-Cache', 'HIT');

        // FlashSaleComponent on the home page.
        $flash = '/api/frontend/product/flash-sale-products?paginate=0&rand=8';
        $this->getJson($flash)->assertOk()->assertHeader('X-Cache', 'MISS');
        $this->getJson($flash)->assertOk()->assertHeader('X-Cache', 'HIT');

        // ProductDetailsComponent: the "you may also like" rail, on every
        // product page, plus the review window it asks the product itself for.
        $related = '/api/frontend/product/related-products/p-1?slug=p-1&rand=8';
        $this->getJson($related)->assertOk()->assertHeader('X-Cache', 'MISS');
        $this->getJson($related)->assertOk()->assertHeader('X-Cache', 'HIT');

        $show = '/api/frontend/product/show/p-1?slug=p-1&review_limit=3';
        $this->getJson($show)->assertOk()->assertHeader('X-Cache', 'MISS');
        $this->getJson($show)->assertOk()->assertHeader('X-Cache', 'HIT');
    }

    /**
     * The footer, on every page in the shop, asks the category list for the
     * featured rows only (FrontendFooterComponent). is_featured changes the
     * answer, so it has to be in the key - and the key has to know it, or the
     * one request every page makes is answered uncached.
     */
    public function test_the_footers_featured_categories_are_cached_apart(): void
    {
        ProductCategory::create([
            'name' => 'Featured Care', 'slug' => 'featured-care',
            'status' => Status::ACTIVE, 'is_featured' => 1,
        ]);

        $all      = '/api/frontend/product-category?paginate=0&order_column=id&order_type=asc&status=5';
        $featured = $all . '&is_featured=1';

        $everything = $this->getJson($all)->assertOk()->assertHeader('X-Cache', 'MISS');
        $this->assertCount(2, $everything->json('data'));

        $onlyFeatured = $this->getJson($featured)->assertOk()->assertHeader('X-Cache', 'MISS');
        $this->assertCount(1, $onlyFeatured->json('data'));

        // Each keeps its own copy: the footer's filtered list must never be
        // served to the page that asked for every category.
        $this->getJson($featured)->assertOk()->assertHeader('X-Cache', 'HIT');
        $this->assertCount(2, $this->getJson($all)->assertOk()->json('data'));
        $this->assertSame(2, $this->storedCopies());
    }

    /** The slug in the path still gives each product its own copy. */
    public function test_a_bound_route_parameter_is_part_of_the_key(): void
    {
        $this->product('Alpha Cream', 1);
        $this->product('Beta Cream', 2);

        $this->getJson('/api/frontend/product/show/p-1')->assertOk()->assertHeader('X-Cache', 'MISS');
        $this->getJson('/api/frontend/product/show/p-2')->assertOk()->assertHeader('X-Cache', 'MISS');
        $this->getJson('/api/frontend/product/show/p-1')->assertOk()->assertHeader('X-Cache', 'HIT');

        $this->assertSame(2, $this->storedCopies());
    }
}
