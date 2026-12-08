<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductSearchSuggestionsTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    private function product(string $name, array $attributes = []): Product
    {
        $n = ++$this->sequence;

        return Product::create($attributes + [
            'name' => $name, 'slug' => Str::slug($name) . '-' . $n, 'sku' => 'SKU' . $n,
            'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES,
            'buying_price' => 100, 'selling_price' => 150, 'variation_price' => 150,
        ]);
    }

    private function names(string $query): array
    {
        return array_column($this->getJson('/api/frontend/product?paginate=0&' . $query)->assertOk()->json('data'), 'name');
    }

    public function test_a_banglish_spelling_finds_the_product(): void
    {
        $this->product('Dove Intense Repair Shampoo 340ml');
        $this->product('Nivea Soft Cream 100ml');

        $this->assertSame(['Dove Intense Repair Shampoo 340ml'], $this->names('name=sampu'));
        CachePublicResponse::flush();
        $this->assertSame(['Dove Intense Repair Shampoo 340ml'], $this->names('name=' . urlencode('শ্যাম্পু')));
    }

    public function test_closest_first_and_the_limit(): void
    {
        $this->product('Dove Intense Repair Shampoo 340ml');
        $this->product('Dov Men Deo Spray');
        for ($i = 1; $i <= 10; $i++) {
            $this->product("Dove Beauty Bar {$i}");
        }

        $names = $this->names('name=dove');
        $this->assertCount(11, $names);
        $this->assertNotContains('Dov Men Deo Spray', $names, 'eleven exact matches: no sound-alikes');

        CachePublicResponse::flush();
        $this->assertCount(8, $this->names('name=dove&limit=8'));

        CachePublicResponse::flush();
        $this->getJson('/api/frontend/product?paginate=0&name=dove&limit=51')->assertStatus(422);
    }

    public function test_ties_after_rank_break_by_name_not_id(): void
    {
        $this->product('Dove Beauty Bar 2');
        $this->product('Dove Beauty Bar 1');

        $names = $this->names('name=dove');

        $this->assertLessThan(
            array_search('Dove Beauty Bar 2', $names, true),
            array_search('Dove Beauty Bar 1', $names, true),
            'ties after rank and photo sort by name asc, agreeing with the results page'
        );
    }

    public function test_pos_only_products_stay_hidden_and_fillers_fall_back_to_like(): void
    {
        $this->product('Dove Shampoo Till Only', ['pos_only' => Ask::YES]);
        $this->product('Dove Shampoo Public');
        $this->product('Madam Rose Soap');

        $this->assertSame(['Dove Shampoo Public'], $this->names('name=shampu'));
        CachePublicResponse::flush();
        $this->assertSame(['Madam Rose Soap'], $this->names('name=dam'), 'fillers only: today\'s LIKE on the raw term');
    }

    public function test_the_admin_list_keeps_its_exact_filter(): void
    {
        $this->product('Dove Intense Repair Shampoo 340ml');

        $request = \App\Http\Requests\PaginateRequest::create('/api/admin/product', 'GET', ['paginate' => 0, 'name' => 'sampu']);
        $request->setContainer(app())->validateResolved();

        $this->assertCount(0, app(\App\Services\ProductService::class)->list($request));
    }
}
