<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\ProductSeo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\StocksShelves;
use Tests\TestCase;

/**
 * Every product page carries an about block, questions and a fact table built
 * from live data, published in the HTML, the API and the JSON-LD alike.
 */
class ProductSeoContentTest extends TestCase
{
    use RefreshDatabase;
    use StocksShelves;

    private ProductCategory $category;
    private ProductBrand $brand;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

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

    private function outlet(): Outlet
    {
        return Outlet::create([
            'name'     => 'Rangpur',
            'email'    => 'rangpur@example.test',
            'phone'    => '01700000000',
            'city'     => 'Rangpur',
            'state'    => 'Rangpur',
            'zip_code' => '5400',
            'address'  => 'RAMC Shopping Complex, Rangpur',
            'status'   => Status::ACTIVE,
        ]);
    }

    /** The first node of the given @type in any JSON-LD graph on the page. */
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
        $this->fail("no {$type} markup on the page");
    }

    /** The crawler-visible content block. */
    private function prerender(string $html): string
    {
        $body = explode('<body', $html)[1] ?? '';
        if (preg_match('/<div id="prerender".*?(?=<div id="app-end")/s', $body, $match)) {
            return $match[0];
        }
        preg_match('/<noscript>(.*?)<\/noscript>/s', $body, $match);

        return $match[1] ?? '';
    }

    private function questions(array $faq): array
    {
        return array_column($faq['mainEntity'], 'name');
    }

    public function test_every_product_gets_price_original_delivery_and_stock_questions(): void
    {
        $product = $this->product('Gift Hamper');   // a name no type pattern matches, so no usage question
        $html    = $this->get('/product/' . $product->slug)->assertOk()->getContent();
        $faq     = $this->node($html, 'FAQPage');

        $this->assertSame([
            'What is the price of Gift Hamper in Bangladesh?',
            'Is Gift Hamper at Suglow original?',
            'Can I buy Gift Hamper with cash on delivery?',
            'Is Gift Hamper in stock?',
            // Care:Nel is a Korean brand, so even a name that says nothing
            // about origin gets the brand's country (BrandOrigins).
            'Where is Gift Hamper made?',
        ], $this->questions($faq));
        $this->assertStringContainsString('Gift Hamper costs ৳1,220 at Suglow.', $faq['mainEntity'][0]['acceptedAnswer']['text']);
        $this->assertStringContainsString('Is Gift Hamper in stock?', $this->prerender($html));
        $this->assertStringContainsString('cash when it arrives', $this->prerender($html));
    }

    public function test_an_offer_and_an_out_of_stock_product_are_described_truthfully(): void
    {
        $offer = $this->product('Gift Hamper', [
            'discount' => 10, 'offer_start_date' => now()->subDay(), 'offer_end_date' => now()->addDays(5),
            'show_stock_out' => Activity::DISABLE,
        ]);
        $this->stockUp($offer, $this->outlet(), 4);
        $answers = array_column(array_column($this->node($this->get('/product/' . $offer->slug)->getContent(), 'FAQPage')['mainEntity'], 'acceptedAnswer'), 'text');
        $this->assertStringContainsString('Gift Hamper costs ৳1,098 at Suglow.', $answers[0]);
        $this->assertStringContainsString('the regular price is ৳1,220 and the offer ends on ' . now()->addDays(5)->format('d M Y'), $answers[0]);
        $this->assertStringContainsString('in stock now', $answers[3]);
        $this->assertStringNotContainsString('4', $answers[3], 'no stock count in an answer that gets cached');

        $gone = $this->product('Gift Box');
        $stockAnswer = array_column(array_column($this->node($this->get('/product/' . $gone->slug)->getContent(), 'FAQPage')['mainEntity'], 'acceptedAnswer'), 'text')[3];
        $this->assertStringContainsString('out of stock right now', $stockAnswer);
        $this->assertStringNotContainsString('in stock now', $stockAnswer);
    }

    public function test_a_written_question_comes_first_and_the_type_usage_note_last(): void
    {
        $product = $this->product('Care:Nel Cicavita B5 Serum 30ml', ['seo_type' => 'serum']);
        ProductSeo::create([
            'product_id'   => $product->id,
            'title'        => 'Cicavita B5 Serum | Suglow',
            'description'  => "A calming serum.\n\nQ: Does it suit oily skin?\nYes, it is light and absorbs fast.\n\nProduct details — Brand: Care:Nel",
            'meta_keyword' => '["serum"]',
        ]);

        $questions = $this->questions($this->node($this->get('/product/' . $product->slug)->assertOk()->getContent(), 'FAQPage'));

        $this->assertSame('Does it suit oily skin?', $questions[0]);
        $this->assertSame('How do I use a serum?', end($questions));
        // Where it is made is a fact; the size is already in the name, and
        // "What size is X 30ml?" - "X 30ml comes as 30ml." was filler.
        $this->assertContains('Where is Care:Nel Cicavita B5 Serum 30ml made?', $questions);
        $this->assertSame([], array_values(array_filter($questions, fn ($question) => str_starts_with($question, 'What size is'))));
    }

    public function test_facts_link_brand_and_category_and_list_size_and_origin(): void
    {
        $product = $this->product('Care:Nel Body Lotion 250ml Made in Korea', ['seo_type' => 'body-lotion']);
        $facts   = $this->getJson('/api/frontend/product/show/' . $product->slug)->assertOk()->json('data.facts');
        $byKey   = array_column($facts, null, 'key');

        $this->assertStringEndsWith('/brand/carenel', $byKey['Brand']['url']);
        $this->assertSame('Care:Nel', $byKey['Brand']['value']);
        $this->assertStringEndsWith('/product-category/skin-care', $byKey['Category']['url']);
        $this->assertSame('Body Lotion', $byKey['Type']['value']);
        $this->assertNull($byKey['Type']['url'], 'no type page exists yet, so no link');
        $this->assertSame('250ml', $byKey['Size']['value']);
        $this->assertSame('Korea', $byKey['Origin']['value']);
        $this->assertSame('7 days, free returns', $byKey['Returns']['value']);
        // The price and the delivery charge are shown elsewhere on the page
        // (owner, 2026-10-23): the table is for what the product is.
        $this->assertArrayNotHasKey('Price', $byKey);
        $this->assertArrayNotHasKey('Delivery charge', $byKey);
        $this->assertSame('Out of stock', $byKey['Availability']['value']);
    }

    /**
     * A Korean brand's product says so even when its name does not: the
     * fact table, the Product markup's countryOfOrigin and the generated
     * about text all read the brand's home country (App\Support\BrandOrigins).
     */
    public function test_a_korean_brands_product_states_its_origin_without_the_name_saying_so(): void
    {
        $product = $this->product('Care:Nel Cicavita B5 Serum 30ml');

        $facts = $this->getJson('/api/frontend/product/show/' . $product->slug)->assertOk()->json('data.facts');
        $this->assertSame('South Korea', array_column($facts, null, 'key')['Origin']['value']);

        $schema = $this->node($this->get('/product/' . $product->slug)->assertOk()->getContent(), 'Product');
        $this->assertSame(['@type' => 'Country', 'name' => 'South Korea'], $schema['countryOfOrigin']);
        $this->assertContains(['@type' => 'PropertyValue', 'name' => 'Origin', 'value' => 'South Korea'], $schema['additionalProperty']);
    }

    public function test_the_product_graph_joins_the_brand_page(): void
    {
        $product = $this->product('Care:Nel Body Lotion 250ml Made in Korea');
        $schema  = $this->node($this->get('/product/' . $product->slug)->assertOk()->getContent(), 'Product');

        $this->assertStringEndsWith('/brand/carenel#brand', $schema['brand']['@id']);
        $this->assertSame('Care:Nel', $schema['brand']['name']);
        $this->assertSame(['@type' => 'Country', 'name' => 'Korea'], $schema['countryOfOrigin']);
        $this->assertContains(['@type' => 'PropertyValue', 'name' => 'Size', 'value' => '250ml'], $schema['additionalProperty']);
    }

    public function test_the_api_carries_about_faqs_and_facts_and_details_falls_back(): void
    {
        $product = $this->product('Gift Hamper');
        $data    = $this->getJson('/api/frontend/product/show/' . $product->slug)->assertOk()->json('data');

        $this->assertStringStartsWith('Buy Gift Hamper in Bangladesh at ৳1,220.', $data['about'][0]);
        $this->assertSame('What is the price of Gift Hamper in Bangladesh?', $data['faqs'][0]['question']);
        $this->assertSame('Brand', $data['facts'][0]['key']);
        $this->assertSame('<p>' . e($data['about'][0]) . '</p>', $data['details']);

        $written = $this->product('Gift Hamper Deluxe', ['description' => '<p>Packed by hand.</p>']);
        $this->assertSame('<p>Packed by hand.</p>', $this->getJson('/api/frontend/product/show/' . $written->slug)->json('data.details'));
    }
}
