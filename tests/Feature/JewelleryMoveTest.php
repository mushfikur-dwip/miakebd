<?php

namespace Tests\Feature;

use App\Console\Commands\ApplyProductContent;
use App\Console\Commands\MoveJewelleryProducts;
use App\Enums\Ask;
use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\ProductSeo;
use App\Support\Fashion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The Jewellery department (owner, 2026-11-23): fashion:setup creates Fashion
 * > Jewellery, products:jewellery moves the 40 checked jewellery items and
 * hair accessories into it, and the jewellery texts file replaces the three
 * descriptions that still called them authentic imported personal care.
 */
class JewelleryMoveTest extends TestCase
{
    use RefreshDatabase;

    private const TEXTS = 'database/data/products/jewellery-texts-2026-11-23.json';

    private ProductCategory $jewellery;
    private ProductCategory $personalCare;
    private ProductCategory $accessories;
    private ProductCategory $hairCare;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('fashion:setup')->assertSuccessful();

        $this->jewellery    = ProductCategory::where('slug', 'jewellery')->firstOrFail();
        $this->personalCare = ProductCategory::create(['name' => 'Personal Care', 'slug' => 'personal-care', 'status' => Status::ACTIVE]);
        $this->accessories  = ProductCategory::create(['name' => 'Accessories', 'slug' => 'accessories', 'status' => Status::ACTIVE]);
        $this->hairCare     = ProductCategory::create(['name' => 'Hair Care', 'slug' => 'hair-care', 'status' => Status::ACTIVE]);
    }

    private function product(int $id, string $name, ProductCategory $category, array $attributes = []): Product
    {
        $product = new Product();
        $product->forceFill($attributes + [
            'id'                  => $id,
            'name'                => $name,
            'slug'                => 'product-' . $id,
            'sku'                 => 'SKU' . $id,
            'status'              => Status::ACTIVE,
            'can_purchasable'     => Ask::YES,
            'buying_price'        => 50,
            'selling_price'       => 100,
            'variation_price'     => 100,
            'product_category_id' => $category->id,
            'product_brand_id'    => ProductBrand::where('is_default', true)->value('id'),
        ])->save();

        return $product;
    }

    public function test_jewellery_is_a_fashion_department(): void
    {
        $this->assertSame('Jewellery', $this->jewellery->name);
        $this->assertTrue(Fashion::has($this->jewellery->id));
        $this->assertSame('jewellery', Fashion::departmentOf($this->jewellery->id)['slug']);
    }

    public function test_the_checked_products_move_into_jewellery_and_nothing_else_does(): void
    {
        $churi   = $this->product(2556, 'Reshmi Churi', $this->personalCare);
        $jhumka  = $this->product(2267, 'Earring Jhumka Premium', $this->accessories);
        $clips   = $this->product(2680, 'Clips Jora Made in China', $this->hairCare);
        $kakra   = $this->product(2551, 'Baby Kakra', $this->personalCare);
        $clipper = $this->product(2560, 'Nail Clipper Set', $this->personalCare);
        $keyRing = $this->product(2547, 'Cartoon Key Ring', $this->personalCare);
        $comb    = $this->product(2539, 'Hair Comb M', $this->personalCare);

        $this->artisan('products:jewellery')
            ->expectsOutputToContain('4 product(s) moved to Jewellery.')
            ->assertSuccessful();

        foreach ([$churi, $jhumka, $clips, $kakra] as $moved) {
            $this->assertSame($this->jewellery->id, $moved->fresh()->product_category_id, $moved->name);
            $this->assertTrue(Fashion::has($moved->fresh()->product_category_id), $moved->name . ' now reads as fashion');
        }
        $this->assertSame($this->personalCare->id, $clipper->fresh()->product_category_id, 'a nail clipper is not jewellery');
        $this->assertSame($this->personalCare->id, $keyRing->fresh()->product_category_id, 'a key ring is not jewellery');
        $this->assertSame($this->personalCare->id, $comb->fresh()->product_category_id);
    }

    public function test_the_list_is_the_forty_the_owner_approved(): void
    {
        $this->assertCount(40, MoveJewelleryProducts::PRODUCTS);
        foreach (MoveJewelleryProducts::PRODUCTS as $id => $word) {
            $this->assertIsInt($id);
            $this->assertNotSame('', trim($word));
        }
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $payel   = $this->product(2677, 'Payel Silver Metal', $this->personalCare);
        $version = (int) Cache::get(CachePublicResponse::VERSION_KEY, 1);

        $this->artisan('products:jewellery', ['--dry-run' => true])
            ->expectsOutputToContain('Dry run - nothing was written. 1 product(s) would move to Jewellery.')
            ->assertSuccessful();

        $this->assertSame($this->personalCare->id, $payel->fresh()->product_category_id);
        $this->assertSame($version, (int) Cache::get(CachePublicResponse::VERSION_KEY, 1), 'no cache flushed');
    }

    public function test_a_move_flushes_the_public_answers(): void
    {
        $this->product(2661, 'Nose Pin', $this->personalCare);
        $version = (int) Cache::get(CachePublicResponse::VERSION_KEY, 1);

        $this->artisan('products:jewellery')->assertSuccessful();

        $this->assertGreaterThan($version, (int) Cache::get(CachePublicResponse::VERSION_KEY, 1));
    }

    public function test_running_it_twice_moves_nothing_the_second_time(): void
    {
        $this->product(2522, 'Small Ring', $this->personalCare);

        $this->artisan('products:jewellery')->assertSuccessful();
        $this->artisan('products:jewellery')
            ->expectsOutputToContain('already in Jewellery')
            ->expectsOutputToContain('0 product(s) moved to Jewellery.')
            ->assertSuccessful();
    }

    public function test_a_listed_id_whose_name_changed_is_left_alone(): void
    {
        $reused = $this->product(2565, 'Some Glass Jar 500ml', $this->accessories);

        $this->artisan('products:jewellery')
            ->expectsOutputToContain('name no longer has "bangle" - skipped')
            ->assertSuccessful();

        $this->assertSame($this->accessories->id, $reused->fresh()->product_category_id);
    }

    public function test_a_product_in_a_jewellery_sub_category_stays_there(): void
    {
        $earrings = ProductCategory::create(['name' => 'Earrings', 'slug' => 'earrings', 'status' => Status::ACTIVE, 'parent_id' => $this->jewellery->id]);
        $product  = $this->product(2648, 'Premium Golden Earring', $earrings);

        $this->artisan('products:jewellery')->expectsOutputToContain('already in Jewellery')->assertSuccessful();

        $this->assertSame($earrings->id, $product->fresh()->product_category_id);
    }

    public function test_without_the_jewellery_category_nothing_changes(): void
    {
        $this->jewellery->update(['slug' => 'ornaments']);
        $churi = $this->product(2550, 'Kacher Churi 12pcs', $this->personalCare);

        $this->artisan('products:jewellery')
            ->expectsOutputToContain('run `php artisan fashion:setup` first')
            ->assertFailed();

        $this->assertSame($this->personalCare->id, $churi->fresh()->product_category_id);
    }

    public function test_other_jewellery_looking_products_are_reported_not_moved(): void
    {
        $hidden = $this->product(4100, 'Silver Bracelet for Girls', $this->personalCare, ['status' => Status::INACTIVE]);
        $this->product(2547, 'Cartoon Key Ring', $this->personalCare);
        // Filed under another fashion department by the owner: not ours to question.
        $women = ProductCategory::where('slug', 'womens-fashion')->firstOrFail();
        $this->product(4101, 'Bridal Necklace Set', $women);

        $this->artisan('products:jewellery')
            ->expectsOutputToContain('1 other product(s) look like jewellery or hair accessories but were NOT moved')
            ->expectsOutputToContain('Silver Bracelet for Girls')
            ->doesntExpectOutputToContain('Cartoon Key Ring')
            ->doesntExpectOutputToContain('Bridal Necklace Set')
            ->assertSuccessful();

        $this->assertSame($this->personalCare->id, $hidden->fresh()->product_category_id);
    }

    public function test_which_names_read_as_jewellery(): void
    {
        foreach ([
            'Reshmi Churi',
            'Golden Earring Jhumka Big',
            'Premium Ring',
            'Nose Pin',
            'Payel Silver Metal',
            'Kakra Or Claw Clip Premium',
            'Hair Bands',
            'Bobby Pin Or Hair Pin',
            'Bridal Necklace Set',
            'রেশমি চুড়ি',
        ] as $name) {
            $this->assertTrue(MoveJewelleryProducts::looksLikeJewellery($name), $name);
        }

        foreach ([
            'Cartoon Key Ring',
            'Baby Key Holder',
            'Nail Clipper Set',
            'Swiss Beauty Bold Matt Lip Liner 14 Bobby Brown',
            'Garnier Bright Complete Brightening Serum',
            'Hair Comb M',
            'Cetaphil Daily Facial Cleanser 236ml',
        ] as $name) {
            $this->assertFalse(MoveJewelleryProducts::looksLikeJewellery($name), $name);
        }
    }

    public function test_the_texts_file_claims_nothing_a_fashion_page_may_not(): void
    {
        $data = json_decode((string) file_get_contents(base_path(self::TEXTS)), true);

        $this->assertSame(1, $data['version']);
        $this->assertSame([2523, 2537, 2559], array_column($data['products'], 'id'));

        foreach ($data['products'] as $row) {
            $this->assertArrayHasKey($row['id'], MoveJewelleryProducts::PRODUCTS, 'only products this release moves');
            $this->assertCount(1, $row['replaces']);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $row['replaces'][0]);

            $text = $row['description'] . ' ' . $row['seo']['title'] . ' ' . $row['seo']['description'] . ' ' . implode(' ', $row['seo']['keywords']);
            foreach (['authentic', 'imported', 'import', 'original', 'genuine', 'korea', 'japan', 'skin', 'personal care', 'cosmetic'] as $claim) {
                $this->assertStringNotContainsStringIgnoringCase($claim, $text, $row['id'] . ' says "' . $claim . '"');
            }
        }
    }

    public function test_the_texts_file_replaces_the_description_it_was_written_for(): void
    {
        // Premium Ring's description as the live shop served it on 2026-11-23.
        $old  = (string) file_get_contents(base_path('tests/fixtures/premium-ring-description-2026-11-23.html'));
        $ring = $this->product(2523, 'Premium Ring', $this->personalCare, ['description' => $old]);
        ProductSeo::create([
            'product_id'   => $ring->id,
            'title'        => 'Premium Ring – Price in Bangladesh | Suglow',
            'description'  => 'Shop Premium Ring online in Bangladesh. 100% authentic personal care product, for everyday freshness & care.',
            'meta_keyword' => '[]',
            'generated_at' => null,
        ]);
        // A product whose description somebody has edited since keeps it.
        $clips = $this->product(2537, 'Baby Butterfly Hair Clips Set', $this->personalCare, ['description' => '<p>Our own words about these clips, typed in the admin today.</p>']);

        $copy = sys_get_temp_dir() . '/suglow-jewellery-texts-' . uniqid() . '/texts.json';
        File::ensureDirectoryExists(dirname($copy));
        File::copy(base_path(self::TEXTS), $copy);

        try {
            $this->assertSame(
                json_decode((string) file_get_contents($copy), true)['products'][0]['replaces'][0],
                ApplyProductContent::fingerprint($old),
                'the fingerprint in the file is the live description\'s'
            );

            $this->artisan('products:apply-content', ['--file' => $copy])
                ->expectsOutputToContain('description was changed since the check - left alone')
                ->assertSuccessful();

            $ring->refresh();
            $this->assertStringContainsString('Premium Ring is a fashion ring.', (string) $ring->description);
            $this->assertStringNotContainsStringIgnoringCase('authentic', (string) $ring->description);
            $this->assertSame('Premium Ring Price in Bangladesh | Suglow', $ring->seo->title);
            $this->assertStringNotContainsStringIgnoringCase('authentic', (string) $ring->seo->description);

            $this->assertSame('<p>Our own words about these clips, typed in the admin today.</p>', $clips->fresh()->description);
        } finally {
            File::deleteDirectory(dirname($copy));
        }
    }
}
