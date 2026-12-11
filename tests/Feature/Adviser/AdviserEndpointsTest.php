<?php

namespace Tests\Feature\Adviser;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\Stock;
use App\Models\User;
use App\Models\Wishlist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The two questions the adviser panel asks the server (2026-12-05): "build
 * me a routine" and "find me one product". Public, anonymous, cached: the
 * answer holds nothing about the visitor, and nothing a visitor types can
 * make it fail - a 401 here would sign the storefront out, and a 422 would
 * leave the mascot with nothing to say.
 */
class AdviserEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private ProductCategory $category;
    private ProductBrand $brand;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config(['cache.default' => 'array']);

        $this->category = ProductCategory::create(['name' => 'Skin Care', 'slug' => 'skin-care', 'status' => Status::ACTIVE]);
        $this->brand    = ProductBrand::create(['name' => 'Cosrx', 'slug' => 'cosrx', 'status' => Status::ACTIVE]);
    }

    private function product(string $type, float $price, array $with = []): Product
    {
        $n = ++$this->sequence;

        $product = Product::create($with + [
            'name'                => ucfirst($type) . ' ' . $n,
            'slug'                => $type . '-' . $n,
            'sku'                 => 'SKU' . $n,
            'status'              => Status::ACTIVE,
            'can_purchasable'     => Ask::YES,
            'show_stock_out'      => Activity::DISABLE,
            'buying_price'        => 100,
            'selling_price'       => $price,
            'variation_price'     => $price,
            'product_category_id' => $this->category->id,
            'product_brand_id'    => $this->brand->id,
            'seo_type'            => $type,
        ]);

        Stock::create([
            'product_id' => $product->id, 'outlet_id' => null, 'model_type' => Product::class,
            'model_id' => $product->id, 'item_type' => Product::class, 'item_id' => $product->id,
            'quantity' => 7, 'status' => Status::ACTIVE,
        ]);

        return $product;
    }

    private function skinCatalogue(): void
    {
        $this->product('face-wash', 450);
        $this->product('serum', 800);
        $this->product('moisturizer', 600);
        $this->product('sunscreen', 450);
    }

    public function test_a_skin_routine_answers_four_steps_in_order(): void
    {
        $this->skinCatalogue();

        $data = $this->getJson('/api/frontend/adviser/routine?kind=skin&skin=oily&concern=acne.brightening&budget=2500')
            ->assertOk()
            ->json('data');

        $this->assertSame('found', $data['mood']);
        $this->assertSame('skin', $data['kind']);
        $this->assertSame(2500, $data['budget']);
        $this->assertTrue($data['within_budget']);
        $this->assertSame(['cleanser', 'treatment', 'moisturizer', 'sunscreen'], array_column($data['steps'], 'step'));
        $this->assertSame(2300.0, (float) $data['total_flat']);
        $this->assertStringContainsString('2300', $data['total_currency']);

        foreach ($data['steps'] as $step) {
            $this->assertTrue($step['fits']);
            $this->assertCount(1, $step['products']);
        }
    }

    public function test_each_step_links_to_where_more_of_it_is_sold(): void
    {
        // A type has a page of its own from three products up
        // (CollectionMetaResolver::MIN_PRODUCTS).
        for ($i = 0; $i < 3; $i++) {
            $this->product('face-wash', 450 + $i);
        }

        $steps = collect($this->getJson('/api/frontend/adviser/routine')->json('data.steps'))->keyBy('step');

        // Face wash has a page of its own; sunscreen and moisturizer are
        // categories (ProductTypes `page` false).
        $this->assertSame('/product-type/face-wash', $steps['cleanser']['more_url']);
        $this->assertSame('/product-category/sunscreen', $steps['sunscreen']['more_url']);
        $this->assertSame('/product-category/moisturizer', $steps['moisturizer']['more_url']);
    }

    public function test_a_type_too_small_for_a_page_links_to_its_category(): void
    {
        // Two face washes: /product-type/face-wash is a real 404 (the page
        // needs three), so "see more" leads to the category instead.
        $this->product('face-wash', 450);
        $this->product('face-wash', 500);

        $steps = collect($this->getJson('/api/frontend/adviser/routine')->json('data.steps'))->keyBy('step');

        $this->assertSame('/product-category/skin-care', $steps['cleanser']['more_url']);
        $this->assertSame(
            '/product-category/skin-care',
            $this->getJson('/api/frontend/adviser/find?type=face-wash')->json('data.more_url')
        );
    }

    public function test_the_treatment_step_links_to_the_type_it_picked(): void
    {
        // "Treatment" is toner or serum, and both have a page here.
        for ($i = 0; $i < 3; $i++) {
            $this->product('toner', 500 + $i);
            $this->product('serum', 900 + $i, ['seo_concerns' => ',acne,']);
        }

        $steps = collect($this->getJson('/api/frontend/adviser/routine?kind=skin&concern=acne')->json('data.steps'))->keyBy('step');

        $this->assertStringStartsWith('serum-', $steps['treatment']['products'][0]['slug']);
        $this->assertSame('/product-type/serum', $steps['treatment']['more_url']);
    }

    public function test_her_questions_are_rate_limited_and_the_refusal_is_never_a_401(): void
    {
        // Sixty a minute from one address, the two questions together.
        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/api/frontend/adviser/find?type=nope')->assertOk();
        }

        $this->getJson('/api/frontend/adviser/find?type=nope')->assertStatus(429);
        $this->getJson('/api/frontend/adviser/routine')->assertStatus(429);
    }

    public function test_a_hair_routine_answers_three_steps(): void
    {
        $this->product('shampoo', 600);

        $data = $this->getJson('/api/frontend/adviser/routine?kind=hair&concern=hair-fall')->assertOk()->json('data');

        $this->assertSame('hair', $data['kind']);
        $this->assertSame(['shampoo', 'conditioner', 'hair-oil'], array_column($data['steps'], 'step'));
        $this->assertNull($data['budget']);
    }

    public function test_the_cards_carry_stock_and_never_a_wishlist(): void
    {
        // Role ids are the enum's: Admin 1, Customer 2.
        foreach (['Admin', 'Customer'] as $name) {
            Role::findOrCreate($name, 'sanctum');
        }
        $wash     = $this->product('face-wash', 450);
        $customer = User::create([
            'name' => 'Rima', 'username' => 'rima', 'email' => 'rima@example.com', 'password' => bcrypt('secret123'),
            'phone' => '1711111111', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $customer->assignRole(EnumRole::CUSTOMER);
        Wishlist::create(['user_id' => $customer->id, 'product_id' => $wash->id]);

        Sanctum::actingAs($customer, ['*']);

        $card = $this->getJson('/api/frontend/adviser/routine')->assertOk()->json('data.steps.0.products.0');

        $this->assertSame($wash->id, $card['id']);
        $this->assertSame(7, $card['stock']);
        $this->assertFalse($card['wishlist']);
        $this->assertFalse($card['has_variations']);
        $this->assertSame(450.0, (float) $card['flat_price']);
    }

    public function test_nothing_to_show_is_a_handover_not_an_error(): void
    {
        $data = $this->getJson('/api/frontend/adviser/routine?kind=skin&budget=1000')->assertOk()->json('data');

        $this->assertSame('handover', $data['mood']);
        $this->assertCount(4, $data['steps']);
        $this->assertSame(0.0, (float) $data['total_flat']);

        foreach ($data['steps'] as $step) {
            $this->assertSame([], $step['products']);
            $this->assertNotEmpty($step['more_url']);
        }
    }

    public function test_one_empty_step_still_answers_found(): void
    {
        $this->product('face-wash', 450);

        $data = $this->getJson('/api/frontend/adviser/routine')->assertOk()->json('data');

        $this->assertSame('found', $data['mood']);
        $this->assertCount(1, $data['steps'][0]['products']);
        $this->assertSame([], $data['steps'][3]['products']);
    }

    public function test_nonsense_parameters_fall_back_instead_of_failing(): void
    {
        $this->skinCatalogue();

        $data = $this->getJson('/api/frontend/adviser/routine?kind=zz&skin=%3Cscript%3E&budget=abc&concern=..&extra[]=1')
            ->assertOk()
            ->json('data');

        $this->assertSame('skin', $data['kind']);
        $this->assertNull($data['budget']);
        $this->assertSame('found', $data['mood']);
    }

    public function test_no_adviser_answer_is_ever_a_401(): void
    {
        $this->skinCatalogue();

        // A token the server no longer knows: what a browser sends after a
        // sign-out elsewhere. A 401 would make the storefront sign itself out.
        $headers = ['Authorization' => 'Bearer 999|no-such-token'];

        $this->withHeaders($headers)->getJson('/api/frontend/adviser/routine')->assertOk();
        $this->withHeaders($headers)->getJson('/api/frontend/adviser/find?type=serum')->assertOk();
    }

    public function test_a_repeat_question_is_served_from_the_cache(): void
    {
        $this->skinCatalogue();
        $url = '/api/frontend/adviser/routine?kind=skin&skin=dry&concern=hydration&budget=5000';

        $first = $this->getJson($url)->assertOk()->json();

        DB::enableQueryLog();
        $second = $this->getJson($url)->assertOk()->json();
        $queries = array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'products'));
        DB::disableQueryLog();

        $this->assertSame($first, $second);
        $this->assertSame([], $queries, 'the repeat question still read the products table');
    }

    public function test_find_answers_up_to_six_of_one_type(): void
    {
        for ($i = 0; $i < 7; $i++) {
            $this->product('serum', 900 + $i);
        }
        $this->product('toner', 500);

        $data = $this->getJson('/api/frontend/adviser/find?type=serum&budget=1000')->assertOk()->json('data');

        $this->assertSame('found', $data['mood']);
        $this->assertSame('serum', $data['type']);
        $this->assertTrue($data['fits']);
        $this->assertSame('/product-type/serum', $data['more_url']);
        $this->assertCount(6, $data['products']);
        $this->assertFalse($data['products'][0]['wishlist']);
    }

    public function test_find_with_an_unknown_type_is_an_empty_handover(): void
    {
        $this->product('serum', 900);

        $data = $this->getJson('/api/frontend/adviser/find?type=nope')->assertOk()->json('data');

        $this->assertSame('handover', $data['mood']);
        $this->assertSame([], $data['products']);
        $this->assertNull($data['type']);
        $this->assertNull($data['more_url']);
    }
}
