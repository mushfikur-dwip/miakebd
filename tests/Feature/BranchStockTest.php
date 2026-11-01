<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Status;
use App\Http\Requests\PaginateRequest;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Stock;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Exercises branch-wise stock against a real database.
 *
 * The stock screen is assembled from three queries and a pile of in-PHP
 * grouping, none of which any test covered - so "the stock page is wrong" had
 * no way to be answered except by reading the code and guessing. These pin the
 * behaviour that matters: every product appears whether or not it has ever
 * moved, each branch's number is its own, and the total the storefront shows
 * is the sum across branches.
 */
class BranchStockTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $name, string $sku): Product
    {
        return Product::create([
            'name'            => $name,
            'slug'            => str($name)->slug()->value(),
            'sku'             => $sku,
            'status'          => Status::ACTIVE,
            'can_purchasable' => Ask::YES,
            'buying_price'    => 100,
            'selling_price'   => 150,
            'variation_price' => 150,
        ]);
    }

    private function outlet(string $name): Outlet
    {
        return Outlet::create([
            'name'     => $name,
            'email'    => str($name)->slug()->value() . '@example.test',
            'phone'    => '01700000000',
            'city'     => 'Dhaka',
            'state'    => 'Dhaka',
            'zip_code' => '1212',
            'address'  => $name . ', Dhaka',
            'status'   => Status::ACTIVE,
        ]);
    }

    private function move(Product $product, ?Outlet $outlet, int $quantity): void
    {
        Stock::create([
            'product_id' => $product->id,
            'outlet_id'  => $outlet?->id,
            'model_type' => Product::class,
            'model_id'   => $product->id,
            'item_type'  => Product::class,
            'item_id'    => $product->id,
            'quantity'   => $quantity,
            'status'     => Status::ACTIVE,
        ]);
    }

    private function rows(array $query = []): array
    {
        $request = PaginateRequest::create('/api/admin/stock', 'GET', $query + ['paginate' => 0]);
        $request->setContainer(app())->validateResolved();

        return app(StockService::class)->list($request);
    }

    public function test_a_product_that_has_never_moved_still_appears_with_zero(): void
    {
        $this->product('Never Purchased', 'SKU-NEVER');

        $rows = $this->rows();

        $this->assertCount(1, $rows);
        $this->assertSame('Never Purchased', $rows[0]['product_name']);
        $this->assertSame(0, $rows[0]['stock']);
    }

    public function test_quantity_is_the_sum_across_every_branch(): void
    {
        $product = $this->product('Sunscreen', 'SKU-SUN');
        $gulshan = $this->outlet('Gulshan');
        $dhanmondi = $this->outlet('Dhanmondi');

        $this->move($product, $gulshan, 12);
        $this->move($product, $dhanmondi, 5);
        $this->move($product, null, 3);   // unassigned pool
        $this->move($product, $gulshan, -2); // a POS sale at Gulshan

        $rows = $this->rows();

        // 12 + 5 + 3 - 2. This is the figure the storefront shows.
        $this->assertSame(18, $rows[0]['stock']);

        $byBranch = collect($rows[0]['outlet_stocks'])->pluck('quantity', 'outlet_name')->all();
        $this->assertSame(10, $byBranch['Gulshan']);
        $this->assertSame(5, $byBranch['Dhanmondi']);
        $this->assertSame(3, $byBranch['Unassigned']);
    }

    public function test_a_branch_holding_nothing_is_still_listed_as_zero(): void
    {
        $product = $this->product('Face Wash', 'SKU-FACE');
        $gulshan = $this->outlet('Gulshan');
        $this->outlet('Uttara');

        $this->move($product, $gulshan, 4);

        $byBranch = collect($this->rows()[0]['outlet_stocks'])->pluck('quantity', 'outlet_name')->all();

        $this->assertSame(4, $byBranch['Gulshan']);
        $this->assertArrayHasKey('Uttara', $byBranch);
        $this->assertSame(0, $byBranch['Uttara']);
    }

    public function test_filtering_by_branch_reports_only_that_branch(): void
    {
        $product = $this->product('Serum', 'SKU-SERUM');
        $gulshan = $this->outlet('Gulshan');
        $dhanmondi = $this->outlet('Dhanmondi');

        $this->move($product, $gulshan, 7);
        $this->move($product, $dhanmondi, 9);

        $rows = $this->rows(['outlet_id' => $gulshan->id]);

        $this->assertSame(7, $rows[0]['stock']);
        $this->assertCount(1, $rows[0]['outlet_stocks']);
        $this->assertSame('Gulshan', $rows[0]['outlet_stocks'][0]['outlet_name']);
    }

    public function test_zero_selects_the_unassigned_pool(): void
    {
        $product = $this->product('Toner', 'SKU-TONER');
        $gulshan = $this->outlet('Gulshan');

        $this->move($product, $gulshan, 6);
        $this->move($product, null, 2);

        $rows = $this->rows(['outlet_id' => 0]);

        $this->assertSame(2, $rows[0]['stock']);
    }

    public function test_sku_search_finds_the_product_a_barcode_scan_resolves_to(): void
    {
        $this->product('Sunscreen', 'SKU-SUN-01');
        $this->product('Lipstick', 'SKU-LIP-02');

        $rows = $this->rows(['sku' => 'SKU-LIP-02']);

        $this->assertCount(1, $rows);
        $this->assertSame('Lipstick', $rows[0]['product_name']);
    }

    /**
     * The edit dialog on the stock screen: type how many units arrived at each
     * branch, save, and they are added to what the branch holds. Stock is
     * never lowered by hand.
     */
    private function addStock(Product $product, array $perBranch): void
    {
        $request = \App\Http\Requests\StockItemUpdateRequest::create('/api/admin/stock/update-item', 'POST', [
            'product_id'   => $product->id,
            'variation_id' => 0,
            'stocks'       => json_encode($perBranch),
        ]);
        $request->setContainer(app())->setRedirector(app('redirect'))->validateResolved();

        app(\App\Services\StockAdjustmentService::class)->updateItemStock($request);
    }

    public function test_added_stock_goes_on_top_of_what_the_branch_holds(): void
    {
        $product = $this->product('Cleanser', 'SKU-CLEAN');
        $gulshan = $this->outlet('Gulshan');

        $this->move($product, $gulshan, 3);

        $this->addStock($product, [['outlet_id' => $gulshan->id, 'add' => 25]]);

        $this->assertSame(28, $this->rows()[0]['stock']);
    }

    public function test_adding_nothing_writes_nothing(): void
    {
        $product = $this->product('Mask', 'SKU-MASK');
        $gulshan = $this->outlet('Gulshan');

        $this->move($product, $gulshan, 8);
        $before = Stock::count();

        $this->addStock($product, [['outlet_id' => $gulshan->id, 'add' => 0]]);

        // A no-op save must not litter the ledger with zero-quantity rows.
        $this->assertSame($before, Stock::count());
        $this->assertSame(8, $this->rows()[0]['stock']);
    }

    public function test_the_edit_cannot_lower_a_branch(): void
    {
        $product = $this->product('Scrub', 'SKU-SCRUB');
        $gulshan = $this->outlet('Gulshan');
        $this->move($product, $gulshan, 14);

        $this->expectException(\Illuminate\Validation\ValidationException::class);

        $this->addStock($product, [['outlet_id' => $gulshan->id, 'add' => -14]]);
    }

    public function test_adding_to_one_branch_leaves_the_others_alone(): void
    {
        $product = $this->product('Balm', 'SKU-BALM');
        $gulshan = $this->outlet('Gulshan');
        $dhanmondi = $this->outlet('Dhanmondi');

        $this->move($product, $gulshan, 10);
        $this->move($product, $dhanmondi, 4);

        $this->addStock($product, [['outlet_id' => $gulshan->id, 'add' => 1]]);

        $byBranch = collect($this->rows()[0]['outlet_stocks'])->pluck('quantity', 'outlet_name')->all();
        $this->assertSame(11, $byBranch['Gulshan']);
        $this->assertSame(4, $byBranch['Dhanmondi']);
        $this->assertSame(15, $this->rows()[0]['stock']);
    }

    public function test_a_product_not_stock_controlled_still_reports_its_real_count(): void
    {
        $product = $this->product('Gift Card', 'SKU-GIFT');
        $product->update(['can_purchasable' => Ask::NO]);
        $gulshan = $this->outlet('Gulshan');

        $this->move($product, $gulshan, 11);

        $rows = $this->rows();

        // The storefront ignores this number for such products, but the stock
        // screen has to show it or it cannot be corrected.
        $this->assertSame(11, $rows[0]['stock']);
        $this->assertFalse($rows[0]['stock_tracked']);
    }

    // ------------------------------------------------------------ Sort by

    public function test_sorting_by_stock_orders_every_row_before_the_page_is_cut(): void
    {
        $ramc  = $this->outlet('RAMC');
        $aloe  = $this->product('Aloe Gel', 'A1');
        $this->product('Bee Balm', 'B1'); // never moved: 0
        $cica  = $this->product('Cica Cream', 'C1');
        $toner = $this->product('Daily Toner', 'D1');
        $this->move($aloe, $ramc, 5);
        $this->move($cica, $ramc, 12);
        $this->move($toner, $ramc, 5);

        $names = fn (array $query) => array_column($this->rows($query), 'product_name');

        // Equal counts keep name order, whichever way the counts run.
        $this->assertSame(['Bee Balm', 'Aloe Gel', 'Daily Toner', 'Cica Cream'],
            $names(['order_column' => 'stock', 'order_type' => 'asc']));
        $this->assertSame(['Cica Cream', 'Aloe Gel', 'Daily Toner', 'Bee Balm'],
            $names(['order_column' => 'stock', 'order_type' => 'desc']));

        // Page one holds the lowest counts of the whole list, not the lowest
        // of whatever the default order happened to put on it.
        $request = PaginateRequest::create('/api/admin/stock', 'GET',
            ['paginate' => 1, 'per_page' => 2, 'order_column' => 'stock', 'order_type' => 'asc']);
        $request->setContainer(app())->validateResolved();
        $first = app(StockService::class)->list($request);
        $this->assertSame(['Bee Balm', 'Aloe Gel'], array_column($first->items(), 'product_name'));
    }

    public function test_sorting_by_stock_follows_the_branch_filter(): void
    {
        $ramc  = $this->outlet('RAMC');
        $prime = $this->outlet('Prime');
        // Created first, so id order would put it first: only the counts can decide.
        $serum = $this->product('Snail Serum', 'S1');
        $mask  = $this->product('Clay Mask', 'M1');
        $this->move($mask, $ramc, 10);
        $this->move($mask, $prime, 1);   // 11 in all
        $this->move($serum, $ramc, 2);
        $this->move($serum, $prime, 20); // 22 in all

        $names = fn (array $query) => array_column($this->rows($query), 'product_name');

        $this->assertSame(['Clay Mask', 'Snail Serum'], $names(['order_column' => 'stock', 'order_type' => 'asc']));
        // Filtered to RAMC the page shows RAMC's counts, so it sorts by them.
        $this->assertSame(['Snail Serum', 'Clay Mask'],
            $names(['order_column' => 'stock', 'order_type' => 'asc', 'outlet_id' => $ramc->id]));
    }
}
