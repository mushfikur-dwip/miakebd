<?php

namespace App\Services;

use App\Models\ProductReview;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class GuestMergeService
{
    /**
     * Tables whose rows follow the customer when guest records are absorbed
     * into a real account. Everything here is order-scoped or address-book
     * data a guest checkout can actually create.
     *
     * Deliberately absent:
     *   wallets       user_id carries a unique index, so moving a row would
     *                 collide with the target's own wallet.
     *   transactions  rows carry balance_before/balance_after; re-pointing them
     *                 would rewrite a real customer's wallet ledger. The order
     *                 payment is still reachable through transactions.order_id.
     *   wishlists, push_notifications, default_access
     *                 unreachable for a guest — those flows sit behind account
     *                 routes.
     */
    private const USER_OWNED_TABLES = [
        'orders',
        'order_addresses',
        'order_outlet_addresses',
        'order_coupons',
        'addresses',
        'return_orders',
        'return_and_refunds',
        'return_and_refund_products',
        // Reachable for a guest through the no-login /rate link
        // (App\Support\ReviewLink), so a review they left before claiming
        // their account must move with them like everything else here.
        'product_reviews',
    ];

    /**
     * Re-points every guest-owned row at $target. The guest rows themselves are
     * left in place — other tables may reference them and an empty user row is
     * harmless.
     *
     * Transaction management is the caller's, so a merge and the account
     * upgrade that follows it commit or roll back together.
     */
    public function merge(User $target, Collection $guests): int
    {
        $guestIds = $guests->pluck('id')
            ->map(fn($id) => (int) $id)
            ->reject(fn($id) => $id === (int) $target->id)
            ->values()
            ->all();

        if (empty($guestIds)) {
            return 0;
        }

        // Two reviews of the same product - the target's own vs. a guest's,
        // or two guests' against each other - would otherwise both survive
        // the bulk move below: product_reviews carries no unique index to
        // stop it, so the product's rating would double-count. At most one
        // review per product for the target comes out the other side.
        if (Schema::hasTable('product_reviews')) {
            $this->dropDuplicateGuestReviews($target, $guestIds);
        }

        $movedOrders = 0;

        foreach (self::USER_OWNED_TABLES as $table) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            $affected = DB::table($table)->whereIn('user_id', $guestIds)->update(['user_id' => $target->id]);

            if ($table === 'orders') {
                $movedOrders = $affected;
            }
        }

        // Cashback is credited to users.balance by OrderObserver, not to the
        // wallets table — so moving the orders alone strands the money on the
        // abandoned guest row. The customer would see the order history but not
        // the balance it earned.
        $strandedBalance = (float) DB::table('users')->whereIn('id', $guestIds)->sum('balance');

        if ($strandedBalance > 0) {
            DB::table('users')->where('id', $target->id)->increment('balance', $strandedBalance);
            DB::table('users')->whereIn('id', $guestIds)->update(['balance' => 0]);
        }

        // The leftover guest rows keep the same phone number, which collides
        // with every uniqueness check the customer's own profile later runs
        // against. They are emptied rather than deleted — other tables may
        // still reference them, and the rows carry no value once merged.
        DB::table('users')->whereIn('id', $guestIds)->update([
            'phone' => null,
            'country_code' => null,
        ]);

        return $movedOrders;
    }

    /**
     * Only guest rows (user_id in $guestIds) are deletion candidates; the
     * target's own reviews are never touched. Per product: if the target has
     * a review of it, every guest review of it is deleted; otherwise the
     * newest guest review (highest id) is kept and the other guest reviews
     * of it are deleted. Deletions are model deletes, so each deleted
     * review's photos (media rows and files) go too.
     */
    private function dropDuplicateGuestReviews(User $target, array $guestIds): void
    {
        $reviews = ProductReview::whereIn('user_id', array_merge([$target->id], $guestIds))->get();

        if ($reviews->isEmpty()) {
            return;
        }

        $reviews->groupBy('product_id')->each(function (Collection $group) use ($target, $guestIds) {
            $guestReviews = $group->filter(
                fn(ProductReview $review) => in_array((int) $review->user_id, $guestIds, true)
            );

            if ($guestReviews->isEmpty()) {
                return;
            }

            $targetAlreadyHasOne = $group->contains(
                fn(ProductReview $review) => (int) $review->user_id === (int) $target->id
            );

            // The target's review wins outright when it has one - every
            // guest review of this product is a duplicate. Otherwise the
            // newest guest review (highest id) is kept.
            $keeper = $targetAlreadyHasOne ? null : $guestReviews->sortByDesc('id')->first();

            $guestReviews->reject(fn(ProductReview $review) => $keeper && $review->is($keeper))
                ->each(fn(ProductReview $review) => $review->delete());
        });
    }
}
