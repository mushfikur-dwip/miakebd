<?php

namespace Tests\Feature;

use App\Console\Commands\MoveBabyProducts;
use App\Enums\Ask;
use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * products:baby-care moves the hand-checked baby products into Baby care
 * (owner, 2026-11-19: "keep all baby product in baby care category") and
 * only reports other baby-looking names.
 */
class BabyCareMoveTest extends TestCase
{
    use RefreshDatabase;

    private ProductCategory $babyCare;
    private ProductCategory $skinCare;
    private ProductCategory $personalCare;

    protected function setUp(): void
    {
        parent::setUp();

        $this->babyCare     = ProductCategory::create(['name' => 'Baby care', 'slug' => 'baby-care', 'status' => Status::ACTIVE]);
        $this->skinCare     = ProductCategory::create(['name' => 'Skin Care', 'slug' => 'skin-care', 'status' => Status::ACTIVE]);
        $this->personalCare = ProductCategory::create(['name' => 'Personal Care', 'slug' => 'personal-care', 'status' => Status::ACTIVE]);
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
            'buying_price'        => 500,
            'selling_price'       => 900,
            'variation_price'     => 900,
            'product_category_id' => $category->id,
            'product_brand_id'    => ProductBrand::where('is_default', true)->value('id'),
        ])->save();

        return $product;
    }

    public function test_the_checked_products_move_into_baby_care_and_nothing_else_does(): void
    {
        $aveeno  = $this->product(3727, 'Aveeno Baby Daily Moisture Lotion', $this->skinCare);
        $sebamed = $this->product(3725, 'Sebamed Childrens Shampoo 250ml', $this->skinCare);
        $pureen  = $this->product(2762, 'Pureen Skin Protectant Powder Soothing Comfort 50g', $this->skinCare);
        $kakra   = $this->product(2551, 'Baby Kakra', $this->personalCare);
        $cream   = $this->product(2292, "Johnson's Milk + Rice Cream 50g", $this->babyCare);
        $other   = $this->product(2257, 'Cetaphil Daily Facial Cleanser 236ml', $this->skinCare);

        $this->artisan('products:baby-care')->assertSuccessful();

        $this->assertSame($this->babyCare->id, $aveeno->fresh()->product_category_id);
        $this->assertSame($this->babyCare->id, $sebamed->fresh()->product_category_id);
        $this->assertSame($this->babyCare->id, $pureen->fresh()->product_category_id);
        $this->assertSame($this->personalCare->id, $kakra->fresh()->product_category_id, 'a claw clip called "Baby Kakra" is not baby care');
        $this->assertSame($this->babyCare->id, $cream->fresh()->product_category_id);
        $this->assertSame($this->skinCare->id, $other->fresh()->product_category_id);
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $aveeno  = $this->product(3729, 'Aveeno Baby Daily Moisture Wash and Shampoo', $this->skinCare);
        $version = (int) Cache::get(CachePublicResponse::VERSION_KEY, 1);

        $this->artisan('products:baby-care', ['--dry-run' => true])
            ->expectsOutputToContain('Dry run - nothing was written. 1 product(s) would move to Baby care.')
            ->assertSuccessful();

        $this->assertSame($this->skinCare->id, $aveeno->fresh()->product_category_id);
        $this->assertSame($version, (int) Cache::get(CachePublicResponse::VERSION_KEY, 1), 'no cache flushed');
    }

    public function test_a_move_flushes_the_public_answers(): void
    {
        $this->product(3618, "Johnson's Baby Oil Lite 125ml", $this->skinCare);
        $version = (int) Cache::get(CachePublicResponse::VERSION_KEY, 1);

        $this->artisan('products:baby-care')->assertSuccessful();

        $this->assertGreaterThan($version, (int) Cache::get(CachePublicResponse::VERSION_KEY, 1));
    }

    public function test_a_listed_id_whose_name_changed_is_left_alone(): void
    {
        $reused = $this->product(3423, 'Some Other Sunscreen SPF50', $this->skinCare);

        $this->artisan('products:baby-care')
            ->expectsOutputToContain('name no longer has "papa" - skipped')
            ->assertSuccessful();

        $this->assertSame($this->skinCare->id, $reused->fresh()->product_category_id);
    }

    public function test_a_product_in_a_baby_care_sub_category_stays_there(): void
    {
        $bath    = ProductCategory::create(['name' => 'Baby Bath', 'slug' => 'baby-bath', 'status' => Status::ACTIVE, 'parent_id' => $this->babyCare->id]);
        $product = $this->product(3616, "Johnson's pH-Balanced Milk + Rice Baby Bath 200ml", $bath);

        $this->artisan('products:baby-care')->expectsOutputToContain('already in Baby care')->assertSuccessful();

        $this->assertSame($bath->id, $product->fresh()->product_category_id);
    }

    public function test_other_baby_looking_products_are_reported_not_moved(): void
    {
        $hidden = $this->product(4100, 'Pigeon Baby Wipes 80 Sheets', $this->skinCare, ['status' => Status::INACTIVE]);
        $this->product(2555, 'Baby Key Holder', $this->personalCare);

        $this->artisan('products:baby-care')
            ->expectsOutputToContain('1 other product(s) look like baby products but were NOT moved')
            ->expectsOutputToContain('Pigeon Baby Wipes 80 Sheets')
            ->doesntExpectOutputToContain('Baby Key Holder')
            ->assertSuccessful();

        $this->assertSame($this->skinCare->id, $hidden->fresh()->product_category_id);
    }

    public function test_without_a_baby_care_category_nothing_changes(): void
    {
        $this->babyCare->update(['slug' => 'baby']);
        $aveeno = $this->product(3726, 'Aveeno Baby Dermexa Cream 100g', $this->skinCare);

        $this->artisan('products:baby-care')->assertFailed();

        $this->assertSame($this->skinCare->id, $aveeno->fresh()->product_category_id);
    }

    public function test_which_names_read_as_baby_products(): void
    {
        foreach ([
            'Aveeno Baby Soothing Relief Facial Cream 48g',
            'Sebamed Childrens Shampoo 250ml',
            'Hi Papa Kids Crystal Sunscreen Spray',
            'Kodomo Baby Cream for New Born Babies',
            'MamyPoko Pants Diapers L 36',
            'Kodomo Baby Hair & Body Wash 200ml',
        ] as $name) {
            $this->assertTrue(MoveBabyProducts::looksLikeBaby($name), $name);
        }

        foreach ([
            'Baby Kakra',
            'Baby Key Holder',
            'Baby Butterfly Hair Clips Set',
            'An Guo Er Baby Skin Blender Beauty Tools',
            'Maybelline Baby Lips Cherry Me',
            'Cetaphil Daily Facial Cleanser 236ml',
        ] as $name) {
            $this->assertFalse(MoveBabyProducts::looksLikeBaby($name), $name);
        }
    }
}
