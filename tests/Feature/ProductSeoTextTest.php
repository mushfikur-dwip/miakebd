<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Support\ProductNameFacts;
use App\Support\ProductSeoText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The text seo:generate writes for a product nobody wrote SEO for: a title,
 * three description blocks and keywords, all from the name and live facts.
 */
class ProductSeoTextTest extends TestCase
{
    use RefreshDatabase;

    private ProductCategory $category;
    private ProductBrand $brand;
    private ProductBrand $placeholder;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->category    = ProductCategory::create(['name' => 'Skin Care', 'slug' => 'skin-care', 'status' => Status::ACTIVE]);
        $this->brand       = ProductBrand::create(['name' => 'Enchanteur', 'slug' => 'enchanteur', 'status' => Status::ACTIVE]);
        $this->placeholder = ProductBrand::create(['name' => 'No Brand', 'slug' => 'no-brand', 'status' => Status::ACTIVE, 'is_default' => true]);
    }

    private function product(string $name, float $price = 1290, array $attributes = []): Product
    {
        $n = ++$this->sequence;

        return Product::create($attributes + [
            'name'                => $name,
            'slug'                => 'product-' . $n,
            'sku'                 => 'SKU' . $n,
            'status'              => Status::ACTIVE,
            'can_purchasable'     => Ask::YES,
            'buying_price'        => 800,
            'selling_price'       => $price,
            'variation_price'     => $price,
            'product_category_id' => $this->category->id,
            'product_brand_id'    => $this->brand->id,
        ])->load(['brand', 'category', 'variations']);
    }

    private function compose(Product $product): array
    {
        return ProductSeoText::compose($product, ProductNameFacts::parse($product->name, ['Enchanteur']));
    }

    private function blocks(string $description): array
    {
        return preg_split('/\R\s*\R/', $description);
    }

    public function test_a_full_name_yields_three_factual_blocks(): void
    {
        $text   = $this->compose($this->product('Enchanteur Perfumed Body Lotion 250ml (Charming) Made in Malaysia'));
        $blocks = $this->blocks($text['description']);

        $this->assertCount(3, $blocks);
        $this->assertSame('Enchanteur Perfumed Body Lotion 250ml (Charming) Price in Bangladesh | Suglow', $text['title']);
        $this->assertStringStartsWith('Buy Enchanteur Perfumed Body Lotion 250ml (Charming) in Bangladesh at ৳1,290.', $blocks[0]);
        $this->assertStringContainsString('made in Malaysia', $blocks[0]);
        $this->assertStringStartsWith("Q: What is Enchanteur Perfumed Body Lotion 250ml (Charming)?\n", $blocks[1]);
        $this->assertStringContainsString('body lotion', $blocks[1]);
        $this->assertSame('Product details — Brand: Enchanteur | Type: Body Lotion | Size: 250ml | Origin: Malaysia | Category: Skin Care', $blocks[2]);
        $this->assertContains('body lotion price in bangladesh', $text['keywords']);
        $this->assertContains('enchanteur', $text['keywords']);
        $this->assertContains('suglow', $text['keywords']);
    }

    public function test_a_bare_name_still_yields_clean_text(): void
    {
        $text   = $this->compose($this->product('earing jumka premium0', 1220, ['product_brand_id' => $this->placeholder->id]));
        $blocks = $this->blocks($text['description']);

        $this->assertCount(3, $blocks);
        $this->assertStringEndsWith('| Suglow', $text['title']);
        $this->assertStringStartsWith('Buy earing jumka premium in Bangladesh at ৳1,220.', $blocks[0]);
        $this->assertSame('Product details — Category: Skin Care', $blocks[2]);
        $this->assertStringNotContainsString('Brand:', $text['description']);
        $this->assertStringNotContainsString('null', $text['description']);
        $this->assertStringNotContainsString('  ', $text['description']);
        $this->assertStringNotContainsString(' .', $text['description']);
    }

    public function test_titles_are_capped_by_a_shortened_name(): void
    {
        $text = $this->compose($this->product('Pantene Pro-Vitamin Daily Moisture Renewal Gives 2x Nourishment for Moisturized Hair Shampoo 300ml Made in Thailand'));

        $this->assertLessThanOrEqual(79, mb_strlen($text['title']));
        $this->assertStringEndsWith(' Price in Bangladesh | Suglow', $text['title']);
        $this->assertStringStartsWith('Pantene Pro-Vitamin', $text['title']);
    }

    public function test_a_valid_gtin_sku_is_listed_and_an_internal_barcode_is_not(): void
    {
        $listed   = $this->compose($this->product('Enchanteur Body Lotion', 1290, ['sku' => '8888202054517']));
        $internal = $this->compose($this->product('Enchanteur Body Lotion', 1290, ['sku' => '2000000000011']));

        $this->assertStringContainsString('Barcode: 8888202054517', $this->blocks($listed['description'])[2]);
        $this->assertStringNotContainsString('Barcode:', $internal['description']);
    }
}
