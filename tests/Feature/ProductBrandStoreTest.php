<?php

namespace Tests\Feature;

use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\ProductBrand;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The product form has a "+ Add brand" box that saves a brand without leaving
 * the page. That form is shown to anyone with products_create - but the brand
 * endpoint it posts to only answered to the Settings permission, so every
 * product staff member saw "User does not have the right permissions" under
 * the box and could not add a brand at all. These pin who may add a brand
 * (Settings, or product-add staff) and who still may not (cashiers; and
 * editing or deleting stays with Settings).
 */
class ProductBrandStoreTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/admin/setting/product-brand';

    protected function setUp(): void
    {
        parent::setUp();

        // assignRole() resolves roles by id, and App\Enums\Role fixes the ids.
        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        foreach (['settings', 'products', 'products_create', 'products_edit', 'pos'] as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** A staff account holding exactly the given permissions, and nothing else. */
    private function staff(array $permissions, int $role = EnumRole::MANAGER): User
    {
        $slug = 'staff' . random_int(1, 999999);

        $user = User::create([
            'name'         => $slug,
            'username'     => $slug,
            'email'        => $slug . '@example.com',
            'password'     => bcrypt('secret123'),
            'phone'        => '017' . random_int(10000000, 99999999),
            'country_code' => '+880',
            'status'       => Status::ACTIVE,
        ]);
        $user->assignRole($role);
        $user->givePermissionTo($permissions);

        return $user;
    }

    /** Exactly what ProductCreateComponent's quick-add box sends. */
    private function quickAddPayload(string $name): array
    {
        return ['name' => $name, 'status' => Status::ACTIVE];
    }

    public function test_product_staff_can_add_a_brand_from_the_product_form(): void
    {
        Sanctum::actingAs($this->staff(['products', 'products_create']));

        $response = $this->postJson(self::URL, $this->quickAddPayload('Beauty of Joseon'));

        $response->assertCreated()
            ->assertJsonPath('data.name', 'Beauty of Joseon')
            ->assertJsonPath('data.slug', 'beauty-of-joseon')
            ->assertJsonPath('data.status', Status::ACTIVE);

        $this->assertDatabaseHas('product_brands', ['name' => 'Beauty of Joseon', 'slug' => 'beauty-of-joseon']);
    }

    public function test_the_settings_page_form_still_saves_a_brand(): void
    {
        Sanctum::actingAs($this->staff(['settings']));

        // ProductBrandCreateComponent sends every field, the optional ones as "".
        $response = $this->postJson(self::URL, [
            'name'            => 'Anua',
            'status'          => Status::ACTIVE,
            'description'     => 'Korean skincare',
            'seo_title'       => '',
            'seo_description' => '',
            'seo_content'     => '',
        ]);

        $response->assertCreated()->assertJsonPath('data.slug', 'anua');
        $this->assertDatabaseHas('product_brands', ['name' => 'Anua', 'description' => 'Korean skincare', 'seo_title' => null]);
    }

    public function test_a_duplicate_name_comes_back_on_the_name_field(): void
    {
        ProductBrand::create(['name' => 'CeraVe', 'slug' => 'cerave', 'status' => Status::ACTIVE]);
        Sanctum::actingAs($this->staff(['products', 'products_create']));

        // The quick-add box shows errors.name under the input - keep it there.
        $this->postJson(self::URL, $this->quickAddPayload('CeraVe'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);
    }

    public function test_a_cashier_cannot_add_a_brand(): void
    {
        // POS may list brands (its filter), not create them.
        Sanctum::actingAs($this->staff(['pos'], EnumRole::POS_OPERATOR));

        $this->getJson(self::URL)->assertOk();
        $this->postJson(self::URL, $this->quickAddPayload('Sneaky Brand'))->assertForbidden();

        $this->assertDatabaseMissing('product_brands', ['name' => 'Sneaky Brand']);
    }

    public function test_product_staff_still_cannot_edit_or_delete_brands(): void
    {
        $brand = ProductBrand::create(['name' => 'CeraVe', 'slug' => 'cerave', 'status' => Status::ACTIVE]);
        Sanctum::actingAs($this->staff(['products', 'products_create', 'products_edit']));

        $this->postJson(self::URL . '/' . $brand->id, $this->quickAddPayload('Renamed'))->assertForbidden();
        $this->deleteJson(self::URL . '/' . $brand->id)->assertForbidden();

        $this->assertDatabaseHas('product_brands', ['id' => $brand->id, 'name' => 'CeraVe']);
    }
}
