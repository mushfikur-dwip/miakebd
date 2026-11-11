<?php

namespace App\Support;

use App\Enums\OrderType;
use App\Enums\Status;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Stock;
use Dipokhalder\Settings\Facades\Settings;

/**
 * Which branch packs the website's delivery orders (2026-11-10).
 *
 * Chosen on the Stock page. When a website delivery order's stock becomes
 * final - cash on delivery confirmed, an online payment completed, the wallet
 * charged - its lines come off this branch instead of the whole-shop pool, so
 * the branch's count, its till and the Stock page stay right.
 *
 * The website still sells what the whole shop holds: a short packing branch
 * goes below zero and the line is billed beyond stock until a transfer is
 * recorded (owner, 2026-11-10: "take it from RAMC anyway"). See
 * StockGuard::settle()'s $shopWide.
 *
 * Back office only: the order itself names no branch (who can see it does not
 * change), and the customer never sees which branch packed their parcel.
 */
final class OnlinePacking
{
    public const GROUP = 'stock_setup';
    public const KEY   = 'online_packing_outlet_id';

    /** The active branch that packs website delivery orders; null = the whole-shop pool, as before. */
    public function branchId(): ?int
    {
        try {
            // One handle, one get: a second read off the same group handle
            // comes back null.
            $value = Settings::group(self::GROUP)->get(self::KEY);
        } catch (\Throwable) {
            return null;
        }

        $id = (int) $value;
        if ($id <= 0) {
            return null;
        }

        // A branch closed since it was chosen packs nothing.
        return Outlet::whereKey($id)->where('status', Status::ACTIVE)->exists() ? $id : null;
    }

    /** null clears it: website orders go back to the whole-shop pool. */
    public function set(?int $outletId): void
    {
        Settings::group(self::GROUP)->set([self::KEY => $outletId ? (string) $outletId : '']);
    }

    /**
     * Puts a website delivery order's provisional lines on the packing branch,
     * just before they start counting. Pick-up orders already carry their
     * branch, a till sale and an order staff typed in name theirs, and with no
     * packing branch chosen the lines stay on the pool.
     *
     * @return int|null the branch the lines were put on
     */
    public function assign(Order $order): ?int
    {
        if ((int) $order->order_type !== OrderType::DELIVERY || $order->isTillOrder() || $order->isManual()) {
            return null;
        }

        $branch = $this->branchId();
        if (!$branch) {
            return null;
        }

        Stock::where('model_type', Order::class)
            ->where('model_id', $order->id)
            ->where('status', Status::INACTIVE)
            ->whereNull('outlet_id')
            ->update(['outlet_id' => $branch]);

        return $branch;
    }
}
