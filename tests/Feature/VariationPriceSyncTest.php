<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\Status;
use App\Imports\ProductImport;
use App\Models\Barcode;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductAttributeOption;
use App\Models\ProductVariation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * products.variation_price is the price the storefront sorts and filters by.
 *
 * For a product without variations it must equal selling_price. Only the "add
 * product" form wrote it: an edit of the price left it at the old price and an
 * Excel import left it at 0, so on 2026-11-16 the live "Price low to high"
 * list opened 160, 750, 750, 1400... The one-click price change writes every
 * price in the shop, so the two columns have to move together from now on.
 */
class VariationPriceSyncTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    private function product(float $price, array $more = []): Product
    {
        $n = ++$this->sequence;

        return Product::create($more + [
            'name' => 'Toner ' . $n, 'slug' => 'toner-' . $n, 'sku' => 'TONER' . $n, 'status' => Status::ACTIVE,
            'can_purchasable' => Ask::NO, 'show_stock_out' => Activity::DISABLE,
            'buying_price' => 1, 'selling_price' => $price, 'variation_price' => $price,
            'maximum_purchase_quantity' => 100,
        ]);
    }

    private function sized(Product $product, array $prices): Product
    {
        $attribute = ProductAttribute::create(['name' => 'Size']);

        foreach ($prices as $option => $price) {
            ProductVariation::create([
                'product_id'                  => $product->id,
                'product_attribute_id'        => $attribute->id,
                'product_attribute_option_id' => ProductAttributeOption::create(
                    ['product_attribute_id' => $attribute->id, 'name' => $option]
                )->id,
                'price'                       => $price,
                'sku'                         => $product->sku . '-' . $option,
            ]);
        }

        $product->update(['variation_price' => min($prices)]);

        return $product->fresh();
    }

    private function runPatch(): void
    {
        (require database_path('migrations/2026_11_16_000005_sync_variation_price_with_selling_price.php'))->up();
    }

    public function test_a_price_edit_moves_the_price_the_storefront_sorts_by(): void
    {
        $product = $this->product(500);

        $product->update(['selling_price' => 650]);

        $this->assertSame('650.000000', $product->fresh()->variation_price);
    }

    public function test_a_product_added_without_a_sort_price_gets_its_selling_price(): void
    {
        $product = Product::create([
            'name' => 'Serum', 'slug' => 'serum', 'sku' => 'SERUM1', 'selling_price' => 500,
        ]);

        $this->assertSame('500.000000', $product->fresh()->variation_price);
    }

    public function test_a_sort_price_written_on_purpose_is_respected(): void
    {
        $product = $this->product(500, ['variation_price' => 300]);
        $this->assertSame('300.000000', $product->fresh()->variation_price);

        $product->update(['selling_price' => 600, 'variation_price' => 250]);
        $this->assertSame('250.000000', $product->fresh()->variation_price);
    }

    public function test_a_product_with_variations_keeps_its_lowest_variation_price(): void
    {
        $product = $this->sized($this->product(500), ['30ml' => 300, '50ml' => 500]);

        $product->update(['selling_price' => 700]);

        $this->assertSame('300.000000', $product->fresh()->variation_price);
    }

    public function test_an_imported_product_is_sorted_by_its_selling_price(): void
    {
        $barcode = new Barcode();
        $barcode->name = 'Code 128';
        $barcode->save();

        $product = (new ProductImport())->model([
            'name' => 'Niacinamide Serum', 'description' => null, 'category' => null,
            'buying_price' => 100, 'selling_price' => 500, 'status' => 'Active', 'purchasable' => 'Yes',
            'show_stock_out' => 'Yes', 'refundable' => 'Yes', 'maximum_purchase_quantity' => 5,
            'low_stock_quantity_warning' => 2,
        ]);
        $product->save();

        $this->assertSame('500.000000', $product->fresh()->variation_price);
    }

    public function test_the_data_patch_repairs_products_whose_sort_price_went_stale(): void
    {
        $edited   = $this->product(650);
        $imported = $this->product(500);
        $fine     = $this->product(120);
        $sized    = $this->sized($this->product(900), ['30ml' => 300, '50ml' => 500]);

        // As the live rows were: an edit left the old price, an import left 0.
        DB::table('products')->where('id', $edited->id)->update(['variation_price' => 500]);
        DB::table('products')->where('id', $imported->id)->update(['variation_price' => 0]);

        $this->runPatch();

        $this->assertSame('650.000000', $edited->fresh()->variation_price);
        $this->assertSame('500.000000', $imported->fresh()->variation_price);
        $this->assertSame('120.000000', $fine->fresh()->variation_price);
        $this->assertSame('300.000000', $sized->fresh()->variation_price, 'a product with variations is sorted by its lowest one');
    }

    public function test_the_data_patch_changes_nothing_the_second_time(): void
    {
        $product = $this->product(650);
        DB::table('products')->where('id', $product->id)->update(['variation_price' => 0, 'updated_at' => '2026-01-01 00:00:00']);

        $this->runPatch();
        $after = DB::table('products')->where('id', $product->id)->first();
        $this->runPatch();

        $this->assertEquals($after, DB::table('products')->where('id', $product->id)->first());
    }
}
