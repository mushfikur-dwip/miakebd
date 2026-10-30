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
 * A token idle past its limit (App\Support\TokenIdle) is refused and deleted
 * by every authenticated route - but /refresh-token never asked, so an old
 * token copied off a lost phone could be swapped for a brand-new live one.
 */
class RefreshTokenIdleTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->customer = User::create([
            'name' => 'Rima', 'username' => 'rima', 'email' => 'rima@example.com', 'password' => bcrypt('secret123'),
            'phone' => '1711111111', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $this->customer->assignRole(EnumRole::CUSTOMER);
    }

    private function tokenIdleFor(int $days): string
    {
        $plain = $this->customer->createToken('auth_token')->plainTextToken;
        PersonalAccessToken::findToken($plain)->forceFill(['last_used_at' => now()->subDays($days)])->save();

        return $plain;
    }

    public function test_an_idle_expired_token_cannot_be_refreshed_and_is_deleted(): void
    {
        $old = $this->tokenIdleFor(91);

        $this->postJson('/api/refresh-token', ['token' => $old])->assertStatus(422);

        $this->assertNull(PersonalAccessToken::findToken($old));
        $this->assertSame(0, $this->customer->tokens()->count());
    }

    public function test_a_token_used_last_month_still_refreshes(): void
    {
        $old = $this->tokenIdleFor(30);

        $new = $this->postJson('/api/refresh-token', ['token' => $old])->assertCreated()->json('token');

        $this->assertNotNull(PersonalAccessToken::findToken($new));
        $this->assertNull(PersonalAccessToken::findToken($old));
    }
}
