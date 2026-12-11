<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\Campaign;
use App\Models\Product;
use App\Models\ProductSection;
use App\Models\Promotion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * A write may not sit behind its module's READ permission.
 *
 * Eight endpoints did: a role set up as read-only for a module could rewrite
 * every product's storefront SEO text, add or delete product videos, edit or
 * delete shoppers' delivery addresses, and add or remove the products of a
 * campaign, a promotion or a homepage section. AdminAccessTest's coverage test
 * only asks that SOME permission is named, so none of them failed it.
 *
 * One case per module: the *_show holder is refused, and the holder of the
 * write permission still gets through. A new write that hides behind a read
 * permission fails here.
 */
class AdminWritePermissionTest extends TestCase
{
    use RefreshDatabase;

    private const READ_ONLY = [
        'products_show', 'administrators_show', 'customers_show', 'employees_show',
        'campaigns_show', 'promotions_show', 'product-sections_show',
    ];

    private const WRITE = [
        'products_edit', 'products_create', 'administrators_edit', 'customers_edit',
        'employees_edit', 'campaigns_edit', 'promotions_edit', 'product-sections_edit',
    ];

    private const ADDRESS = [
        'label' => 'Home', 'full_name' => 'Rima', 'country_code' => '+880',
        'phone' => '1711111111', 'address' => 'Rangpur', 'country' => 'Bangladesh',
    ];

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // assignRole() looks roles up by id, and App\Enums\Role fixes the ids.
        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        foreach (array_merge(self::READ_ONLY, self::WRITE) as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        Role::findById(EnumRole::STUFF, 'sanctum')->syncPermissions(self::READ_ONLY);
        Role::findById(EnumRole::MANAGER, 'sanctum')->syncPermissions(array_merge(self::READ_ONLY, self::WRITE));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function user(int $role): User
    {
        $n = ++$this->sequence;

        $user = User::create([
            'name'         => 'user' . $n,
            'username'     => 'user' . $n,
            'email'        => 'user' . $n . '@example.test',
            'password'     => bcrypt('secret123'),
            'phone'        => '17' . str_pad((string) $n, 8, '0', STR_PAD_LEFT),
            'country_code' => '+880',
            'is_guest'     => Ask::NO,
            'status'       => Status::ACTIVE,
        ]);
        $user->assignRole($role);

        return $user;
    }

    /** A module viewer: every *_show, no write permission at all. */
    private function viewer(): User
    {
        $user = $this->user(EnumRole::STUFF);
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);

        return $user;
    }

    /** A manager: the same reads plus the write permissions. */
    private function writer(): User
    {
        $user = $this->user(EnumRole::MANAGER);
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);

