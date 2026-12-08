<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\SearchLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The admin Customer Searches API (Task 10): only staff carrying the
 * `products` permission may read or delete a search_logs row; the list
 * sorts most-searched-first and the `guessed` filter hides exact matches.
 */
class SearchLogAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;
    private User $staffWithoutPermission;
    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::findOrCreate($name, 'sanctum');
        }
        Permission::findOrCreate('products', 'sanctum');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->customer = $this->makeUser(EnumRole::CUSTOMER);
        $this->staffWithoutPermission = $this->makeUser(EnumRole::MANAGER);

        $this->manager = $this->makeUser(EnumRole::MANAGER);
        $this->manager->givePermissionTo('products');
    }

    private function makeUser(int $role): User
    {
        $slug = 'user' . random_int(1, 999999);

        $user = User::create([
            'name'         => $slug,
            'username'     => $slug,
            'email'        => $slug . '@example.com',
            'password'     => bcrypt('secret123'),
            'phone'        => '017' . random_int(10000000, 99999999),
            'country_code' => '+880',
            'is_guest'     => Ask::NO,
            'status'       => Status::ACTIVE,
        ]);
        $user->assignRole($role);

        return $user;
    }

    public function test_only_staff_with_the_products_permission_may_read_or_delete(): void
    {
        Sanctum::actingAs($this->customer);
        $this->getJson('/api/admin/search-log')->assertStatus(403);
    }

    public function test_staff_without_the_permission_are_refused(): void
    {
        Sanctum::actingAs($this->staffWithoutPermission);
        $this->getJson('/api/admin/search-log')->assertStatus(403);
    }

    public function test_the_list_is_most_searched_first_and_the_guessed_filter_hides_exact_matches(): void
    {
        SearchLog::create(['term' => 'sampu', 'normalized' => 'sampu', 'searches' => 5, 'results' => 1, 'match' => 'loose', 'last_searched_at' => now()]);
        SearchLog::create(['term' => 'xqzw', 'normalized' => 'xqzw', 'searches' => 2, 'results' => 0, 'match' => 'none', 'last_searched_at' => now()]);
        SearchLog::create(['term' => 'dove', 'normalized' => 'dove', 'searches' => 9, 'results' => 3, 'match' => 'exact', 'last_searched_at' => now()]);
        Sanctum::actingAs($this->manager);

        $this->assertSame(['dove', 'sampu', 'xqzw'], array_column($this->getJson('/api/admin/search-log?paginate=1&per_page=10')->assertOk()->json('data'), 'term'));
        $this->assertSame(['sampu', 'xqzw'], array_column($this->getJson('/api/admin/search-log?paginate=1&per_page=10&guessed=1')->assertOk()->json('data'), 'term'));
    }

    public function test_a_row_can_be_deleted(): void
    {
        $row = SearchLog::create(['term' => 'sampu', 'normalized' => 'sampu', 'match' => 'loose', 'last_searched_at' => now()]);
        Sanctum::actingAs($this->manager);

        $this->deleteJson('/api/admin/search-log/' . $row->id)->assertOk();
        $this->assertSame(0, SearchLog::count());
    }
}
