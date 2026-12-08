<?php

namespace Tests\Feature;

use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The admin sidebar and the pages a staff member may open used to reach the
 * browser only in the sign-in answer, and were kept from then on. When the
 * owner gave a role the stock permission, everyone already signed in with
 * that role kept the old menu - no Stock page, even after a reload - until
 * they signed out and in again. /api/profile/access hands the browser the
 * current menu and permissions, built the same way sign-in builds them; the
 * admin screens fetch it on every page load.
 */
class StaffAccessRefreshTest extends TestCase
{
    use RefreshDatabase;

    private Role $staffRole;
    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.api_key' => 'test-key']);

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        foreach (['dashboard' => 'Dashboard', 'stock' => 'Stock', 'pos' => 'POS'] as $name => $title) {
            Permission::create(['name' => $name, 'guard_name' => 'sanctum', 'url' => $name, 'title' => $title]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // The sidebar rows these permissions guard, as MenuTableSeeder writes
        // them. A few migrations add rows of their own; this test wants only these.
        $now = now();
        DB::table('menus')->delete();
        DB::table('menus')->insert([
            ['id' => 1, 'name' => 'Dashboard', 'language' => 'dashboard', 'url' => 'dashboard', 'icon' => 'lab', 'status' => 1, 'parent' => 0, 'type' => 1, 'priority' => 100, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'name' => 'Product & Stock', 'language' => 'product_and_stock', 'url' => '#', 'icon' => 'lab', 'status' => 1, 'parent' => 0, 'type' => 1, 'priority' => 100, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 3, 'name' => 'Stock', 'language' => 'stock', 'url' => 'stock', 'icon' => 'lab', 'status' => 1, 'parent' => 2, 'type' => 1, 'priority' => 100, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 4, 'name' => 'POS', 'language' => 'pos', 'url' => 'pos', 'icon' => 'lab', 'status' => 1, 'parent' => 0, 'type' => 1, 'priority' => 100, 'created_at' => $now, 'updated_at' => $now],
        ]);

        $this->staffRole = Role::findById(EnumRole::STUFF, 'sanctum');
        $this->staffRole->syncPermissions(['dashboard']);

        $this->staff = User::create([
            'name' => 'Storeman', 'username' => 'storeman', 'email' => 'storeman@example.com',
            'password' => bcrypt('secret123'), 'status' => Status::ACTIVE,
        ]);
        $this->staff->assignRole(EnumRole::STUFF);
    }

    private function access(): \Illuminate\Testing\TestResponse
    {
        // The test app keeps a guard's resolved user (and its roles) between requests.
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->staff->fresh());

        return $this->withHeaders(['x-api-key' => 'test-key'])->getJson('/api/profile/access')->assertOk();
    }

    /** Every sidebar row's url, children included. */
    private function menuUrls(\Illuminate\Testing\TestResponse $response): array
    {
        return collect($response->json('menu'))
            ->flatMap(fn($menu) => array_merge([$menu['url']], array_column($menu['children'] ?? [], 'url')))
            ->all();
    }

    private function allowed(\Illuminate\Testing\TestResponse $response, string $url): bool
    {
        return (bool) collect($response->json('permission'))->firstWhere('url', $url)['access'];
    }

    public function test_a_permission_given_after_sign_in_shows_up_without_signing_in_again(): void
    {
        $before = $this->access();
        $this->assertNotContains('stock', $this->menuUrls($before));
        $this->assertFalse($this->allowed($before, 'stock'));

        // The owner ticks Stock for the role on the Role & Permissions page.
        $this->staffRole->syncPermissions(['dashboard', 'stock']);

        $after = $this->access();
        $this->assertContains('stock', $this->menuUrls($after));
        $this->assertTrue($this->allowed($after, 'stock'));
        $this->assertFalse($this->allowed($after, 'pos'));
    }

    public function test_a_permission_taken_away_disappears_the_same_way(): void
    {
        $this->staffRole->syncPermissions(['dashboard', 'stock']);
        $this->assertContains('stock', $this->menuUrls($this->access()));

        $this->staffRole->syncPermissions(['dashboard']);

        $after = $this->access();
        $this->assertNotContains('stock', $this->menuUrls($after));
        $this->assertFalse($this->allowed($after, 'stock'));
    }

    /** Same keys the sign-in answer carries, so the browser stores both alike. */
    public function test_the_answer_has_the_sign_in_shape(): void
    {
        $this->access()->assertJsonStructure(['menu', 'permission', 'defaultPermission', 'defaultMenu']);
    }

    public function test_it_needs_a_signed_in_user(): void
    {
        $this->withHeaders(['x-api-key' => 'test-key'])->getJson('/api/profile/access')->assertUnauthorized();
    }
}
