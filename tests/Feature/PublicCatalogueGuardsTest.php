<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The public catalogue API answers anonymous callers, so a slug the admin has
 * switched off and a crafted filter must both end as a plain 404/422 - not as
 * a 500 with a stack trace in laravel.log.
 *
 * One failing request per test method: a service that rolls back takes the
 * RefreshDatabase fixtures with it.
 */
class PublicCatalogueGuardsTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    private function product(string $name, array $attributes = []): Product
    {
        $n = ++$this->sequence;

        return Product::create($attributes + [
            'name'            => $name,
            'slug'            => Str::slug($name) . '-' . $n,
            'sku'             => 'SKU' . $n,
            'status'          => Status::ACTIVE,
            'can_purchasable' => Ask::YES,
            'buying_price'    => 100,
            'selling_price'   => 150,
            'variation_price' => 150,
        ]);
    }

    /** The slug stays in Google and in the sitemap after the admin switches it off. */
    public function test_a_disabled_product_slug_is_a_404(): void
    {
        $product = $this->product('Disabled Shampoo', ['status' => Status::INACTIVE]);

        $this->getJson('/api/frontend/product/show/' . $product->slug)->assertNotFound();
    }

    /** The review screen asks for products from past orders, disabled ones included. */
    public function test_a_disabled_trashed_product_slug_is_a_404(): void
    {
        $product = $this->product('Deleted Shampoo', ['status' => Status::INACTIVE]);
        $product->delete();

        $this->getJson('/api/frontend/product/show-with-trashed/' . $product->slug)->assertNotFound();
    }

    /** A live product is untouched by the guard. */
    public function test_a_live_product_slug_still_answers(): void
    {
        $product = $this->product('Live Shampoo');

        $this->getJson('/api/frontend/product/show/' . $product->slug)
            ->assertOk()
            ->assertJsonPath('data.name', 'Live Shampoo');
    }

    private function listing(array $body): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/frontend/product/category-wise-products', $body);
    }

    /** per_page[] reached `offset((page - 1) * $perPage)` as a TypeError, past catch (Exception). */
    public function test_an_array_per_page_is_not_a_server_error(): void
    {
        $this->product('Shampoo');

        $this->listing(['per_page' => [1]])->assertStatus(422);
    }

    /** `count(json_decode('5'))` was a TypeError on an int; the filter is ignored now. */
    public function test_a_brand_filter_that_is_not_a_json_array_is_not_a_server_error(): void
    {
        $this->product('Shampoo');

        $this->listing(['brand' => '5'])->assertOk()->assertJsonPath('data.products.0.name', 'Shampoo');
    }

    /** `count(json_decode('abc'))` was a TypeError on null. */
    public function test_a_junk_brand_filter_is_not_a_server_error(): void
    {
        $this->product('Shampoo');

        $this->listing(['brand' => 'abc'])->assertOk();
    }

    public function test_a_variation_filter_that_is_not_a_json_array_is_not_a_server_error(): void
    {
        $this->product('Shampoo');

        $this->listing(['variation' => '5'])->assertOk();
    }

    /** A JSON list whose entries are not {attribute, option} pairs is ignored too. */
    public function test_a_junk_variation_list_is_not_a_server_error(): void
    {
        $this->product('Shampoo');

        $this->listing(['variation' => '[5]'])->assertOk();
    }

    /**
     * A pair whose ids are themselves arrays: `$arrays[$variation->attribute]`
     * is "Cannot access offset of type array on array" - a TypeError, so the
     * controller's catch (Exception) never saw it either.
     */
    public function test_a_variation_pair_whose_ids_are_not_numbers_is_ignored(): void
    {
        $this->product('Shampoo');

        $this->listing(['variation' => json_encode([['attribute' => ['a'], 'option' => ['b']]])])->assertOk();
    }

    /** One crafted request must not be able to ask for the whole catalogue. */
    public function test_per_page_is_capped(): void
    {
        $this->product('Shampoo');

        $response = $this->listing(['paginate' => 1, 'page' => 1, 'per_page' => 100000]);

        if ($response->getStatusCode() === 200) {
            $this->assertLessThanOrEqual(100, (int) $response->json('data.per_page'));

            return;
        }

        $response->assertStatus(422);
    }

    /**
     * A card on a listing must carry the product's own purchase limit: the
     * explicit selects left `products.maximum_purchase_quantity` out, so the
     * card read null and the quantity stepper had no ceiling until the shopper
     * opened the product page.
     */
    public function test_a_listing_card_carries_the_products_purchase_limit(): void
    {
        $this->product('Limited Serum', ['maximum_purchase_quantity' => 3]);

        $this->listing(['paginate' => 1, 'per_page' => 30])
            ->assertOk()
            ->assertJsonPath('data.products.0.maximum_purchase_quantity', 3);

        $this->getJson('/api/frontend/product/popular-products?paginate=0')
            ->assertOk()
            ->assertJsonPath('data.0.maximum_purchase_quantity', 3);
    }

    /** Exactly what the listing page sends today: JSON strings, empty arrays, nulls. */
    public function test_the_shapes_the_storefront_sends_are_still_accepted(): void
    {
        $brand = \App\Models\ProductBrand::create(['name' => 'Nivea', 'slug' => 'nivea', 'status' => Status::ACTIVE]);
        $this->product('Nivea Cream', ['product_brand_id' => $brand->id]);

        $this->listing([
            'page' => 1, 'paginate' => 1, 'per_page' => 30, 'name' => null, 'brand' => [],
            'brand_slug' => null, 'type' => null, 'concern' => null, 'origin' => null,
            'variation' => [], 'min_price' => null, 'max_price' => null, 'sort_by' => null,
            'category' => null,
        ])->assertOk()->assertJsonPath('data.products.0.name', 'Nivea Cream');

        $this->listing(['paginate' => 1, 'per_page' => 30, 'brand' => json_encode([(string) $brand->id])])
            ->assertOk()->assertJsonPath('data.products.0.name', 'Nivea Cream');

        $this->listing(['paginate' => 1, 'per_page' => 30, 'variation' => json_encode([])])->assertOk();
    }
}
