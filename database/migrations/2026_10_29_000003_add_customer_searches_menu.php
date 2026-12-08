<?php

use App\Enums\MenuType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sits beside Products, inside the same Product & Stock section as that
 * row (database/seeders/MenuTableSeeder.php:41-51), which this copies the
 * guard from - see 2026_10_24_000003_add_customer_follow_up_menu.php, which
 * anchors on `customers` the same way.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The column is `parent` and it holds the parent menu's id (see
        // AppLibrary). No parent row means an unseeded database - nothing
        // to anchor this menu under, so do nothing.
        $parent = DB::table('menus')->where('url', 'products')->value('parent');

        if ($parent && !DB::table('menus')->where('url', 'customer-searches')->exists()) {
            DB::table('menus')->insert([
                'name'       => 'Customer Searches',
                'language'   => 'customer_searches',
                'url'        => 'customer-searches',
                'icon'       => 'lab lab-line-search',
                'parent'     => $parent,
                'type'       => MenuType::BACKEND,
                'priority'   => 99,
                'status'     => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('menus')->where('url', 'customer-searches')->delete();
    }
};
