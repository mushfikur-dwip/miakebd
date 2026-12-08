<?php

namespace App\Services;

use App\Enums\Status;
use App\Enums\StockAdjustmentType;
use App\Http\Requests\PaginateRequest;
use App\Http\Requests\StockAdjustmentRequest;
use App\Http\Requests\StockForceTotalRequest;
use App\Http\Requests\StockItemUpdateRequest;
use App\Libraries\QueryExceptionLibrary;
use App\Models\Product;
use App\Models\ProductVariation;
use App\Models\Stock;
use App\Models\StockAdjustment;
use App\Support\BranchAccess;
use App\Support\CashException;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StockAdjustmentService
{
    public ?StockAdjustment $stockAdjustment = null;

    protected array $stockAdjustmentFilter = [
        'type',
        'from_outlet_id',
        'to_outlet_id',
        'reference_no',
    ];

    /**
     * The adjustment history. Sorts only by a column the page offers (an
     * unknown one used to be a 422), can be narrowed to one branch on either
     * side of a movement, and shows staff bound to branches only the
     * movements that touched theirs.
     *
     * @throws Exception
     */
    public function list(PaginateRequest $request)
    {
        try {
            $requests    = $request->all();
            $method      = $request->get('paginate', 0) == 1 ? 'paginate' : 'get';
            $methodValue = $request->get('paginate', 0) == 1 ? $request->get('per_page', 10) : '*';
            $orderColumn = in_array($request->get('order_column'), ['id', 'date', 'type', 'reference_no'], true)
                ? $request->get('order_column')
                : 'id';
            $orderType   = $request->get('order_type') === 'asc' ? 'asc' : 'desc';
            // One branch, whichever side it was on: what went into it, and
            // what a transfer took out of it.
            $outletId    = $request->get('outlet_id');
            $access      = BranchAccess::current();

            return StockAdjustment::with('fromOutlet', 'toOutlet', 'creator')
                ->withCount('stocks')
                ->where(function ($query) use ($requests) {
                    foreach ($requests as $key => $value) {
                        if (in_array($key, $this->stockAdjustmentFilter) && !blank($value)) {
                            if ($key === 'reference_no') {
                                $query->where($key, 'like', '%' . $value . '%');
                            } else {
                                $query->where($key, $value);
                            }
                        }
                    }
                })
                ->when(!blank($outletId), fn($query) => $query->where(fn($side) => $side
                    ->where('from_outlet_id', (int) $outletId)
                    ->orWhere('to_outlet_id', (int) $outletId)))
                ->when($access->restricted(), fn($query) => $query->where(fn($side) => $side
                    ->whereIn('from_outlet_id', $access->ids())
                    ->orWhereIn('to_outlet_id', $access->ids())))
                ->orderBy($orderColumn, $orderType)
                // Two movements saved in the same second still come in one order.
                ->orderBy('id', $orderType)
                ->$method($methodValue);
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function show(StockAdjustment $stockAdjustment): StockAdjustment
    {
        return $stockAdjustment->load('fromOutlet', 'toOutlet', 'creator', 'stocks.product');
    }

    /**
     * Writes the stock rows that make the adjustment real.
     *
     * TRANSFER writes a matching pair per item so the grand total the website
     * shows never moves - only which branch holds the goods changes. ADD and
     * REMOVE write a single row, which is the point: they exist to correct a
     * branch count that reality disagrees with.
     *
     * @throws Exception
     */
    public function store(StockAdjustmentRequest $request): StockAdjustment
    {
        try {
            DB::transaction(function () use ($request) {
                $type = (int) $request->type;

                $this->stockAdjustment = StockAdjustment::create([
                    'type'           => $type,
                    'from_outlet_id' => in_array($type, [StockAdjustmentType::ADD, StockAdjustmentType::RECALCULATE]) ? null : ($request->from_outlet_id ?: null),
                    'to_outlet_id'   => $type === StockAdjustmentType::REMOVE ? null : ($request->to_outlet_id ?: null),
                    'date'           => date('Y-m-d H:i:s', strtotime($request->date)),
                    'reference_no'   => $request->reference_no,
                    'note'           => $request->note ?: '',
                    // A stock correction is only auditable if it names who
                    // made it, so stamp the admin who submitted the form.
                    'creator_type'   => Auth::check() ? get_class(Auth::user()) : null,
                    'creator_id'     => Auth::id(),
                ]);

                foreach (json_decode($request->products, true) as $product) {
                    $quantity = abs((int) $product['quantity']);

                    if ($type === StockAdjustmentType::RECALCULATE) {
                        $this->recalculate($product, $this->stockAdjustment->to_outlet_id, $quantity);
                        continue;
                    }

                    if ($type !== StockAdjustmentType::ADD) {
                        $this->writeStockRow($product, $this->stockAdjustment->from_outlet_id, -$quantity);
                    }

                    if ($type !== StockAdjustmentType::REMOVE) {
                        $this->writeStockRow($product, $this->stockAdjustment->to_outlet_id, $quantity);
                    }
                }

                // A transfer cannot take more than the source branch holds.
                $guard = app(StockGuard::class);
                $guard->settle($guard->changesOf($this->stockAdjustment->stocks()->get()));
            });

            return $this->stockAdjustment;
        } catch (Exception $exception) {
            DB::rollBack();
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * Adds stock to one product at several branches in a single save - what
     * the edit dialog on the stock screen submits. What is typed is added to
     * what the branch holds; stock is never reduced by hand.
     *
     * Each branch that got stock becomes its own ADD adjustment, so the
     * history reads "Add → Gulshan" per branch. Branches given 0 produce no
     * record at all.
     *
     * The item's SKU and variation label are resolved here rather than trusted
     * from the form, so a tampered payload cannot write a stock row that claims
     * to be a different product.
     *
     * @throws Exception
     */
    public function updateItemStock(StockItemUpdateRequest $request): void
    {
        try {
            DB::transaction(function () use ($request) {
                $line = $this->itemLine($request->product_id, (int) $request->get('variation_id', 0));

                foreach (json_decode($request->stocks, true) as $entry) {
                    $outletId = blank($entry['outlet_id'] ?? null) || (int) $entry['outlet_id'] === 0
                        ? null
                        : (int) $entry['outlet_id'];

                    $add = (int) $entry['add'];
                    if ($add <= 0) {
                        continue;
                    }

                    $this->stockAdjustment = StockAdjustment::create([
                        'type'         => StockAdjustmentType::ADD,
                        'to_outlet_id' => $outletId,
                        'date'         => now(),
                        'note'         => trans('all.label.stock_edit'),
                        'creator_type' => Auth::check() ? get_class(Auth::user()) : null,
                        'creator_id'   => Auth::id(),
                    ]);

                    $this->writeStockRow($line, $outletId, $add);
                }
            });
        } catch (Exception $exception) {
            DB::rollBack();
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * Force total correction (owner, 2026-10-21): the number counted on the
     * shelf becomes the branch's stock, whatever was on record - lower too.
     *
     * The one way stock goes down by hand, so it needs the branch cash PIN.
     * The PIN is checked before anything is written, outside the transaction:
     * a wrong try has to stay in the failure log that the lockout counts.
     *
     * Each branch whose figure actually changes becomes its own Recalculate
     * adjustment, noting the figure before and after and who made it, so the
     * history explains where the difference went. Branches left out, and
     * branches whose count already matches, are not touched.
     *
     * @throws CashException wrong PIN (422) or locked out (429)
     * @throws Exception
     */
    public function forceTotal(StockForceTotalRequest $request): void
    {
        app(CashPinService::class)->verify($request->integer('outlet_id'), $request->pin, 'stock_force_total');

        try {
            DB::transaction(function () use ($request) {
                $line    = $this->itemLine($request->product_id, (int) $request->get('variation_id', 0));
                $written = collect();

                foreach (json_decode($request->totals, true) as $entry) {
                    $outletId = (int) ($entry['outlet_id'] ?? 0) ?: null;
                    $target   = (int) $entry['total'];
                    // Read under lock, so a sale landing at the same moment
                    // cannot leave the branch on neither figure.
                    $before   = $this->currentQuantity($line, $outletId);

                    if ($target === $before) {
                        continue;
                    }

                    $this->stockAdjustment = StockAdjustment::create([
                        'type'         => StockAdjustmentType::RECALCULATE,
                        'to_outlet_id' => $outletId,
                        'date'         => now(),
                        'note'         => trans('all.label.stock_force_total') . ': ' . $before . ' → ' . $target,
                        'creator_type' => Auth::check() ? get_class(Auth::user()) : null,
                        'creator_id'   => Auth::id(),
                    ]);

                    $this->writeStockRow($line, $outletId, $target - $before);
                    $written = $written->merge($this->stockAdjustment->stocks()->get());
                }

                // Every target is 0 or more, so this never refuses a corrected
                // branch; it still sends the "one left" alert like any movement.
                $guard = app(StockGuard::class);
                $guard->settle($guard->changesOf($written));
            });
        } catch (Exception $exception) {
            DB::rollBack();
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * The item a stock row is written for. SKU and variation label are
     * resolved here rather than trusted from the form, so a tampered payload
     * cannot write a stock row that claims to be a different product.
     */
    private function itemLine($productId, int $variationId): array
    {
        $product   = Product::findOrFail($productId);
        $variation = $variationId > 0
            ? ProductVariation::where('product_id', $product->id)->findOrFail($variationId)
            : null;

        return [
            'product_id'      => $product->id,
            'variation_id'    => $variation?->id ?? 0,
            'sku'             => $variation?->sku ?? $product->sku,
            'variation_names' => $variation ? app(ProductVariationService::class)->ancestorsToString($variation) : null,
        ];
    }

    /**
     * Deleting the adjustment deletes its stock rows, which reverses it -
     * the same way deleting a purchase reverses the goods it brought in.
     *
     * Refused when that would take stock away by hand: undoing an add (or a
     * recalculate that raised a count) lowers the shop's stock, which only a
     * sale may do. Undoing a transfer moves the goods back, so it stays -
     * as long as the branch they went to still holds them.
     *
     * @throws Exception
     */
    public function destroy(StockAdjustment $stockAdjustment): void
    {
        $rows    = $stockAdjustment->stocks()->get();
        $lowered = $rows->groupBy(fn(Stock $row) => $row->item_type . '|' . $row->item_id)
            ->contains(fn($itemRows) => $itemRows->sum('quantity') > 0);
        if ($lowered) {
            throw new Exception(trans('all.message.stock_adjustment_cannot_lower'), 422);
        }

        try {
            DB::transaction(function () use ($stockAdjustment, $rows) {
                $stockAdjustment->stocks()->delete();
                $stockAdjustment->delete();

                $guard = app(StockGuard::class);
                $guard->settle($guard->changesOf($rows, -1));
            });
        } catch (Exception $exception) {
            DB::rollBack();
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * Makes the branch hold exactly $target of this item.
     *
     * The ledger is append-only - nothing rewrites or deletes the rows a
     * purchase or a sale left behind - so setting an absolute number means
     * writing the difference between what is on record and what was typed.
     * The sum then lands on $target. A difference of zero writes nothing,
     * which keeps a re-submitted count from littering the ledger.
     *
     * The current figure is read inside the same transaction as the write, so
     * two counts submitted at once cannot both compute from the same starting
     * number and leave the branch on the wrong total.
     */
    private function recalculate(array $product, $outletId, int $target): void
    {
        $difference = $target - $this->currentQuantity($product, $outletId);

        if ($difference === 0) {
            return;
        }

        $this->writeStockRow($product, $outletId, $difference);
    }

    /**
     * What the branch holds for this item right now.
     *
     * Read under lockForUpdate inside the caller's transaction: two counts
     * submitted at once must not both compute their difference from the same
     * starting number and leave the branch on neither figure.
     */
    private function currentQuantity(array $product, $outletId): int
    {
        $isVariation = !blank($product['variation_id'] ?? null) && (int) $product['variation_id'] > 0;

        return (int) Stock::where('status', Status::ACTIVE)
            ->where('item_type', $isVariation ? ProductVariation::class : Product::class)
            ->where('item_id', $isVariation ? $product['variation_id'] : $product['product_id'])
            ->when(
                blank($outletId),
                fn($query) => $query->whereNull('outlet_id'),
                fn($query) => $query->where('outlet_id', $outletId)
            )
            ->lockForUpdate()
            ->sum('quantity');
    }

    private function writeStockRow(array $product, $outletId, int $quantity): void
    {
        $isVariation = !blank($product['variation_id'] ?? null) && (int) $product['variation_id'] > 0;

        Stock::create([
            'product_id'      => $product['product_id'],
            'outlet_id'       => $outletId,
            'model_type'      => StockAdjustment::class,
            'model_id'        => $this->stockAdjustment->id,
            'item_type'       => $isVariation ? ProductVariation::class : Product::class,
            'item_id'         => $isVariation ? $product['variation_id'] : $product['product_id'],
            'variation_names' => $product['variation_names'] ?? null,
            'sku'             => $product['sku'] ?? null,
            'quantity'        => $quantity,
            // An adjustment moves goods, not money. The money columns stay at
            // zero so it never shows up in a sales or purchase total.
            'price'           => 0,
            'discount'        => 0,
            'tax'             => 0,
            'subtotal'        => 0,
            'total'           => 0,
            'status'          => Status::ACTIVE,
        ]);
    }
}
