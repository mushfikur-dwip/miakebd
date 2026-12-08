<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * brands:backfill attaches products to the brand their name states, using
 * the same matcher the generated SEO text uses.
 */
class BrandBackfillTest extends TestCase
{
    use RefreshDatabase;

    private ProductCategory $category;
    private ProductBrand $placeholder;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->category = ProductCategory::create(['name' => 'Skin Care', 'slug' => 'skin-care', 'status' => Status::ACTIVE]);
        // The default-brand migration seeds the placeholder; a second one
        // would never be ProductBrand::defaultId() and the command would
        // (rightly) treat products under it as branded.
        $this->placeholder = ProductBrand::where('is_default', true)->firstOrFail();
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
            'product_brand_id'    => $this->placeholder->id,
        ]);
    }

    public function test_aliases_attach_to_the_existing_brand_without_creating_a_duplicate(): void
    {
        $cerave  = ProductBrand::create(['name' => 'CeraVe', 'slug' => 'cerave', 'status' => Status::ACTIVE]);
        $product = $this->product('Cera Ve Foaming Cleanser 236ml');

        $this->artisan('brands:backfill')->assertSuccessful();

        $this->assertSame($cerave->id, $product->fresh()->product_brand_id);
        $this->assertSame(1, ProductBrand::where('name', 'like', '%cera%')->count());
    }

    public function test_known_brands_are_created_from_the_list_only(): void
    {
        $dotKey   = $this->product('Dot and Key Watermelon Cooling Gel Face Wash');
        $dotKey2  = $this->product('Dot & Key Cica Calming Sunscreen SPF 50');
        $unknown  = $this->product('earing jumka premium0');
        $before   = ProductBrand::count();

        $this->artisan('brands:backfill')->assertSuccessful();

        $brand = ProductBrand::where('name', 'Dot & Key')->first();
        $this->assertNotNull($brand);
        $this->assertSame($brand->id, $dotKey->fresh()->product_brand_id);
        $this->assertSame($brand->id, $dotKey2->fresh()->product_brand_id);
        $this->assertSame($before + 1, ProductBrand::count(), 'exactly one brand created, none for the unknown name');
        $this->assertSame($this->placeholder->id, $unknown->fresh()->product_brand_id);
    }

    public function test_products_with_a_real_brand_are_untouched(): void
    {
        $anua    = ProductBrand::create(['name' => 'Anua', 'slug' => 'anua', 'status' => Status::ACTIVE]);
        $product = $this->product('CeraVe Hydrating Cleanser filed under Anua on purpose', ['product_brand_id' => $anua->id]);

        $this->artisan('brands:backfill')->assertSuccessful();

        $this->assertSame($anua->id, $product->fresh()->product_brand_id);
    }

    public function test_dry_run_writes_nothing_and_lists_unmatched_names(): void
    {
        $matched   = $this->product('Dot and Key Watermelon Cooling Gel Face Wash');
        $unmatched = $this->product('earing jumka premium0');
        $before    = ProductBrand::count();

        $this->artisan('brands:backfill', ['--dry-run' => true])
            ->expectsOutputToContain('earing jumka premium0')
            ->assertSuccessful();

        $this->assertSame($before, ProductBrand::count());
        $this->assertSame($this->placeholder->id, $matched->fresh()->product_brand_id);
        $this->assertSame($this->placeholder->id, $unmatched->fresh()->product_brand_id);
    }

    public function test_longest_match_wins(): void
    {
        $nivea    = ProductBrand::create(['name' => 'Nivea', 'slug' => 'nivea', 'status' => Status::ACTIVE]);
        $niveaMen = ProductBrand::create(['name' => 'Nivea Men', 'slug' => 'nivea-men', 'status' => Status::ACTIVE]);
        $men      = $this->product('Nivea Men Dark Spot Reduction Face Wash 100ml');
        $plain    = $this->product('Nivea Soft Light Moisturising Cream 200ml');

        $this->artisan('brands:backfill')->assertSuccessful();

        $this->assertSame($niveaMen->id, $men->fresh()->product_brand_id);
        $this->assertSame($nivea->id, $plain->fresh()->product_brand_id);
    }
}
