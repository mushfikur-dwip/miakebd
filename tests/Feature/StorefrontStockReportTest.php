<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use App\Http\Resources\SimpleProductVariationResource;
use App\Models\Campaign;
use App\Models\Product;
use App\Models\ProductVariation;
use App\Models\Stock;
use App\Support\ProductSeoContent;
use App\Support\SeoSchema;
use App\Support\StockPolicy;
use App\Support\StorefrontStock;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Sold beyond stock (2026-10-31): the website marks a product "Stock out" at a
 * reported stock of 0 and caps the cart at it. While the "stock cannot be
 * zero" switch is off the shop sells past stock, so a counted product is
 * reported the way an uncounted one always was. The till sees the real count.
 */
class StorefrontStockReportTest extends TestCase
{
    use RefreshDatabase;

    private ?string $savedCeiling = null;

    protected function setUp(): void
    {
        parent::setUp();

        // The site's "non-purchase maximum quantity", which uncounted products
        // report instead of a count.
        $this->savedCeiling = getenv('NON_PURCHASE_QUANTITY') === false ? null : getenv('NON_PURCHASE_QUANTITY');
        $this->ceiling('100');
        CachePublicResponse::flush();
    }

    protected function tearDown(): void
    {
        $this->ceiling($this->savedCeiling);
        parent::tearDown();
    }

    private function ceiling(?string $value): void
    {
        if ($value === null) {
            putenv('NON_PURCHASE_QUANTITY');
            unset($_ENV['NON_PURCHASE_QUANTITY'], $_SERVER['NON_PURCHASE_QUANTITY']);
            return;
        }
        putenv('NON_PURCHASE_QUANTITY=' . $value);
        $_ENV['NON_PURCHASE_QUANTITY']    = $value;
        $_SERVER['NON_PURCHASE_QUANTITY'] = $value;
    }

    private function switchOff(): void
    {
        Settings::group(StockPolicy::GROUP)->set([StockPolicy::KEY => Ask::NO]);
        app(StockPolicy::class)->forget();
    }

    // ------------------------------------------------------------ the rule

    public function test_switch_on_reports_the_real_stock(): void
    {
        $this->assertSame(0, StorefrontStock::reported(0, Ask::YES, Activity::DISABLE));
        $this->assertSame(3, StorefrontStock::reported(3, Ask::YES, Activity::DISABLE));
    }

    public function test_switch_off_reports_a_counted_zero_like_an_uncounted_product(): void
    {
        $this->switchOff();

        $this->assertSame(100, StorefrontStock::reported(0, Ask::YES, Activity::DISABLE));
        $this->assertSame(100, StorefrontStock::reported(-3, Ask::YES, Activity::DISABLE));
    }

    public function test_switch_off_keeps_a_higher_real_stock(): void
    {
        $this->switchOff();

        $this->assertSame(500, StorefrontStock::reported(500, Ask::YES, Activity::DISABLE));
    }

    public function test_a_manual_stock_out_still_reads_zero(): void
    {
        $this->switchOff();

        $this->assertSame(0, StorefrontStock::reported(50, Ask::YES, Activity::ENABLE));
    }

    public function test_an_uncounted_product_reads_the_non_purchase_quantity(): void
    {
        $this->assertSame(100, StorefrontStock::reported(-4, Ask::NO, Activity::DISABLE));
    }

    public function test_the_till_sees_the_real_stock(): void
    {
        $this->switchOff();

        $this->assertSame(0, StorefrontStock::reported(0, Ask::YES, Activity::DISABLE, true));
        $this->assertSame(7, StorefrontStock::reported(7, Ask::YES, Activity::ENABLE, true), '"show stock out" is a website flag');
        $this->assertSame(100, StorefrontStock::reported(2, Ask::NO, Activity::DISABLE, true));
    }

    // ------------------------------------------------------------ a page that uses it

    private function campaignCard(int $held): array
    {
        $product = Product::create([
            'name' => 'Cream', 'slug' => 'cream', 'sku' => 'CREAM1', 'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES,
            'show_stock_out' => Activity::DISABLE, 'buying_price' => 100, 'selling_price' => 150, 'variation_price' => 150,
            'maximum_purchase_quantity' => 100,
        ]);
        if ($held) {
            Stock::create([
                'product_id' => $product->id, 'outlet_id' => null, 'model_type' => Product::class, 'model_id' => $product->id,
                'item_type' => Product::class, 'item_id' => $product->id, 'quantity' => $held, 'status' => Status::ACTIVE,
            ]);
        }
        $campaign = Campaign::create([
            'name' => 'Eid', 'slug' => 'eid', 'type' => 1, 'status' => Status::ACTIVE,
            'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(),
        ]);
        $campaign->products()->attach($product->id, ['special_price' => 120]);

        return $this->getJson('/api/frontend/campaign/products/eid')->assertOk()->json('data.0');
    }

    public function test_a_campaign_card_reports_the_real_stock_with_the_switch_on(): void
    {
        $this->assertSame(3, $this->campaignCard(3)['stock']);
    }

