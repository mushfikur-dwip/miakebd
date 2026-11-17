<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Repairs the price the storefront sorts and filters by.
 *
 * "Price low to high", "Price high to low" and the price slider all read
 * products.variation_price. For a product without variations that must be its
 * selling price, but only the "add product" form ever wrote it: editing a
 * price left the old one behind and the Excel import left 0. On 2026-11-16
 * the live "Price low to high" list opened 160, 750, 750, 1400...
 *
 * The Product model keeps the two in step from this release on; this brings
 * the rows that are already wrong into line. A product with variations is
 * sorted by its lowest variation and is left exactly as it is. Safe to run
 * twice: the second run finds nothing to change.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('products')
            ->whereColumn('variation_price', '!=', 'selling_price')
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('product_variations')
                    ->whereColumn('product_variations.product_id', 'products.id');
            })
            ->update(['variation_price' => DB::raw('selling_price')]);
    }

    public function down(): void
    {
        // Nothing to put back: the values this replaced were the wrong ones.
    }
};
