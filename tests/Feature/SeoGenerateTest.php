<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Http\Requests\ProductSeoRequest;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\ProductSeo;
use App\Services\ProductSeoService;
use App\Support\ScheduleFallback;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The generated-SEO pipeline: the schema that marks generated rows, and the
 * seo:generate command that fills them without ever touching a human's text.
 */
class SeoGenerateTest extends TestCase
{
    use RefreshDatabase;

    private ProductCategory $category;
    private ProductBrand $brand;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->category = ProductCategory::create(['name' => 'Skin Care', 'slug' => 'skin-care', 'status' => Status::ACTIVE]);
        $this->brand    = ProductBrand::create(['name' => 'Dot & Key', 'slug' => 'dot-key', 'status' => Status::ACTIVE]);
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

    public function test_the_schema_carries_the_generated_marker_and_derived_columns(): void
    {
        $this->assertTrue(Schema::hasColumn('product_seos', 'generated_at'));
        $this->assertTrue(Schema::hasColumn('products', 'seo_type'));
        $this->assertTrue(Schema::hasColumn('products', 'seo_concerns'));
        $this->assertTrue(Schema::hasColumn('products', 'seo_origin'));
    }

    /**
     * The origin column: the name's "Made in" first, else the brand's home
     * country (App\Support\BrandOrigins), else nothing. The brand's country
     * also reaches the generated text, so a COSRX page says it is Korean.
     */
    public function test_the_origin_is_derived_from_the_name_or_the_brand(): void
    {
        $cosrx     = ProductBrand::create(['name' => 'Cosrx', 'slug' => 'cosrx', 'status' => Status::ACTIVE]);
        $korean    = $this->product('COSRX Advanced Snail 96 Mucin Power Essence 100ml', ['product_brand_id' => $cosrx->id]);
        $malaysian = $this->product('Cosrx Travel Soap 50g Made in Malaysia', ['product_brand_id' => $cosrx->id]);
        $filed     = $this->product('SKIN1004 Madagascar Centella Ampoule 100ml'); // filed under Dot & Key by mistake
        $unknown   = $this->product('Gift Hamper');
        DB::table('products')->where('id', $korean->id)->update(['updated_at' => '2026-01-01 00:00:00']);

        $this->artisan('seo:generate')->assertSuccessful();

        $this->assertSame('KR', $korean->fresh()->seo_origin);
        $this->assertSame('MY', $malaysian->fresh()->seo_origin, 'the name\'s own "Made in" wins over the brand');
        $this->assertSame('KR', $filed->fresh()->seo_origin, 'the brand the name states beats the row it is filed under');
        $this->assertNull($unknown->fresh()->seo_origin);
        $this->assertStringContainsString('made in South Korea', $korean->fresh()->seo->description);
        $this->assertSame('2026-01-01 00:00:00', $korean->fresh()->updated_at->toDateTimeString(), 'derived columns must not bump updated_at');
    }

    public function test_products_without_seo_get_generated_rows_and_derived_columns(): void
    {
        $product = $this->product('Dot & Key Watermelon Cooling Sunscreen SPF 50 PA+++ 30 gm');
        DB::table('products')->where('id', $product->id)->update(['updated_at' => '2026-01-01 00:00:00']);

        $this->artisan('seo:generate')->assertSuccessful();

        $seo = $product->fresh()->seo;
        $this->assertNotNull($seo);
        $this->assertNotNull($seo->generated_at);
        // Long names are cut to 50 characters before the fixed suffix (Task 4 ruling).
        $this->assertStringStartsWith('Dot & Key Watermelon Cooling Sunscreen SPF 50', $seo->title);
        $this->assertStringEndsWith(' Price in Bangladesh | Suglow', $seo->title);
        $this->assertStringContainsString('Q: What is', $seo->description);
        $this->assertContains('sunscreen price in bangladesh', json_decode($seo->meta_keyword, true));
        $this->assertSame('sunscreen', $product->fresh()->seo_type);
        $this->assertSame(',sun-protection,', $product->fresh()->seo_concerns);
        $this->assertSame('2026-01-01 00:00:00', $product->fresh()->updated_at->toDateTimeString(), 'derived columns must not bump updated_at');
    }

