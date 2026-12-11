<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Switching a customer off, or giving them a new password from the Customers
 * page, has to end the sessions that are already open: Sanctum tokens here
 * never expire by themselves (ninety days of idling for a customer), so the
 * abusive shopper staff just deactivated kept ordering from the tab that was
 * already signed in. The administrator and employee pages have revoked at the
 * same two moments for a while; the Customers page did not.
 */
class CustomerRevocationTest extends TestCase
{
    use RefreshDatabase;

    private User $clerk;
    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        foreach (['customers', 'customers_edit'] as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->clerk    = $this->user('clerk', EnumRole::STUFF);
        $this->customer = $this->user('rima', EnumRole::CUSTOMER);
        $this->clerk->givePermissionTo(['customers', 'customers_edit']);
    }

    private function user(string $slug, int $role): User
    {
        $user = User::create([
            'name' => $slug, 'username' => $slug, 'email' => $slug . '@example.com', 'password' => bcrypt('secret123'),
            'phone' => '17' . random_int(10000000, 99999999), 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function balance(string $token): \Illuminate\Testing\TestResponse
    {
        // The test app keeps a guard's resolved user between requests.
        $this->app['auth']->forgetGuards();

        return $this->getJson('/api/frontend/wallet/balance', ['Authorization' => 'Bearer ' . $token]);
    }

    private function edit(array $overrides): \Illuminate\Testing\TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson(
            '/api/admin/customer/' . $this->customer->id,
            $overrides + [
                'name'         => $this->customer->name,
                'email'        => $this->customer->email,
                'phone'        => $this->customer->phone,
                'country_code' => '+880',
                'status'       => Status::ACTIVE,
            ],
            ['Authorization' => 'Bearer ' . $this->clerk->createToken('staff_token')->plainTextToken]
        );
    }

    public function test_switching_a_customer_off_revokes_the_token_already_in_their_browser(): void
    {
        $token = $this->customer->createToken('auth_token')->plainTextToken;
        $this->balance($token)->assertOk();

        $this->edit(['status' => Status::INACTIVE])->assertOk();

        $this->assertNull(PersonalAccessToken::findToken($token));
        $this->balance($token)->assertUnauthorized();
    }

    public function test_a_new_password_from_the_customers_page_revokes_the_old_sessions(): void
    {
        $token = $this->customer->createToken('auth_token')->plainTextToken;
        $this->balance($token)->assertOk();

        $this->edit(['password' => 'brand-new-1', 'password_confirmation' => 'brand-new-1'])->assertOk();

        $this->assertNull(PersonalAccessToken::findToken($token));
    }

    public function test_the_change_password_endpoint_revokes_the_old_sessions(): void
    {
        $token = $this->customer->createToken('auth_token')->plainTextToken;
        $this->balance($token)->assertOk();

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/admin/customer/change-password/' . $this->customer->id, [
            'password' => 'brand-new-1', 'password_confirmation' => 'brand-new-1',
        ], ['Authorization' => 'Bearer ' . $this->clerk->createToken('staff_token')->plainTextToken])->assertOk();

        $this->assertNull(PersonalAccessToken::findToken($token));
    }

    /** A name correction is not a reason to sign the customer out mid-checkout. */
    public function test_renaming_an_active_customer_leaves_their_session_alone(): void
    {
        $token = $this->customer->createToken('auth_token')->plainTextToken;

        $this->edit(['name' => 'Rima Akter'])->assertOk();

        $this->assertNotNull(PersonalAccessToken::findToken($token));
        $this->balance($token)->assertOk();
    }
}
