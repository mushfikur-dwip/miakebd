<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Product;
use App\Models\ProductSection;
use App\Models\Stock;
use App\Models\StockAdjustment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The home page's section carousels draw the same add-to-cart / Buy Now cards
 * as every listing. Their query did not select what a stock figure takes, so
 * SimpleProductResource answered `stock: null` and the card invented 100: an
 * out-of-stock product looked buyable on the home page and the addition was
 * only refused by the server at Confirm Order - and, the cart being persisted,
 * on every retry after that.
 */
class HomeSectionStockTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    private function product(string $name, array $attributes = []): Product
    {
        $n = ++$this->sequence;

        return Product::create($attributes + [
            'name'            => $name,
            'slug'            => 'product-' . $n,
            'sku'             => 'SKU' . $n,
            'status'          => Status::ACTIVE,
            'can_purchasable' => Ask::YES,
            'buying_price'    => 500,
            'selling_price'   => 1200,
            'variation_price' => 1200,
        ]);
    }

    private function stock(Product $product, int $quantity): void
    {
        Stock::create([
            'product_id' => $product->id,
            'model_type' => StockAdjustment::class,
            'model_id'   => 0,
            'item_type'  => Product::class,
            'item_id'    => $product->id,
            'quantity'   => $quantity,
            'status'     => Status::ACTIVE,
        ]);
    }

    private function section(Product ...$products): void
    {
        $section = ProductSection::create([
            'name'   => 'Best sellers',
            'slug'   => 'best-sellers',
            'status' => Status::ACTIVE,
        ]);
        $section->products()->attach(collect($products)->pluck('id')->all());
    }

    private function card(string $slug): array
    {
        $sections = $this->getJson('/api/frontend/product-section')->assertOk()->json('data');

        return collect($sections[0]['products'])->keyBy('slug')->get($slug);
    }

    public function test_a_section_card_carries_a_real_stock_figure_and_purchase_limit(): void
    {
        $soldOut = $this->product('Sold out serum', [
            'show_stock_out'            => Activity::ENABLE,
            'maximum_purchase_quantity' => 3,
        ]);
        $this->section($soldOut);

        $card = $this->card('product-1');

        $this->assertSame(0, $card['stock'], 'the card must not have to guess a stock figure');
        $this->assertSame(3, (int) $card['maximum_purchase_quantity']);
    }

    public function test_a_product_in_stock_is_still_offered_on_the_home_page(): void
    {
        $inStock = $this->product('Night cream', ['show_stock_out' => Activity::DISABLE]);
        $this->stock($inStock, 7);
        $this->section($inStock);

        $card = $this->card('product-1');

        $this->assertIsInt($card['stock']);
        $this->assertGreaterThan(0, $card['stock']);
    }
}