    public function test_written_rows_are_never_touched(): void
    {
        $product = $this->product('Dot & Key Vitamin C Serum 20ml');
        ProductSeo::create(['product_id' => $product->id, 'title' => 'A human wrote this', 'description' => 'By hand.', 'meta_keyword' => '["serum"]']);

        $this->artisan('seo:generate')->assertSuccessful();

        $this->assertSame('A human wrote this', $product->fresh()->seo->title);
        $this->assertNull($product->fresh()->seo->generated_at);
        $this->assertSame('serum', $product->fresh()->seo_type, 'the derived columns are still filled');
    }

    public function test_generated_rows_refresh_only_when_the_text_changes(): void
    {
        $product = $this->product('Dot & Key Vitamin C Serum 20ml');
        $this->artisan('seo:generate')->assertSuccessful();
        $this->assertStringContainsString('৳1,220', $product->fresh()->seo->description);

        $product->update(['selling_price' => 999, 'variation_price' => 999]);
        $this->artisan('seo:generate')->expectsOutputToContain('refreshed 1')->assertSuccessful();
        $this->assertStringContainsString('৳999', $product->fresh()->seo->description);

        $this->artisan('seo:generate')->expectsOutputToContain('unchanged 1')->assertSuccessful();
    }

    public function test_dry_run_writes_nothing(): void
    {
        $product = $this->product('Dot & Key Vitamin C Serum 20ml');

        $this->artisan('seo:generate', ['--dry-run' => true])->expectsOutputToContain('Dry run')->assertSuccessful();

        $this->assertNull($product->fresh()->seo);
        $this->assertNull($product->fresh()->seo_type);
    }

    public function test_limit_caps_the_run(): void
    {
        $this->product('Dot & Key Serum One');
        $this->product('Dot & Key Serum Two');
        $this->product('Dot & Key Serum Three');

        $this->artisan('seo:generate', ['--limit' => 2])->assertSuccessful();

        $this->assertSame(2, ProductSeo::count());
    }

    public function test_an_admin_save_clears_the_generated_marker(): void
    {
        $product = $this->product('Dot & Key Vitamin C Serum 20ml');
        $this->artisan('seo:generate')->assertSuccessful();
        $this->assertNotNull($product->fresh()->seo->generated_at);

        $request = ProductSeoRequest::create('/api/admin/product/seo/' . $product->id . '/update', 'POST', [
            'product_id'   => $product->id,
            'title'        => 'Edited by staff',
            'description'  => 'Staff wrote this description.',
            'meta_keyword' => '["serum"]',
        ]);
        $request->setContainer(app())->setRedirector(app('redirect'))->validateResolved();
        app(ProductSeoService::class)->update($request, $product);

        $this->assertSame('Edited by staff', $product->fresh()->seo->title);
        $this->assertNull($product->fresh()->seo->generated_at);

        $this->artisan('seo:generate')->assertSuccessful();
        $this->assertSame('Edited by staff', $product->fresh()->seo->title, 'a later run leaves the human text alone');
    }

    public function test_the_spreadsheet_import_clears_the_generated_marker(): void
    {
        $product = $this->product('Dot & Key Vitamin C Serum 20ml');
        $this->artisan('seo:generate')->assertSuccessful();

        $csv = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'seo-import-' . uniqid() . '.csv';
        file_put_contents($csv, "name,meta_title,meta_description,meta_keywords\n"
            . "\"Dot & Key Vitamin C Serum 20ml\",\"Imported title\",\"Imported description.\",\"serum, vitamin c\"\n");

        try {
            $this->artisan('seo:import', ['--file' => $csv])->assertSuccessful();
        } finally {
            @unlink($csv);
        }

        $this->assertSame('Imported title', $product->fresh()->seo->title);
        $this->assertNull($product->fresh()->seo->generated_at);
    }

    public function test_generation_is_scheduled_daily_and_as_a_fallback(): void
    {
        $commands = collect(app(Schedule::class)->events())->map(fn ($event) => (string) $event->command);

        $this->assertTrue($commands->contains(fn ($command) => str_contains($command, 'seo:generate')), 'seo:generate is not scheduled');
        $this->assertArrayHasKey('seo-generate', ScheduleFallback::tasks());
    }
}