    public function test_a_campaign_card_sells_past_stock_with_the_switch_off(): void
    {
        $this->switchOff();

        $this->assertSame(100, $this->campaignCard(0)['stock']);
    }

    public function test_the_product_page_sells_past_stock_with_the_switch_off(): void
    {
        $this->switchOff();
        Product::create([
            'name' => 'Toner', 'slug' => 'toner', 'sku' => 'TONER1', 'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES,
            'show_stock_out' => Activity::DISABLE, 'buying_price' => 100, 'selling_price' => 150, 'variation_price' => 150,
            'maximum_purchase_quantity' => 100,
        ]);

        $this->getJson('/api/frontend/product/show/toner')->assertOk()->assertJsonPath('data.stock', 100);
    }

    // ------------------------------------------------------------ what the product page prints

    /**
     * "Available: (N)" on the product page. The figure the cart is capped at
     * (stock) is not the shelf while the switch is off, so the page prints the
     * shelf: a counted product's real count, never below 0. An uncounted
     * product has none and keeps printing what it always did.
     */
    public function test_the_shelf_is_the_real_count_of_a_counted_product(): void
    {
        $this->assertSame(3, StorefrontStock::shelf(3, Ask::YES));
        $this->assertSame(0, StorefrontStock::shelf(-2, Ask::YES), 'sold beyond stock: nothing on the shelf');
        $this->assertNull(StorefrontStock::shelf(5, Ask::NO), 'an uncounted product has no count to print');
    }

    public function test_the_product_page_prints_the_shelf_while_selling_past_it(): void
    {
        $this->switchOff();
        $product = Product::create([
            'name' => 'Serum', 'slug' => 'serum', 'sku' => 'SERUM1', 'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES,
            'show_stock_out' => Activity::DISABLE, 'buying_price' => 100, 'selling_price' => 150, 'variation_price' => 150,
            'maximum_purchase_quantity' => 100,
        ]);
        Stock::create([
            'product_id' => $product->id, 'outlet_id' => null, 'model_type' => Product::class, 'model_id' => $product->id,
            'item_type' => Product::class, 'item_id' => $product->id, 'quantity' => 3, 'status' => Status::ACTIVE,
        ]);

        $this->getJson('/api/frontend/product/show/serum')->assertOk()
            ->assertJsonPath('data.stock', 100)
            ->assertJsonPath('data.shelf_stock', 3);
    }

    public function test_a_variation_prints_its_shelf_too(): void
    {
        $this->switchOff();
        $product   = (new Product())->forceFill(['can_purchasable' => Ask::YES, 'show_stock_out' => Activity::DISABLE, 'discount' => 0]);
        $variation = (new ProductVariation())->forceFill(['id' => 1, 'price' => 150, 'sku' => 'V1', 'stock_items_sum_quantity' => 2]);
        $variation->setRelation('product', $product);

        $data = (new SimpleProductVariationResource($variation))->resolve(Request::create('/api/frontend/product/initial-variation/1'));
        $this->assertSame(100, $data['stock']);
        $this->assertSame(2, $data['shelf_stock']);
    }

    /** The generated "Is it in stock?" answer must not promise a day for an empty shelf. */
    public function test_the_stock_answer_promises_no_day_for_an_empty_shelf(): void
    {
        $this->switchOff();
        $product = Product::create([
            'name' => 'Mask', 'slug' => 'mask', 'sku' => 'MASK1', 'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES,
            'show_stock_out' => Activity::DISABLE, 'buying_price' => 100, 'selling_price' => 150, 'variation_price' => 150,
        ]);

        $answer = collect(ProductSeoContent::build($product)['faqs'])->firstWhere('question', 'Is Mask in stock?')['answer'];
        $this->assertStringContainsString('order it now', $answer);
        $this->assertStringNotContainsString('ships within a day', $answer);
    }

    // ------------------------------------------------------------ Google's copy of the page

    /**
     * SeoSchema::isInStock feeds the product JSON-LD, the catalogue feeds and
     * the generated "Is it in stock?" answer. Google disapproves an item whose
     * structured data and page disagree, so it must say "in stock" exactly
     * when the page sells the product, in both switch positions.
     */
    public function test_the_structured_data_says_in_stock_exactly_when_the_page_sells(): void
    {
        foreach ([true, false] as $switchOn) {
            if (!$switchOn) {
                $this->switchOff();
            }
            foreach ([Ask::YES, Ask::NO] as $canPurchasable) {
                foreach ([Activity::DISABLE, Activity::ENABLE] as $showStockOut) {
                    foreach ([0, 3] as $held) {
                        $product = (new Product())->forceFill([
                            'can_purchasable' => $canPurchasable, 'show_stock_out' => $showStockOut, 'stock_items_sum_quantity' => $held,
                        ]);
                        $this->assertSame(
                            StorefrontStock::reported($held, $canPurchasable, $showStockOut) > 0,
                            SeoSchema::isInStock($product),
                            sprintf('switch %s, can_purchasable %d, show_stock_out %d, %d held', $switchOn ? 'on' : 'off', $canPurchasable, $showStockOut, $held)
                        );
                    }
                }
            }
        }
    }
}