        return $user;
    }

    private function product(): Product
    {
        return Product::create([
            'name' => 'Serum', 'slug' => 'serum', 'sku' => 'SERUM1', 'status' => Status::ACTIVE,
            'can_purchasable' => Ask::YES, 'buying_price' => 100, 'selling_price' => 500,
            'variation_price' => 500,
        ]);
    }

    // ------------------------------------------------ refused for a viewer

    public function test_a_products_viewer_cannot_rewrite_the_storefront_seo_text(): void
    {
        $product = $this->product();
        $this->viewer();

        $this->postJson('/api/admin/product/seo/' . $product->id . '/update', ['meta_title' => 'Buy mine'])
            ->assertForbidden();
    }

    public function test_a_products_viewer_cannot_add_a_product_video(): void
    {
        $product = $this->product();
        $this->viewer();

        $this->postJson('/api/admin/product/video/' . $product->id, ['title' => 'x', 'url' => 'https://y.tv/1'])
            ->assertForbidden();
    }

    public function test_a_customers_viewer_cannot_add_a_shoppers_address(): void
    {
        $customer = $this->user(EnumRole::CUSTOMER);
        $this->viewer();

        $this->postJson('/api/admin/customer/address/' . $customer->id, self::ADDRESS)->assertForbidden();
    }

    public function test_an_employees_viewer_cannot_add_a_colleagues_address(): void
    {
        $employee = $this->user(EnumRole::STUFF);
        $this->viewer();

        $this->postJson('/api/admin/employee/address/' . $employee->id, self::ADDRESS)->assertForbidden();
    }

    public function test_an_administrators_viewer_cannot_add_an_admins_address(): void
    {
        $administrator = $this->user(EnumRole::ADMIN);
        $this->viewer();

        $this->postJson('/api/admin/administrator/address/' . $administrator->id, self::ADDRESS)->assertForbidden();
    }

    public function test_a_campaigns_viewer_cannot_put_a_product_in_a_campaign(): void
    {
        $product  = $this->product();
        $campaign = Campaign::create([
            'name' => 'Eid', 'slug' => 'eid', 'status' => Status::ACTIVE,
            'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth(),
        ]);
        $this->viewer();

        $this->postJson('/api/admin/campaign/product/' . $campaign->id, ['product_id' => $product->id])
            ->assertForbidden();
    }

    public function test_a_promotions_viewer_cannot_put_a_product_in_a_promotion(): void
    {
        $product   = $this->product();
        $promotion = Promotion::create(['name' => 'Top', 'slug' => 'top', 'status' => Status::ACTIVE]);
        $this->viewer();

        $this->postJson('/api/admin/promotion/product/' . $promotion->id, ['product_id' => $product->id])
            ->assertForbidden();
    }

    public function test_a_sections_viewer_cannot_put_a_product_on_the_homepage(): void
    {
        $product = $this->product();
        $section = ProductSection::create(['name' => 'New in', 'slug' => 'new-in', 'status' => Status::ACTIVE]);
        $this->viewer();

        $this->postJson('/api/admin/product-section/product/' . $section->id, ['product_id' => $product->id])
            ->assertForbidden();
    }

    // ------------------------------------------ still allowed for a writer

    public function test_the_write_permission_still_reaches_the_seo_text(): void
    {
        $product = $this->product();
        $this->writer();

        $status = $this->postJson('/api/admin/product/seo/' . $product->id . '/update', ['meta_title' => 'Serum'])
            ->status();

        $this->assertNotSame(403, $status);
    }

    public function test_the_write_permission_still_reaches_a_shoppers_address(): void
    {
        $customer = $this->user(EnumRole::CUSTOMER);
        $this->writer();

        $status = $this->postJson('/api/admin/customer/address/' . $customer->id, self::ADDRESS)->status();

        $this->assertNotSame(403, $status);
    }

    // ------------------------------------------------- the whole table

    /**
     * The live calls above exercise one write per module (all of them store()).
     * This is the rest of the table: every method whose permission was moved
     * off the module's read key, read straight from the controller's
     * middleware() map, so putting one back - or adding the read key next to
     * the write one - fails here too.
     */
    public function test_every_remapped_write_keeps_its_own_permission(): void
    {
        $table = [
            [\App\Http\Controllers\Admin\ProductSeoController::class, 'index', 'products_show'],
            [\App\Http\Controllers\Admin\ProductSeoController::class, 'update', 'products_edit'],
            [\App\Http\Controllers\Admin\ProductVideoController::class, 'index', 'products_show'],
            [\App\Http\Controllers\Admin\ProductVideoController::class, 'store', 'products_create'],
            [\App\Http\Controllers\Admin\ProductVideoController::class, 'update', 'products_edit'],
            [\App\Http\Controllers\Admin\ProductVideoController::class, 'destroy', 'products_delete'],
            [\App\Http\Controllers\Admin\CustomerAddressController::class, 'index', 'customers_show'],
            [\App\Http\Controllers\Admin\CustomerAddressController::class, 'store', 'customers_edit'],
            [\App\Http\Controllers\Admin\CustomerAddressController::class, 'update', 'customers_edit'],
            [\App\Http\Controllers\Admin\CustomerAddressController::class, 'destroy', 'customers_delete'],
            [\App\Http\Controllers\Admin\EmployeeAddressController::class, 'store', 'employees_edit'],
            [\App\Http\Controllers\Admin\EmployeeAddressController::class, 'update', 'employees_edit'],
            [\App\Http\Controllers\Admin\EmployeeAddressController::class, 'destroy', 'employees_delete'],
            [\App\Http\Controllers\Admin\AdministratorAddressController::class, 'store', 'administrators_edit'],
            [\App\Http\Controllers\Admin\AdministratorAddressController::class, 'update', 'administrators_edit'],
            [\App\Http\Controllers\Admin\AdministratorAddressController::class, 'destroy', 'administrators_delete'],
            [\App\Http\Controllers\Admin\CampaignProductController::class, 'store', 'campaigns_edit'],
            [\App\Http\Controllers\Admin\CampaignProductController::class, 'update', 'campaigns_edit'],
            [\App\Http\Controllers\Admin\CampaignProductController::class, 'destroy', 'campaigns_edit'],
            [\App\Http\Controllers\Admin\PromotionProductController::class, 'store', 'promotions_edit'],
            [\App\Http\Controllers\Admin\PromotionProductController::class, 'destroy', 'promotions_edit'],
            [\App\Http\Controllers\Admin\ProductSectionProductController::class, 'store', 'product-sections_edit'],
            [\App\Http\Controllers\Admin\ProductSectionProductController::class, 'destroy', 'product-sections_edit'],
            // Setting somebody else's password or photo is a write as well.
            [\App\Http\Controllers\Admin\AdministratorController::class, 'changePassword', 'administrators_edit'],
            [\App\Http\Controllers\Admin\AdministratorController::class, 'changeImage', 'administrators_edit'],
            [\App\Http\Controllers\Admin\EmployeeController::class, 'changePassword', 'employees_edit'],
            [\App\Http\Controllers\Admin\EmployeeController::class, 'changeImage', 'employees_edit'],
        ];

        foreach ($table as [$controller, $method, $permission]) {
            $this->assertSame(
                [$permission],
                $this->permissionsFor($controller, $method),
                class_basename($controller) . '::' . $method
            );
        }
    }

    /** The permission names the controller's middleware() map puts on one method. */
    private function permissionsFor(string $controller, string $method): array
    {
        $names = [];

        foreach ($controller::middleware() as $entry) {
            $middleware = is_string($entry) ? $entry : $entry->middleware;
            if (!is_string($middleware) || !str_starts_with($middleware, 'permission:')) {
                continue;
            }

            $only   = is_string($entry) ? null : $entry->only;
            $except = is_string($entry) ? null : $entry->except;
            if (($only !== null && !in_array($method, $only, true))
                || ($except !== null && in_array($method, $except, true))) {
                continue;
            }

            $names[] = substr($middleware, strlen('permission:'));
        }

        return $names;
    }

    public function test_the_write_permission_still_reaches_a_campaigns_products(): void
    {
        $product  = $this->product();
        $campaign = Campaign::create([
            'name' => 'Eid', 'slug' => 'eid', 'status' => Status::ACTIVE,
            'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth(),
        ]);
        $this->writer();

        $status = $this->postJson('/api/admin/campaign/product/' . $campaign->id, ['product_id' => $product->id])
            ->status();

        $this->assertNotSame(403, $status);
    }
}
