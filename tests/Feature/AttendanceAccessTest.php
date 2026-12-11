<?php

namespace Tests\Feature;

use App\Enums\MenuType;
use App\Enums\Role as EnumRole;
use App\Models\Menu;
use App\Services\Attendance\AttendanceService;
use App\Services\MenuService;
use App\Services\SettingService;
use App\Support\AttendanceRules;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use ReflectionMethod;
use RuntimeException;

/**
 * Who may open Attendance at all, how the permission and the sidebar row reach
 * an install that already exists, and the one command that puts a forgotten
 * admin PIN back.
 *
 * Nothing of this feature may reach a customer: the public settings response
 * carries no attendance rule.
 */
class AttendanceAccessTest extends AttendanceTestCase
{
    private function runMigration(): void
    {
        (require database_path('migrations/2026_11_10_000003_add_attendance_permission_and_menu.php'))->up();
    }

    /**
     * A small menus table with explicit ids - see CustomerSearchesMenuTest for
     * why the real seeder cannot be used here (it relies on auto-increment ids
     * matching array position, which a migration writing to the table breaks).
     */
    private function seedMenus(): void
    {
        Menu::query()->delete();

        $rows = [
            ['id' => 1, 'name' => 'Users', 'language' => 'users', 'url' => '#', 'parent' => 0, 'priority' => 100],
            ['id' => 2, 'name' => 'Administrators', 'language' => 'administrators', 'url' => 'administrators', 'parent' => 1, 'priority' => 100],
            ['id' => 3, 'name' => 'Customers', 'language' => 'customers', 'url' => 'customers', 'parent' => 1, 'priority' => 100],
            ['id' => 4, 'name' => 'Customer Follow-up', 'language' => 'customer_follow_up', 'url' => 'customer-follow-up', 'parent' => 1, 'priority' => 102],
            ['id' => 5, 'name' => 'Employees', 'language' => 'employees', 'url' => 'employees', 'parent' => 1, 'priority' => 100],
        ];

        foreach ($rows as $row) {
            DB::table('menus')->insert($row + [
                'icon' => 'lab lab-line-users', 'type' => MenuType::BACKEND, 'status' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function test_guests_customers_and_staff_without_the_permission_are_refused(): void
    {
        $this->getJson('/api/admin/attendance/board')->assertStatus(401);

        $this->signIn($this->user('Shopper', EnumRole::CUSTOMER, [], false));
        $this->getJson('/api/admin/attendance/board')->assertStatus(403);

        $this->signIn($this->user('New cashier', EnumRole::POS_OPERATOR, [], false));
        $this->getJson('/api/admin/attendance/board')->assertStatus(403);
        $this->adminPost('admin/open')->assertStatus(403);
    }

    public function test_an_unexpected_error_is_not_spelled_out_to_the_page(): void
    {
        // A database error's own message carries the statement and its values,
        // and on this page a value can be a PIN's hash. The controller answers
        // attendance refusals itself and leaves everything else to the
        // application's handler, which logs it and keeps the details back.
        config(['app.debug' => false]);
        Exceptions::fake();
        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);

        $statement = 'insert into attendance_pins (pin_hash) values (?)';

        // One mock for both requests: the route keeps its controller, and the
        // controller keeps the service it was built with.
        $this->mock(AttendanceService::class, fn($mock) => $mock->shouldReceive('board')->andThrowExceptions([
            new QueryException('sqlite', $statement, ['$2y$12$not-for-the-page'], new RuntimeException('disk full')),
            new RuntimeException('could not read ' . $statement),
        ]));

        $response = $this->getJson('/api/admin/attendance/board')->assertStatus(422);
        $this->assertStringNotContainsString('pin_hash', $response->getContent());
        $this->assertStringNotContainsString('not-for-the-page', $response->getContent());

        $response = $this->getJson('/api/admin/attendance/board')->assertStatus(500);
        $this->assertStringNotContainsString('pin_hash', $response->getContent());

        // Kept back from the page, but not swallowed: both reach the log.
        Exceptions::assertReported(QueryException::class);
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_the_migration_grants_every_role_but_customer(): void
    {
        $this->seedMenus();

        $this->runMigration();

        $permissionId = DB::table('permissions')->where('name', 'attendance')->value('id');
        $this->assertNotNull($permissionId);

        foreach ([EnumRole::ADMIN, EnumRole::MANAGER, EnumRole::POS_OPERATOR, EnumRole::STUFF] as $roleId) {
            $this->assertTrue(
                DB::table('role_has_permissions')->where('permission_id', $permissionId)->where('role_id', $roleId)->exists(),
                'role ' . $roleId . ' should hold the attendance permission'
            );
        }

        $this->assertFalse(
            DB::table('role_has_permissions')->where('permission_id', $permissionId)->where('role_id', EnumRole::CUSTOMER)->exists()
        );
    }

    public function test_the_menu_row_sits_directly_below_employees(): void
    {
        $this->seedMenus();

        $this->runMigration();

        // The sidebar's own ordering, not a copy of its rule.
        $ordered = (new ReflectionMethod(MenuService::class, 'orderedMenus'))->invoke(app(MenuService::class));
        $urls    = array_column($ordered, 'url');
        $at      = array_search('employees', $urls, true);

        $this->assertNotFalse($at);
        $this->assertSame('attendance', $urls[$at + 1] ?? null);

        $row = DB::table('menus')->where('url', 'attendance')->first();
        $this->assertSame((int) DB::table('menus')->where('url', 'employees')->value('parent'), (int) $row->parent);
        $this->assertSame('attendance', $row->language);
        $this->assertSame('lab lab-line-calendar', $row->icon);
    }

    public function test_running_the_migration_twice_adds_nothing(): void
    {
        $this->seedMenus();

        $this->runMigration();
        $permissions = DB::table('permissions')->count();
        $grants      = DB::table('role_has_permissions')->count();

        $this->runMigration();

        $this->assertSame($permissions, DB::table('permissions')->count());
        $this->assertSame($grants, DB::table('role_has_permissions')->count());
        $this->assertSame(1, DB::table('menus')->where('url', 'attendance')->count());
    }

    public function test_nothing_is_added_to_an_unseeded_database(): void
    {
        // A fresh install before the seeders have ever run: the seeders own
        // permissions and menus there, and inserting here first is what breaks
        // `migrate:fresh --seed` on permissions.name.
        DB::table('model_has_permissions')->delete();
        DB::table('role_has_permissions')->delete();
        DB::table('permissions')->delete();
        Menu::query()->delete();

        $this->runMigration();

        $this->assertSame(0, DB::table('permissions')->count());
        $this->assertSame(0, DB::table('menus')->count());
    }

    /**
     * GET /api/frontend/setting is built from SettingService::list(), so that
     * array is what is asserted here: rendering the resource itself would need
     * some forty seeded keys and three ThemeSetting rows, and the Site and
     * Company seeders must never run in a test (they rewrite the real .env).
     */
    public function test_public_settings_carry_no_attendance_rules(): void
    {
        AttendanceRules::save([
            'off_days' => [1], 'opens_at' => '06:00', 'last_time' => '10:15',
            'max_tries' => 2, 'lock_minutes' => 15, 'devices_only' => true,
        ]);

        // The rules really are saved, so the check below means something.
        $this->assertTrue(AttendanceRules::load()->devicesOnly);

        $public = app(SettingService::class)->list();

        foreach (['last_time', 'opens_at', 'off_days', 'devices_only', 'lock_minutes', 'max_tries'] as $key) {
            $this->assertArrayNotHasKey($key, $public);
        }
        foreach (array_keys($public) as $key) {
            $this->assertStringNotContainsString('attendance', (string) $key);
        }
    }

    public function test_the_reset_command_restores_the_default_pin(): void
    {
        $this->at('2026-11-10 09:00:00');
        $this->signIn($this->owner);

        $this->pins()->changeAdminPin('246810');
        $this->adminPost('admin/open')->assertStatus(422)->assertJsonPath('reason', 'admin_wrong_pin');

        $this->artisan('attendance:reset-admin-pin')->assertSuccessful();

        $this->assertTrue($this->pins()->usingDefaultAdminPin());
        $this->assertDatabaseHas('attendance_events', ['action' => 'admin_pin_reset']);
        $this->adminPost('admin/open')->assertOk()->assertJsonPath('data.default_pin', true);
    }
}
