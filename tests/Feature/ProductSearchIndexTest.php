<?php

namespace Tests\Feature;

use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\ProductTag;
use App\Support\Search\ProductSearch;
use App\Support\Search\ProductSearchIndex;
use App\Support\Search\ProductSearchResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductSearchIndexTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    private function product(string $name, array $attributes = []): Product
    {
        $n = ++$this->sequence;

        return Product::create($attributes + [
            'name' => $name, 'slug' => Str::slug($name) . '-' . $n, 'sku' => 'SKU' . $n,
            'status' => Status::ACTIVE, 'buying_price' => 100, 'selling_price' => 150, 'variation_price' => 150,
        ]);
    }

    public function test_rows_carry_brand_category_chain_type_tags_and_search_words(): void
    {
        $parent  = ProductCategory::create(['name' => 'Skin Care', 'slug' => 'skin-care', 'status' => Status::ACTIVE]);
        $child   = ProductCategory::create(['name' => 'Cleansers', 'slug' => 'cleansers', 'status' => Status::ACTIVE, 'parent_id' => $parent->id]);
        $brand   = ProductBrand::create(['name' => 'CeraVe', 'slug' => 'cerave', 'status' => Status::ACTIVE]);
        $noBrand = ProductBrand::create(['name' => 'No Brand', 'slug' => 'no-brand', 'status' => Status::ACTIVE, 'is_default' => true]);

        $cerave = $this->product('CeraVe Hydrating Cleanser 236ml', ['product_brand_id' => $brand->id, 'product_category_id' => $child->id]);
        ProductTag::create(['product_id' => $cerave->id, 'name' => 'gentle']);
        $plain = $this->product('Plain Cream', ['product_brand_id' => $noBrand->id]);

        $rows = collect(ProductSearchIndex::rows())->keyBy('id');

        $this->assertSame(['CeraVe', 'Cleansers', 'Skin Care', 'Face Wash', 'gentle'], array_values(array_filter($rows[$cerave->id]['extra'])));
        $this->assertNotContains('No Brand', $rows[$plain->id]['extra']);
    }

    public function test_the_index_is_cached_until_an_admin_write_bumps_the_version(): void
    {
        $this->product('Dove Intense Repair Shampoo 340ml');
        $first = ProductSearch::forCatalogue()->search('sampu');
        $this->assertCount(1, $first->ids);

        $new = $this->product('Pantene Shampoo 300ml');
        $this->assertCount(1, ProductSearch::forCatalogue()->search('sampu')->ids, 'still the cached index');

        CachePublicResponse::flush();

        $this->assertEqualsCanonicalizing([$first->ids[0], $new->id], ProductSearch::forCatalogue()->search('sampu')->ids);
    }

    public function test_a_rebuild_overwrites_the_single_cache_entry(): void
    {
        $this->product('Dove Intense Repair Shampoo 340ml');
        ProductSearch::forCatalogue()->search('sampu');

        CachePublicResponse::flush();
        ProductSearch::forCatalogue()->search('sampu');

        $this->assertSame(
            (int) Cache::get(CachePublicResponse::VERSION_KEY),
            Cache::get(ProductSearchIndex::CACHE_KEY)['version']
        );
        $this->assertFalse(Cache::has('product-search:index:1'), 'the old per-version key scheme is gone');
    }

    public function test_a_soft_deleted_product_leaves_the_rows(): void
    {
        $gone = $this->product('Dove Shampoo');
        $gone->delete();

        $this->assertSame([], array_column(ProductSearchIndex::rows(), 'id'));
    }

    public function test_a_failing_cache_store_does_not_fail_the_search(): void
    {
        $this->product('Dove Intense Repair Shampoo 340ml');

        Cache::shouldReceive('get')->with(CachePublicResponse::VERSION_KEY, 1)->andReturn(1);
        Cache::shouldReceive('get')->with(ProductSearchIndex::CACHE_KEY)->andThrow(new \RuntimeException('disk full'));

        $this->assertCount(1, ProductSearch::forCatalogue()->search('sampu')->ids);
    }

    public function test_the_index_builds_without_the_search_terms_column(): void
    {
        Schema::table('products', fn ($table) => $table->dropColumn('search_terms'));

        $product = $this->product('Dove Intense Repair Shampoo 340ml');

        $rows = ProductSearchIndex::rows();
        $this->assertSame([$product->id], array_column($rows, 'id'));

        $this->assertCount(1, ProductSearch::forCatalogue()->search('sampu')->ids);
    }

    public function test_the_scopes_filter_and_rank_without_database_specific_sql(): void
    {
        $result = new ProductSearchResult('x', 'x', [5, 9, 2], [5 => 0, 9 => 0, 2 => 1], 'exact');

        $sql = Product::query()->searchMatched($result)->searchRanked($result)->photosFirst()->toSql();

        $this->assertStringContainsString('"products"."id" in (?, ?, ?)', str_replace('`', '"', $sql));
        $this->assertMatchesRegularExpression('/CASE WHEN products\.id IN \(\?, \?\) THEN 0 WHEN products\.id IN \(\?\) THEN 1 ELSE 2 END.*CASE WHEN EXISTS/s', $sql, 'rank order comes before the photo order');
        $this->assertSame([5, 9, 2, 5, 9, 2], array_slice(Product::query()->searchMatched($result)->searchRanked($result)->getBindings(), 0, 6));

        $empty = new ProductSearchResult('x', 'x', [], [], 'none');
        $this->assertStringNotContainsString('CASE', Product::query()->searchRanked($empty)->toSql());
    }
}
