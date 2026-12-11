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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * What `feeds:products` leaves out, and why - the hourly cron writes nobody's
 * stdout, so the counts and the offending product ids have to reach the log.
 * And a product whose brand is only stated in its name is still a branded
 * product: the agent feed reads the name rather than dropping it.
 */
class SeoFeedHealthTest extends TestCase
{
    use RefreshDatabase;

    private ProductCategory $category;
    private ProductBrand $brand;
    private ProductBrand $placeholder;
    private string $dir;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://suglow.com']);
        Storage::fake('public');
        $this->dir         = storage_path('framework/testing/feed-health-' . uniqid());
        File::ensureDirectoryExists($this->dir);
        $this->category    = ProductCategory::create(['name' => 'Skin Care', 'slug' => 'skin-care', 'status' => Status::ACTIVE]);
        $this->brand       = ProductBrand::create(['name' => 'CeraVe', 'slug' => 'cerave', 'status' => Status::ACTIVE]);
        $this->placeholder = ProductBrand::where('is_default', true)->firstOrFail();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function product(string $name, array $attributes = [], bool $photo = true): Product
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

        if ($photo) {
            $product->addMedia(UploadedFile::fake()->image('photo.jpg', 800, 800))->toMediaCollection('product');
        }

        return $product;
    }

    private function generate(): void
    {
        $this->artisan('feeds:products', ['--path' => $this->dir . '/products.xml'])->assertSuccessful();
    }

    /** @return array<int,array> decoded JSONL lines */
    private function lines(): array
    {
        $raw = array_values(array_filter(explode("\n", file_get_contents($this->dir . '/products.jsonl')), 'strlen'));

        return array_map(fn ($line) => json_decode($line, true, 512, JSON_THROW_ON_ERROR), $raw);
    }

    /** @return list<string> the g:id of every RSS item */
    private function itemIds(): array
    {
        $ids = [];
        foreach (simplexml_load_file($this->dir . '/products.xml')->channel->item as $entry) {
            $ids[] = (string) $entry->children('g', true)->id;
        }

        return $ids;
    }

    public function test_the_agent_feed_reads_the_brand_out_of_the_name_when_the_row_is_the_placeholder(): void
    {
        $this->product('CeraVe Foaming Cleanser 236ml');
        $derived = $this->product('Dove Micellar Vitamin Hair Boost Shampoo 330ml', ['product_brand_id' => $this->placeholder->id]);

        $this->generate();

        $brands = array_column($this->lines(), 'brand', 'item_id');
        $this->assertSame('Dove', $brands[(string) $derived->id] ?? null, 'the name states the brand');
        $this->assertCount(2, $brands);
    }

    public function test_a_product_whose_name_states_no_brand_still_cannot_be_listed(): void
    {
        $this->product('Mystery Cleanser 100ml', ['product_brand_id' => $this->placeholder->id]);

        $this->generate();

        $this->assertSame([], $this->lines(), 'the agent feed requires a real brand');
    }

    public function test_the_products_left_out_are_logged_with_their_ids(): void
    {
        Log::spy();

        $noPhoto = $this->product('CeraVe Hydrating Cleanser 236ml', [], false);
        $noPrice = $this->product('CeraVe Night Cream 50ml', ['selling_price' => 0, 'variation_price' => 0]);
        $noBrand = $this->product('Mystery Toner 100ml', ['product_brand_id' => $this->placeholder->id]);
        $listed  = $this->product('CeraVe Foaming Cleanser 236ml');

        $this->generate();

        $this->assertSame([(string) $noBrand->id, (string) $listed->id], $this->itemIds());

        Log::shouldHaveReceived('warning')->atLeast()->once()->withArgs(
            fn (string $message) => str_contains($message, 'no photo: 1 (' . $noPhoto->id . ')')
                && str_contains($message, 'no price: 1 (' . $noPrice->id . ')')
                && str_contains($message, 'no brand: 1 (' . $noBrand->id . ')')
        );
    }
}
