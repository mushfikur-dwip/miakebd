<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * A token nobody has used for a while stops working (App\Support\TokenIdle):
 * fourteen days for staff, ninety for customers. Anyone actually using the
 * site is never signed out by it.
 */
class TokenIdleExpiryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function user(int $role, string $slug): User
    {
        $user = User::create([
            'name' => $slug, 'username' => $slug, 'email' => $slug . '@example.com', 'password' => bcrypt('secret123'),
            'phone' => '17' . random_int(10000000, 99999999), 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function tokenUsed(User $user, string $name, int $daysAgo): string
    {
        $plain = $user->createToken($name)->plainTextToken;
        PersonalAccessToken::findToken($plain)->forceFill(['last_used_at' => now()->subDays($daysAgo)])->save();

        return $plain;
    }

    private function balance(string $token): \Illuminate\Testing\TestResponse
    {
        // The test app keeps a guard's resolved user between requests.
        $this->app['auth']->forgetGuards();

        return $this->getJson('/api/frontend/wallet/balance', ['Authorization' => 'Bearer ' . $token]);
    }

    public function test_a_staff_token_idle_for_fifteen_days_is_refused_and_deleted(): void
    {
        $token = $this->tokenUsed($this->user(EnumRole::ADMIN, 'owner'), 'staff_token', 15);

        $this->balance($token)->assertUnauthorized();
        $this->assertNull(PersonalAccessToken::findToken($token));
    }

    public function test_a_staff_token_used_last_week_still_works_and_is_stamped(): void
    {
        $token = $this->tokenUsed($this->user(EnumRole::ADMIN, 'owner'), 'staff_token', 7);

        $this->balance($token)->assertOk();
        $this->assertTrue(PersonalAccessToken::findToken($token)->last_used_at->gt(now()->subMinute()));
    }

    public function test_a_customer_token_lasts_ninety_days_of_not_shopping(): void
    {
        $customer = $this->user(EnumRole::CUSTOMER, 'rima');

        $this->balance($this->tokenUsed($customer, 'auth_token', 60))->assertOk();
        $this->balance($this->tokenUsed($customer, 'auth_token', 91))->assertUnauthorized();
    }

    /** Staff tokens minted before this release are all named auth_token. */
    public function test_an_older_staff_token_is_judged_by_the_roles(): void
    {
        $token = $this->tokenUsed($this->user(EnumRole::MANAGER, 'manager'), 'auth_token', 15);

        $this->balance($token)->assertUnauthorized();
    }

    public function test_a_limit_of_zero_turns_it_off(): void
    {
        config(['sanctum.idle.staff' => 0]);
        $token = $this->tokenUsed($this->user(EnumRole::ADMIN, 'owner'), 'staff_token', 400);

        $this->balance($token)->assertOk();
    }
}
