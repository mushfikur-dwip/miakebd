<?php

use App\Enums\MenuType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The sidebar row for Admin -> AI Helper (2026-12-05): the storefront
 * mascot's switch, name, greeting and counters. Mirrored in MenuTableSeeder
 * so a fresh install matches a migrated one.
 *
 * It needs no permission row of its own: the page and its API are behind
 * the existing `settings` permission.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The column is `parent` and it holds the parent menu's id. No
        // Settings row means an unseeded database: nothing to anchor on.
        $parent = DB::table('menus')->where('url', 'settings')->value('parent');

        if ($parent && !DB::table('menus')->where('url', 'ai-helper')->exists()) {
            DB::table('menus')->insert([
                'name'       => 'AI Helper',
                'language'   => 'ai_helper',
                'url'        => 'ai-helper',
                // Font Awesome: Iconly has no chat or sparkle glyph.
                'icon'       => 'fa-solid fa-wand-magic-sparkles',
                'parent'     => $parent,
                'type'       => MenuType::BACKEND,
                // Under Settings (100) in the same section.
                'priority'   => 99,
                'status'     => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('menus')->where('url', 'ai-helper')->delete();
    }
};
