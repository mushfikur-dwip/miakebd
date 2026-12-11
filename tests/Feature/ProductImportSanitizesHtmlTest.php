<?php

namespace Tests\Feature;

use App\Models\Barcode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Excel import is the product description's second write path.
 *
 * The admin product form cleans that column (ProductRequest -> HtmlSanitizer)
 * because the storefront prints it with v-html, but a row arriving from an
 * .xlsx - typically a sheet a supplier sent, pasted in by whoever holds the
 * import permission - went in exactly as typed, so an onerror= in a
 * description cell ran in every shopper's browser on that product page.
 */
class ProductImportSanitizesHtmlTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $barcode = new Barcode();
        $barcode->name = 'Code 128';
        $barcode->save();
    }

    /** One sheet row, as WithHeadingRow hands it over. */
    private function row(array $overrides = []): array
    {
        return $overrides + [
            'name'                       => 'Niacinamide Serum',
            'description'                => null,
            'category'                   => null,
            'buying_price'               => 100,
            'selling_price'              => 500,
            'status'                     => 'Active',
            'purchasable'                => 'Yes',
            'show_stock_out'             => 'Yes',
            'refundable'                 => 'Yes',
            'maximum_purchase_quantity'  => 5,
            'low_stock_quantity_warning' => 2,
        ];
    }

    public function test_an_imported_product_description_is_cleaned_like_the_form_does(): void
    {
        $product = (new \App\Imports\ProductImport())->model($this->row([
            'description' => '<p>hi</p><script>alert(1)</script><img src=x onerror=alert(1)>',
        ]));

        $this->assertStringContainsString('<p>hi</p>', (string) $product->description);
        $this->assertStringNotContainsString('<script', (string) $product->description);
        $this->assertStringNotContainsString('onerror', (string) $product->description);
    }

    public function test_an_imported_description_may_still_be_empty(): void
    {
        $product = (new \App\Imports\ProductImport())->model($this->row());

        $this->assertEmpty($product->description);
    }

    public function test_an_imported_category_description_is_cleaned_too(): void
    {
        $category = (new \App\Imports\ProductCategoryImport())->model([
            'name'            => 'Serums',
            'description'     => '<p>Best sellers</p><script>alert(1)</script>',
            'status'          => 'Active',
            'parent_category' => null,
        ]);

        $this->assertStringContainsString('<p>Best sellers</p>', (string) $category->description);
        $this->assertStringNotContainsString('<script', (string) $category->description);
    }
}
