<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\ProductSeo;
use App\Support\ProductTypes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * seo-ai-2: which concerns a product is filed under.
 *
 * The /concern pages only listed products whose NAME says the concern, so
 * /concern/acne offered 36 items out of a 1,553-product catalogue. The
 * generator now reads the whole haystack a product really states (name,
 * the SEO description a person wrote, the category and the product type);
 * the page-rendering path still reads the name alone.
 */
class SeoConcernMatchTest extends TestCase
{
    use RefreshDatabase;

    private ProductCategory $category;
    private ProductBrand $brand;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->category = ProductCategory::create(['name' => 'Skin Care', 'slug' => 'skin-care', 'status' => Status::ACTIVE]);
        $this->brand    = ProductBrand::create(['name' => 'Cosrx', 'slug' => 'cosrx', 'status' => Status::ACTIVE]);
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

    public function test_a_concern_is_read_out_of_a_sentence_the_name_never_says(): void
    {
        $this->assertSame(
            [],
            ProductTypes::matchConcerns('Cosrx Advanced Snail 96 Mucin Power Essence'),
            'the name-only path must not change'
        );

        $this->assertSame(
            ['acne', 'soothing'],
            ProductTypes::matchConcernsIn('Cosrx Advanced Snail 96 Mucin Power Essence. It soothes redness and acne.')
        );
    }

    public function test_a_concern_the_text_rules_out_is_not_claimed(): void
    {
        $this->assertSame([], ProductTypes::matchConcernsIn('A gentle gel for non-acne skin'));
        $this->assertSame([], ProductTypes::matchConcernsIn('Daily cream, not for acne-prone skin'));
        $this->assertSame([], ProductTypes::matchConcernsIn('Clean formula without salicylic acid'));
        $this->assertSame([], ProductTypes::matchConcernsIn('Fragrance free of tea tree oil'));
        // The same word, stated rather than ruled out.
        $this->assertSame(['acne'], ProductTypes::matchConcernsIn('A spot gel that helps with acne'));
    }

    /**
     * "<something> free FOR <concern>" states the concern; only "free of" and
     * "free from" deny it. The guard used to read the "free" and the "for" as
     * one negation and dropped the commonest sentence in the catalogue,
     * "fragrance free for sensitive skin".
     */
    public function test_an_ingredient_left_out_does_not_rule_out_who_the_product_is_for(): void
    {
        $this->assertSame(['soothing'], ProductTypes::matchConcernsIn('Fragrance free for sensitive skin'));
        $this->assertSame(['acne'], ProductTypes::matchConcernsIn('Oil free for acne-prone skin'));
        // Still ruled out: there the ingredient itself is what is absent.
        $this->assertSame([], ProductTypes::matchConcernsIn('Fragrance free of tea tree oil'));
        $this->assertSame([], ProductTypes::matchConcernsIn('A cream free from salicylic acid'));
    }

    public function test_the_generator_files_a_product_under_the_concerns_its_own_text_states(): void
    {
        $product = $this->product('Cosrx Advanced Snail 96 Mucin Power Essence 100ml');
        ProductSeo::create([
            'product_id'   => $product->id,
            'title'        => 'Cosrx Snail Mucin Essence',
            'description'  => 'A lightweight essence that soothes redness and calms acne-prone skin.',
            'meta_keyword' => '["essence"]',
        ]);

        $this->artisan('seo:generate')->assertSuccessful();

        $this->assertSame('serum', $product->fresh()->seo_type);
        $this->assertSame(',acne,soothing,', $product->fresh()->seo_concerns);
    }

    public function test_the_category_it_sits_in_counts_towards_the_concern(): void
    {
        $sunscreens = ProductCategory::create(['name' => 'Sunscreen', 'slug' => 'sunscreen', 'status' => Status::ACTIVE]);
        $product    = $this->product('Beauty of Joseon Relief Rice Probiotics 50ml', ['product_category_id' => $sunscreens->id]);

        $this->assertSame([], ProductTypes::matchConcerns('Beauty of Joseon Relief Rice Probiotics 50ml'));

        $this->artisan('seo:generate')->assertSuccessful();

        $this->assertSame(',sun-protection,', $product->fresh()->seo_concerns);
    }

    public function test_a_generated_description_cannot_invent_a_concern_for_itself(): void
    {
        // The generated text repeats the type's definition ("keeps the skin
        // hydrated"), so reading it back would file every moisturizer under
        // Hydration on the second run. Generated rows are not a source.
        $product = $this->product('Cosrx Oil-Free Ultra Face Cream 100ml');

        $this->artisan('seo:generate')->assertSuccessful();
        $first = $product->fresh()->seo_concerns;
        $this->assertStringContainsString('hydrated', (string) $product->fresh()->seo->description);

        $this->artisan('seo:generate')->assertSuccessful();

        $this->assertSame($first, $product->fresh()->seo_concerns, 'a second run must not add concerns');
    }
}
