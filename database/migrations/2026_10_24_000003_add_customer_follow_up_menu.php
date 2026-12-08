<?php

use App\Enums\MenuType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sits above Customer Message, inside the same Customers section as that
 * migration (2026_09_17_000004_create_sms_campaigns_table.php:61-80), which
 * this copies the guard from.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The column is `parent` and it holds the parent menu's id (see
        // AppLibrary). No parent row means an unseeded database - nothing
        // to anchor this menu under, so do nothing.
        $parent = DB::table('menus')->where('url', 'customers')->value('parent');

        if ($parent && !DB::table('menus')->where('url', 'customer-follow-up')->exists()) {
            DB::table('menus')->insert([
                'name'       => 'Customer Follow-up',
                'language'   => 'customer_follow_up',
                'url'        => 'customer-follow-up',
                'icon'       => 'lab lab-line-cunstomers',
                'parent'     => $parent,
                'type'       => MenuType::BACKEND,
                // Above Customer Message's 101, so it floats to the top of
                // the section.
                'priority'   => 102,
                'status'     => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('menus')->where('url', 'customer-follow-up')->delete();
    }
};
