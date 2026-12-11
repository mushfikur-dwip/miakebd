<?php

namespace Tests\Feature\Adviser;

use App\Enums\MenuType;
use App\Models\Menu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Pins the migration that adds the "AI Helper" sidebar entry (2026-12-05):
 * once, beside Settings, and a no-op on a database whose menus were never
 * seeded - the same guard the Customer Searches migration uses.
 */
class AiHelperMenuTest extends TestCase
{
    use RefreshDatabase;

    /** Explicit ids: see CustomerFollowUpMenuTest::seedMenus for why. */
    private function seedMenus(): void
    {
        Menu::query()->delete();

        foreach ([
            ['id' => 1, 'name' => 'Setup', 'language' => 'setup', 'url' => '#', 'parent' => 0, 'priority' => 100],
            ['id' => 2, 'name' => 'Settings', 'language' => 'settings', 'url' => 'settings', 'parent' => 1, 'priority' => 100],
        ] as $row) {
            DB::table('menus')->insert($row + [
                'icon' => 'lab lab-line-settings', 'type' => MenuType::BACKEND, 'status' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function runMigration(): void
    {
        (require database_path('migrations/2026_12_05_000002_add_ai_helper_menu.php'))->up();
    }

    public function test_the_menu_entry_sits_beside_settings(): void
    {
        $this->seedMenus();

        $this->runMigration();

        $rows = DB::table('menus')->where('url', 'ai-helper')->get();
        $this->assertCount(1, $rows);

        $row = $rows->first();
        $this->assertSame(1, (int) $row->parent);
        $this->assertSame('ai_helper', $row->language);
        $this->assertSame('AI Helper', $row->name);
        $this->assertSame(99, (int) $row->priority);
        $this->assertSame(MenuType::BACKEND, (int) $row->type);
    }

    public function test_running_the_migration_twice_adds_one_row(): void
    {
        $this->seedMenus();

        $this->runMigration();
        $this->runMigration();

        $this->assertSame(1, DB::table('menus')->where('url', 'ai-helper')->count());
    }

    public function test_the_migration_does_nothing_on_an_unseeded_database(): void
    {
        Menu::query()->delete();

        $this->runMigration();

        $this->assertSame(0, DB::table('menus')->count());
    }

    public function test_a_fresh_install_gets_the_same_row_from_the_seeder(): void
    {
        $seeder = file_get_contents(database_path('seeders/MenuTableSeeder.php'));

        $this->assertStringContainsString("'url'        => 'ai-helper'", $seeder);
        $this->assertStringContainsString("'language'   => 'ai_helper'", $seeder);
    }
}
