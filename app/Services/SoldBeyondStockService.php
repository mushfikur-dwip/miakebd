<?php

namespace App\Services;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Stock;
use App\Support\BranchAccess;
use Illuminate\Database\Eloquent\Builder;

/**
 * Sold beyond stock (2026-10-31): what was sold past recorded stock, read from
 * the marks StockGuard writes on a sale's own stock rows (stocks.beyond_stock).
 *
 * Only sales that still stand count: cancelled and rejected orders - a
 * reversed till sale is kept as cancelled - are left out. Branch-limited staff
 * see their branches and the website's orders, as on the order lists.
 *
 * Filters: from_date and to_date (inclusive, on the order date), outlet_id
 * (empty for every place, 0 for the website, else one branch).
 */
class SoldBeyondStockService
{
    /** Per item: units sold beyond stock and how many orders, most first. */
    public function items(array $filters): array
    {
        $rows = $this->marked($filters)
            ->selectRaw('stocks.product_id, stocks.item_type, stocks.item_id, MAX(stocks.variation_names) as variation_names, '
                . 'MAX(stocks.sku) as sku, SUM(stocks.beyond_stock) as units, COUNT(DISTINCT stocks.model_id) as orders')
            ->groupBy('stocks.product_id', 'stocks.item_type', 'stocks.item_id')
            ->orderByDesc('units')
            ->orderBy('stocks.product_id')
            ->get();

        $products = Product::withTrashed()->whereIn('id', $rows->pluck('product_id')->unique())
            ->get(['id', 'name', 'can_purchasable'])->keyBy('id');

        return $rows->map(fn($row) => [
            'product_id'      => (int) $row->product_id,
            'item_type'       => $row->item_type,
            'item_id'         => (int) $row->item_id,
            'product_name'    => $products[$row->product_id]->name ?? '',
            // An uncounted product (stock never entered) is sold beyond stock
            // on almost every sale; the page tags it so it can be told apart.
            'counted'         => (int) ($products[$row->product_id]->can_purchasable ?? Ask::YES) !== Ask::NO,
            'variation_names' => $row->variation_names,
            'sku'             => $row->sku,
            'units'           => (int) $row->units,
            'orders'          => (int) $row->orders,
        ])->values()->all();
    }

    /** One item's orders that sold it beyond stock, newest first. */
    public function orders(array $filters): array
    {
        $rows = $this->marked($filters)
            ->where('stocks.item_type', (string) ($filters['item_type'] ?? ''))
            ->where('stocks.item_id', (int) ($filters['item_id'] ?? 0))
            ->selectRaw('orders.id as order_id, orders.order_serial_no, orders.order_datetime, orders.outlet_id, '
                . 'orders.order_type, SUM(stocks.beyond_stock) as units')
            ->groupBy('orders.id', 'orders.order_serial_no', 'orders.order_datetime', 'orders.outlet_id', 'orders.order_type')
            ->orderByDesc('orders.order_datetime')
            ->get();

        $branches = Outlet::whereIn('id', $rows->pluck('outlet_id')->filter()->unique())->pluck('name', 'id');

        return $rows->map(fn($row) => [
            'order_id'        => (int) $row->order_id,
            'order_serial_no' => $row->order_serial_no,
            'order_datetime'  => (string) $row->order_datetime,
            'branch_name'     => $row->outlet_id ? ($branches[$row->outlet_id] ?? null) : null,
            'source'          => (int) $row->order_type === OrderType::POS ? 'pos' : 'online',
            'units'           => (int) $row->units,
        ])->values()->all();
    }

    /** Marked sale rows of orders that still stand, inside the filters and the viewer's branches. */
    private function marked(array $filters): Builder
    {
        $from   = !blank($filters['from_date'] ?? null) ? date('Y-m-d', strtotime($filters['from_date'])) : null;
        $to     = !blank($filters['to_date'] ?? null) ? date('Y-m-d', strtotime($filters['to_date'])) : null;
        $outlet = $filters['outlet_id'] ?? null;

        $query = Stock::query()
            ->join('orders', 'orders.id', '=', 'stocks.model_id')
            ->where('stocks.model_type', Order::class)
            ->where('stocks.beyond_stock', '>', 0)
            ->whereNotIn('orders.status', [OrderStatus::CANCELED, OrderStatus::REJECTED])
            ->when($from, fn($query) => $query->whereDate('orders.order_datetime', '>=', $from))
            ->when($to, fn($query) => $query->whereDate('orders.order_datetime', '<=', $to))
            ->when(!blank($outlet), fn($query) => (int) $outlet === 0
                ? $query->whereNull('orders.outlet_id')
                : $query->where('orders.outlet_id', (int) $outlet));

        return BranchAccess::current()->scopeOrNull($query, 'orders.outlet_id');
    }
}
