<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Http\Resources\SimpleProductResource;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariation;
use App\Support\CardPrice;
use App\Support\SpecialPrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * One price for the product card and for anything that reasons about what a
 * card will charge (the adviser checks a budget against it, 2026-12-05).
 *
 * SimpleProductResource used to work the price out inline. CardPrice now
 * holds that arithmetic and the resource reads it, so the two cannot drift:
 * every case below compares the helper with what the card actually prints.
 */
class CardPriceTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    private function product(array $attributes = []): Product
    {
        $n        = ++$this->sequence;
        $category = ProductCategory::firstOrCreate(['slug' => 'skin-care'], ['name' => 'Skin Care', 'status' => Status::ACTIVE]);

        return Product::create($attributes + [
            'name'                => 'Face wash ' . $n,
            'slug'                => 'face-wash-' . $n,
            'sku'                 => 'SKU' . $n,
            'status'              => Status::ACTIVE,
            'can_purchasable'     => Ask::YES,
            'buying_price'        => 800,
            'selling_price'       => 1220,
            'variation_price'     => 1220,
            'product_category_id' => $category->id,
        ]);
    }

    private function card(Product $product): array
    {
        return (new SimpleProductResource($product))->toArray(request());
    }

    /** What ProductListComponent.cartLine puts in the cart for this card. */
    private function cardCharges(array $card): float
    {
        return (float) ($card['is_offer'] ? $card['flat_discounted_price'] : $card['flat_price']);
    }

    private function assertMatchesTheCard(Product $product): CardPrice
    {
        $product = $product->fresh()->load('variations', 'taxes');
        $card    = $this->card($product);
        $price   = CardPrice::of($product);

        $this->assertSame($card['is_offer'], $price->isOffer);
        $this->assertEqualsWithDelta((float) $card['flat_price'], $price->price, 0.005);
        $this->assertEqualsWithDelta((float) $card['flat_discounted_price'], $price->discounted, 0.005);
        $this->assertSame($this->cardCharges($card), $price->charged());

        return $price;
    }

    public function test_a_plain_price_is_what_the_card_charges(): void
    {
        $price = $this->assertMatchesTheCard($this->product());

        $this->assertFalse($price->isOffer);
        $this->assertSame(1220.0, $price->charged());
    }

    public function test_a_percent_offer_inside_its_window_is_charged(): void
    {
        $price = $this->assertMatchesTheCard($this->product([
            'discount'         => 10,
            'offer_start_date' => now()->subDay()->format('Y-m-d H:i:s'),
            'offer_end_date'   => now()->addDay()->format('Y-m-d H:i:s'),
        ]));

        $this->assertTrue($price->isOffer);
        $this->assertSame(1098.0, $price->charged());
    }

    public function test_an_offer_that_ended_yesterday_charges_the_regular_price(): void
    {
        $price = $this->assertMatchesTheCard($this->product([
            'discount'         => 10,
            'offer_start_date' => now()->subDays(5)->format('Y-m-d H:i:s'),
            'offer_end_date'   => now()->subDay()->format('Y-m-d H:i:s'),
        ]));

        $this->assertFalse($price->isOffer);
        $this->assertSame(1220.0, $price->charged());
    }

    public function test_a_typed_special_price_is_charged_to_the_taka(): void
    {
        $product = $this->product();
        SpecialPrice::put($product, 990);
        $product->save();

        $price = $this->assertMatchesTheCard($product);

        $this->assertTrue($price->isOffer);
        $this->assertSame(990.0, $price->charged());
    }

    public function test_a_product_with_variations_charges_its_variation_price(): void
    {
        $product = $this->product(['variation_price' => 1500])->fresh()->load('taxes');
        $product->setRelation('variations', collect([new ProductVariation()]));

        $card  = $this->card($product);
        $price = CardPrice::of($product);

        $this->assertSame(1500.0, (float) $card['flat_price']);
        $this->assertSame(1500.0, $price->charged());
    }

    public function test_the_numbers_alone_give_the_same_answer_as_the_product(): void
    {
        $start   = now()->subDay()->format('Y-m-d H:i:s');
        $end     = now()->addDay()->format('Y-m-d H:i:s');
        $product = $this->product(['variation_price' => 1500, 'discount' => 12.5, 'offer_start_date' => $start, 'offer_end_date' => $end])
            ->fresh()->load('variations');

        $this->assertSame(CardPrice::of($product)->charged(), CardPrice::from(1220, 1500, false, 12.5, $start, $end)->charged());
        $this->assertSame(1067.5, CardPrice::from(1220, 1500, false, 12.5, $start, $end)->charged());
        $this->assertSame(1312.5, CardPrice::from(1220, 1500, true, 12.5, $start, $end)->charged());
        $this->assertSame(1500.0, CardPrice::from(1220, 1500, true, 12.5, null, null)->charged());
    }
}
