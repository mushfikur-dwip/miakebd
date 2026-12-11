<?php

namespace Tests\Feature\Adviser;

use App\Enums\Activity;
use App\Enums\Status;
use App\Models\ProductCategory;
use App\Services\Adviser\AdviserTools;
use App\Services\Adviser\ClaudeClient;
use App\Support\Fashion;
use App\Support\ProductTypes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * What the AI may look up in the shop (2026-12-06): a product search, one
 * product's details, and the shop's own facts.
 *
 * These are the only way a product reaches her answer, so they hold the
 * shop's rule about what is on sale: nothing switched off, nothing sold
 * out, nothing without a price, and the price is the one the card charges.
 * A lookup she got wrong (a tool that does not exist, an id she made up)
 * comes back as an error she can read, never as a crash of the request.
 */
class AdviserToolsTest extends TestCase
{
    use RefreshDatabase;
    use BuildsAdviserShop;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Fashion::forget();
        $this->bootShopSettings();
    }

    private function tools(): AdviserTools
    {
        return app(AdviserTools::class);
    }

    /** @return array<int,array<string,mixed>> the rows of a search */
    private function search(array $input): array
    {
        $result = $this->tools()->run('search_products', (object) $input);

        $this->assertFalse($result['error'], $result['content']);

        return json_decode($result['content'], true)['products'];
    }

    public function test_there_are_three_tools_and_their_schemas_are_objects(): void
    {
        $tools = AdviserTools::definitions();

        $this->assertSame(['search_products', 'product_details', 'shop_info'], array_column($tools, 'name'));

        $json = ClaudeClient::encode($tools);
        // An empty `properties` must go out as {} - the API refuses [].
        $this->assertStringNotContainsString('"properties":[]', $json);
        $this->assertSame($json, ClaudeClient::encode(AdviserTools::definitions()), 'the tool list is the same on every request');

        $search = $tools[0]['input_schema']['properties'];
        $this->assertSame(array_keys(ProductTypes::types()), $search['type']['enum']);
        $this->assertSame(array_keys(ProductTypes::concerns()), $search['concern']['enum']);
        $this->assertSame(['id'], $tools[1]['input_schema']['required']);
    }

    public function test_words_find_a_product(): void
    {
        $snail = $this->shelfProduct('serum', 1450, ['name' => 'Cosrx Advanced Snail 96 Mucin Essence', 'concerns' => ['hydration']]);
        $this->shelfProduct('face-wash', 600, ['name' => 'Low pH Good Morning Gel Cleanser']);

        $rows = $this->search(['query' => 'snail mucin']);

        $this->assertSame($snail->id, $rows[0]['id']);
        $this->assertSame([
            'id'         => $snail->id,
            'name'       => 'Cosrx Advanced Snail 96 Mucin Essence',
            'brand'      => 'Cosrx',
            'type'       => 'Serum',
            'concerns'   => [ProductTypes::concern('hydration')['name']],
            'price'      => 1450,
            'rating'     => null,
            'reviews'    => 0,
            'department' => 'beauty',
        ], $rows[0]);
    }

    public function test_type_and_concern_narrow_a_search_without_words(): void
    {
        $this->shelfProduct('face-wash', 500, ['concerns' => ['hydration']]);
        $acneWash = $this->shelfProduct('face-wash', 650, ['concerns' => ['acne']]);
        $this->shelfProduct('serum', 900, ['concerns' => ['acne']]);

        $this->assertSame([$acneWash->id], array_column($this->search(['type' => 'face-wash', 'concern' => 'acne']), 'id'));
        $this->assertCount(2, $this->search(['type' => 'face-wash']));
        $this->assertCount(2, $this->search(['concern' => 'acne']));
    }

    public function test_a_search_never_returns_more_than_eight(): void
    {
        for ($i = 0; $i < 11; $i++) {
            $this->shelfProduct('serum', 500 + $i);
        }

        $this->assertCount(8, $this->search(['type' => 'serum']));
    }

    public function test_max_price_is_the_price_the_card_charges(): void
    {
        // 1000 with 20% off while the offer runs: the card charges 800.
        $offer = $this->shelfProduct('serum', 1000, [
            'discount' => 20, 'offer_start_date' => now()->subDay(), 'offer_end_date' => now()->addDay(),
        ]);
        $this->shelfProduct('serum', 950);

        $rows = $this->search(['type' => 'serum', 'max_price' => 900]);

        $this->assertSame([$offer->id], array_column($rows, 'id'));
        $this->assertSame(800, $rows[0]['price']);
    }

    public function test_nothing_sold_out_switched_off_or_unpriced_is_returned(): void
    {
        $onSale = $this->shelfProduct('serum', 700, ['name' => 'Niacinamide Serum']);
        $this->shelfProduct('serum', 700, ['name' => 'Niacinamide Serum Sold Out', 'stock' => 0]);
        $this->shelfProduct('serum', 700, ['name' => 'Niacinamide Serum Hidden', 'status' => Status::INACTIVE]);
        $this->shelfProduct('serum', 700, ['name' => 'Niacinamide Serum Marked Out', 'show_stock_out' => Activity::ENABLE]);
        $this->shelfProduct('serum', 0, ['name' => 'Niacinamide Serum Free']);
        $this->shelfProduct('serum', 700, ['name' => 'Niacinamide Serum Till Only', 'pos_only' => \App\Enums\Ask::YES]);

        $this->assertSame([$onSale->id], array_column($this->search(['query' => 'niacinamide serum']), 'id'));
        $this->assertSame([$onSale->id], array_column($this->search(['type' => 'serum']), 'id'));
    }

    public function test_a_fashion_product_is_marked_and_carries_no_skin_concerns(): void
    {
        $fashion = ProductCategory::create(['name' => 'Fashion', 'slug' => 'fashion', 'status' => Status::ACTIVE]);
        $women   = ProductCategory::create(['name' => "Women's Fashion", 'slug' => 'womens-fashion', 'status' => Status::ACTIVE, 'parent_id' => $fashion->id]);
        Fashion::forget();

        $this->shelfProduct('face-wash', 900, [
            'name' => 'Silk Georgette Scarf', 'product_category_id' => $women->id, 'concerns' => ['acne'],
        ]);

        $row = $this->search(['query' => 'georgette scarf'])[0];

        $this->assertSame('fashion', $row['department']);
        $this->assertNull($row['type']);
        $this->assertSame([], $row['concerns']);
    }

    public function test_a_search_with_nothing_to_search_on_is_an_error_she_can_read(): void
    {
        $result = $this->tools()->run('search_products', (object) []);

        $this->assertTrue($result['error']);
        $this->assertSame([], $result['ids']);
        $this->assertStringContainsString('query', $result['content']);
    }

    public function test_a_search_that_finds_nothing_says_so_without_being_an_error(): void
    {
        $result = $this->tools()->run('search_products', (object) ['query' => 'beard oil']);

        $this->assertFalse($result['error']);
        $this->assertSame([], $result['ids']);
        $this->assertSame([], json_decode($result['content'], true)['products']);
    }

    public function test_an_unknown_tool_or_a_broken_input_is_an_error_result_not_a_crash(): void
    {
        $this->shelfProduct('serum', 700);

        foreach ([
            ['delete_products', (object) ['id' => 1]],
            ['search_products', 'serum'],
            ['search_products', null],
            ['search_products', (object) ['type' => ['serum']]],
            ['search_products', (object) ['type' => 'not-a-type']],
            ['search_products', (object) ['query' => str_repeat('a', 5000)]],
            ['product_details', (object) []],
            ['product_details', (object) ['id' => 'abc']],
        ] as [$name, $input]) {
            $result = $this->tools()->run($name, $input);

            $this->assertIsString($result['content']);
            $this->assertIsBool($result['error']);
            $this->assertIsArray($result['ids']);
        }

        $this->assertTrue($this->tools()->run('delete_products', (object) [])['error']);
        $this->assertTrue($this->tools()->run('product_details', (object) [])['error']);
    }

    public function test_the_ids_of_a_lookup_are_the_products_it_showed_her(): void
    {
        $a = $this->shelfProduct('serum', 700);
        $b = $this->shelfProduct('serum', 800);

        $result = $this->tools()->run('search_products', (object) ['type' => 'serum']);

        $this->assertEqualsCanonicalizing([$a->id, $b->id], $result['ids']);
        $this->assertSame([$a->id], $this->tools()->run('product_details', (object) ['id' => $a->id])['ids']);
    }

    public function test_the_details_of_a_product_hold_its_description_as_plain_text(): void
    {
        $product = $this->shelfProduct('face-wash', 650, [
            'name'        => 'Salicylic Acid Daily Gentle Cleanser',
            'description' => '<p>A gentle <strong>BHA</strong> cleanser.</p><script>alert(1)</script><p>' . str_repeat('Long text. ', 400) . '</p>',
            'concerns'    => ['acne'],
        ]);

        $result  = $this->tools()->run('product_details', (object) ['id' => $product->id]);
        $details = json_decode($result['content'], true);

        $this->assertFalse($result['error']);
        $this->assertSame($product->id, $details['id']);
        $this->assertSame(650, $details['price']);
        $this->assertStringStartsWith('A gentle BHA cleanser.', $details['description']);
        $this->assertStringNotContainsString('<', $details['description']);
        $this->assertStringNotContainsString('alert(1)', $details['description']);
        $this->assertLessThanOrEqual(1500, mb_strlen($details['description']));
        $this->assertSame(ProductTypes::type('face-wash')['usage'], $details['how_to_use']);
    }

    public function test_the_details_of_an_id_that_is_not_on_sale_are_an_error(): void
    {
        $soldOut = $this->shelfProduct('serum', 700, ['stock' => 0]);

        foreach ([999999, $soldOut->id, 0, -4] as $id) {
            $result = $this->tools()->run('product_details', (object) ['id' => $id]);

            $this->assertTrue($result['error'], "id $id");
            $this->assertSame([], $result['ids']);
        }
    }

    public function test_shop_info_states_the_delivery_charge_and_the_shops(): void
    {
        $result = $this->tools()->run('shop_info', (object) []);
        $info   = json_decode($result['content'], true);

        $this->assertFalse($result['error']);
        $this->assertSame([], $result['ids']);
        $this->assertSame(\App\Support\DeliveryCharges::phrase(), $info['delivery_charge']);
        $this->assertCount(count(\App\Support\Stores::all()), $info['shops']);
        $this->assertArrayHasKey('hours', $info['shops'][0]);
        $this->assertArrayHasKey('address', $info['shops'][0]);
    }

    public function test_cards_are_the_shops_own_cards_in_the_order_given(): void
    {
        $a = $this->shelfProduct('serum', 700);
        $b = $this->shelfProduct('serum', 800);

        $cards = $this->tools()->cards([$b->id, $a->id]);

        $this->assertSame([$b->id, $a->id], array_column($cards, 'id'));
        $this->assertArrayHasKey('slug', $cards[0]);
        $this->assertArrayHasKey('currency_price', $cards[0]);
    }

    public function test_cards_drop_whatever_is_no_longer_on_sale(): void
    {
        $kept    = $this->shelfProduct('serum', 700);
        $soldOut = $this->shelfProduct('serum', 700, ['stock' => 0]);
        $hidden  = $this->shelfProduct('serum', 700, ['status' => Status::INACTIVE]);

        $this->assertSame([$kept->id], array_column($this->tools()->cards([$soldOut->id, 999999, $kept->id, $hidden->id, $kept->id]), 'id'));
        $this->assertSame([$kept->id], $this->tools()->onSale([$soldOut->id, $kept->id, 999999]));
        $this->assertSame([], $this->tools()->cards([]));
    }
}
