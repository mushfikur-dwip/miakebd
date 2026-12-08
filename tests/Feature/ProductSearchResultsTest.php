<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use App\Models\Product;
use App\Models\ProductBrand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductSearchResultsTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    private function product(string $name, array $attributes = []): Product
    {
        $n = ++$this->sequence;

        return Product::create($attributes + [
            'name' => $name, 'slug' => Str::slug($name) . '-' . $n, 'sku' => 'SKU' . $n,
            'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES,
            'buying_price' => 100, 'selling_price' => 150, 'variation_price' => 150,
        ]);
    }

    private function results(array $body): array
    {
        return $this->postJson('/api/frontend/product/category-wise-products', $body + ['paginate' => 1, 'per_page' => 30])->assertOk()->json('data');
    }

    private function names(array $body): array
    {
        return array_column($this->results($body)['products'], 'name');
    }

    public function test_bangla_banglish_and_typos_reach_the_results_page(): void
    {
        $nivea = ProductBrand::create(['name' => 'Nivea', 'slug' => 'nivea', 'status' => Status::ACTIVE]);
        $this->product('Nivea Soft Light Moisturizing Cream 100ml', ['product_brand_id' => $nivea->id]);
        $this->product('Nivea Men Dark Spot Reduction Face Wash 100g', ['product_brand_id' => $nivea->id]);
        $this->product('Garnier Men Oil Clear Face Wash 100g');
        $this->product('Parachute Advansed Coconut Hair Oil 250ml');
        $this->product('Enchanteur Perfumed Body Lotion 250ml (Charming)');

        $this->assertSame(['Nivea Soft Light Moisturizing Cream 100ml'], $this->names(['name' => 'nivia crim']));
        CachePublicResponse::flush();
        $this->assertSame(['Garnier Men Oil Clear Face Wash 100g', 'Nivea Men Dark Spot Reduction Face Wash 100g'], $this->names(['name' => 'ফেস ওয়াশ']));
        CachePublicResponse::flush();
        $this->assertSame(['Parachute Advansed Coconut Hair Oil 250ml'], $this->names(['name' => 'chuler tel']));
        CachePublicResponse::flush();
        $this->assertSame(['Enchanteur Perfumed Body Lotion 250ml (Charming)', 'Parachute Advansed Coconut Hair Oil 250ml'], $this->names(['name' => '২৫০ml']));
        CachePublicResponse::flush();
        $this->assertSame(['Nivea Men Dark Spot Reduction Face Wash 100g', 'Nivea Soft Light Moisturizing Cream 100ml'], $this->names(['name' => 'ivea']), 'today\'s mid-word hits are kept; both share a rank, so name order decides');
    }

    public function test_facets_and_count_come_from_the_matched_set(): void
    {
        $nivea = ProductBrand::create(['name' => 'Nivea', 'slug' => 'nivea', 'status' => Status::ACTIVE]);
        $dove  = ProductBrand::create(['name' => 'Dove', 'slug' => 'dove', 'status' => Status::ACTIVE]);
        $this->product('Nivea Soft Cream 100ml', ['product_brand_id' => $nivea->id]);
        $this->product('Dove Shampoo', ['product_brand_id' => $dove->id]);

        $data = $this->results(['name' => 'crim']);

        $this->assertSame(['Nivea'], array_column($data['brands'], 'name'));
        $this->assertSame(1, $data['total']);
    }

    public function test_a_chosen_sort_wins_within_the_matched_set(): void
    {
        $this->product('Nivea Soft Cream 100ml', ['selling_price' => 300, 'variation_price' => 300]);
        $this->product('Olay Day Cream 50g', ['selling_price' => 900, 'variation_price' => 900]);
        $this->product('Dove Shampoo');

        $this->assertSame(['Olay Day Cream 50g', 'Nivea Soft Cream 100ml'], $this->names(['name' => 'krim', 'sort_by' => 'price_high_to_low']));
    }

    public function test_a_photo_breaks_ties_but_never_beats_a_closer_match(): void
    {
        $temp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'suglow-search-' . bin2hex(random_bytes(6));
        File::ensureDirectoryExists($temp . '/app/public');
        $this->app->useStoragePath($temp);
        Storage::fake('public');
        config(['media-library.image_driver' => 'gd', 'media-library.image_optimizers' => []]);

        $plain   = $this->product('Nivea Men Face Wash 100g');
        $photo   = $this->product('Nivea Soft Cream 100ml');
        $exact   = $this->product('Nivia Decoy Lotion');
        $photo->addMedia(UploadedFile::fake()->image('cream.jpg', 300, 300))->toMediaCollection('product');

        // Three products, two ranks: the two spelled "Nivea" match exactly
        // (rank 0), and the decoy is reached from "nivea" by the sound-key
        // tier, so it trails at rank 1 - only two exact matches, which is
        // under ProductSearch::STRICT_LIMIT, so the loose tiers do run.
        $this->assertSame(['Nivea Soft Cream 100ml', 'Nivea Men Face Wash 100g', 'Nivia Decoy Lotion'], $this->names(['name' => 'nivea']), 'equal scores: the photographed one first');
        CachePublicResponse::flush();
        $this->assertSame('Nivia Decoy Lotion', $this->names(['name' => 'nivia'])[0], 'an exact match without a photo still leads');
    }

    public function test_a_soft_deleted_product_never_shows_even_from_a_stale_index(): void
    {
        $this->product('Dove Shampoo');
        $gone = $this->product('Dove Shampoo Gone');
        $this->assertCount(2, $this->names(['name' => 'sampu']));

        $gone->delete();                       // no admin write: the cached index still lists it

        // per_page 31 is a different request body, so a response-cache miss,
        // while the index is still the cached one that names the deleted row.
        $this->assertSame(['Dove Shampoo'], $this->names(['name' => 'sampu', 'per_page' => 31]));
    }

    public function test_emoji_only_and_filler_only_terms_answer_like_today(): void
    {
        $this->product('Madam Rose Soap');

        $this->assertSame([], $this->names(['name' => '😀 !!']));
        $this->assertSame(['Madam Rose Soap'], $this->names(['name' => 'dam']));
    }
}
