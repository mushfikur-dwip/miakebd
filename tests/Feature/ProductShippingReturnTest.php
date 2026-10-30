<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Support\ShippingReturnText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Every product's Shipping & Return tab has something to say: the product's
 * own text when the admin wrote some, otherwise the shop-wide Bangla default
 * (App\Support\ShippingReturnText). The column was empty on every product,
 * so the tab opened blank.
 */
class ProductShippingReturnTest extends TestCase
{
    use RefreshDatabase;

    private function product(array $overrides = []): Product
    {
        return Product::create($overrides + [
            'name' => 'Toner', 'slug' => 'toner', 'sku' => 'TONER1', 'status' => Status::ACTIVE,
            'can_purchasable' => Ask::YES, 'buying_price' => 100, 'selling_price' => 500, 'variation_price' => 500,
            'product_brand_id' => ProductBrand::defaultId(),
        ]);
    }

    private function shown(): string
    {
        CachePublicResponse::flush();

        return (string) $this->getJson('/api/frontend/product/show/toner')->assertOk()->json('data.shipping_and_return');
    }

    public function test_a_product_without_its_own_text_gets_the_shop_wide_bangla_text(): void
    {
        $this->product();

        $text = $this->shown();

        $this->assertSame(ShippingReturnText::HTML, $text);
        // The facts the shop promises, in the words customers read
        // (the owner's corrections of 2026-10-24 included).
        foreach (['ক্যাশ অন ডেলিভারি', 'রংপুর ৳৫০, ঢাকা ৳৯৫, অন্যান্য জেলা ৳১২০', '৪৮ ঘণ্টার মধ্যে ডেলিভারি', 'আনবক্সিং ভিডিও করা বাধ্যতামূলক', '৩ দিনের মধ্যে জানান', 'tel:+8801709786330'] as $fact) {
            $this->assertStringContainsString($fact, $text);
        }
        // Dropped on the owner's instruction: no promised answer window.
        $this->assertStringNotContainsString('৭২ ঘণ্টা', $text);
    }

    public function test_a_products_own_text_still_wins(): void
    {
        $this->product(['shipping_and_return' => '<p>এই পণ্যটি শুধু ঢাকায় ডেলিভারি হয়।</p>']);

        $this->assertSame('<p>এই পণ্যটি শুধু ঢাকায় ডেলিভারি হয়।</p>', $this->shown());
    }

    public function test_a_cleared_editor_counts_as_empty(): void
    {
        // Clearing the rich-text editor leaves markup with no text behind.
        $this->product(['shipping_and_return' => "<p><br></p>\n<p> </p>"]);

        $this->assertSame(ShippingReturnText::HTML, $this->shown());
    }

    public function test_the_database_keeps_the_field_empty(): void
    {
        // The fallback lives in the storefront resource only: nothing writes
        // it back, so the admin's editor stays empty and editable.
        $product = $this->product();
        $this->shown();

        $this->assertNull($product->fresh()->shipping_and_return);
    }
}
