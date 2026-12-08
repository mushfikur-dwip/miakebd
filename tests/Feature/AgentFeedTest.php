<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * feeds:products also writes products.jsonl beside the RSS feed: one product
 * per line in the OpenAI product feed format, for shopping agents. Only
 * products with a real brand and a real photo qualify, as the spec requires.
 */
class AgentFeedTest extends TestCase
{
    use RefreshDatabase;

    private ProductCategory $category;
    private ProductBrand $brand;
    private string $dir;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://suglow.com']);
        Storage::fake('public');
        $this->dir      = storage_path('framework/testing/agent-feed-' . uniqid());
        File::ensureDirectoryExists($this->dir);
        $this->category = ProductCategory::create(['name' => 'Skin Care', 'slug' => 'skin-care', 'status' => Status::ACTIVE]);
        $this->brand    = ProductBrand::create(['name' => 'CeraVe', 'slug' => 'cerave', 'status' => Status::ACTIVE]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function product(string $name, array $attributes = []): Product
    {
        $n = ++$this->sequence;

        $product = Product::create($attributes + [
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
        $product->addMedia(UploadedFile::fake()->image('photo.jpg', 800, 800))->toMediaCollection('product');

        return $product;
    }

    /** @return array<int,array> decoded JSONL lines */
    private function lines(): array
    {
        $this->artisan('feeds:products', ['--path' => $this->dir . '/products.xml'])->assertSuccessful();
        $this->assertFileExists($this->dir . '/products.jsonl');
        $raw = array_values(array_filter(explode("\n", file_get_contents($this->dir . '/products.jsonl')), 'strlen'));

        return array_map(fn ($line) => json_decode($line, true, 512, JSON_THROW_ON_ERROR), $raw);
    }

    public function test_the_jsonl_feed_lists_branded_products_in_the_agent_format(): void
    {
        $placeholder = ProductBrand::where('is_default', true)->firstOrFail();
        $listed      = $this->product('CeraVe Foaming Cleanser 236ml', ['sku' => '8888202054517', 'seo_type' => 'face-wash']);
        $this->product('Unbranded Cleanser', ['product_brand_id' => $placeholder->id]);

        $lines = $this->lines();
        $this->assertCount(1, $lines, 'a product without a real brand cannot be listed: brand is required');
        $item = $lines[0];

        $xml = simplexml_load_file($this->dir . '/products.xml');
        $ids = [];
        foreach ($xml->channel->item as $entry) {
            $ids[] = (string) $entry->children('g', true)->id;
        }
        $this->assertContains($item['item_id'], $ids, 'the same id the RSS feed and the pixel use');

        $this->assertSame('CeraVe Foaming Cleanser 236ml', $item['title']);
        $this->assertSame('https://suglow.com/product/' . $listed->slug, $item['url']);
        $this->assertSame('CeraVe', $item['brand']);
        $this->assertSame('Suglow', $item['seller_name']);
        $this->assertSame('https://suglow.com', $item['seller_url']);
        $this->assertStringStartsWith('https://', $item['image_url']);
        $this->assertSame('out_of_stock', $item['availability']);
        $this->assertSame('1220.00 BDT', $item['price']);
        $this->assertArrayNotHasKey('sale_price', $item);
        $this->assertSame('8888202054517', $item['gtin']);
        $this->assertSame('new', $item['condition']);
        $this->assertSame('236ml', $item['size']);
        $this->assertTrue($item['is_eligible_search']);
        $this->assertFalse($item['is_eligible_checkout']);
        $this->assertSame('130.00 BDT', $item['shipping_price']);
        $this->assertTrue($item['accepts_returns']);
        $this->assertSame(7, $item['return_deadline_in_days']);
        $this->assertArrayNotHasKey('review_count', $item);
        $this->assertStringContainsString('Skin Care', $item['product_category']);
        $this->assertStringContainsString('Buy CeraVe Foaming Cleanser 236ml in Bangladesh', $item['description']);
    }

    public function test_an_offer_carries_a_sale_price_below_the_regular_price(): void
    {
        $this->product('CeraVe Moisturising Lotion 236ml', [
            'discount' => 10, 'offer_start_date' => now()->subDay(), 'offer_end_date' => now()->addDays(5),
        ]);

        $item = $this->lines()[0];

        $this->assertSame('1220.00 BDT', $item['price']);
        $this->assertSame('1098.00 BDT', $item['sale_price']);
    }
}
