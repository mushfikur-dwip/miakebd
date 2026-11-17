<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The profile screen writes the account's email straight onto the row. The
 * old stamp on email_verified_at stayed, so a new address nobody has ever
 * proved read as verified - and a forgot-password by email went to it.
 */
class ProfileIdentityTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.api_key' => 'test-key']);

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->customer = User::create([
            'name' => 'Rima', 'username' => 'rima', 'email' => 'rima@example.com', 'password' => bcrypt('secret123'),
            'phone' => '1722222222', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
            'email_verified_at' => now(),
        ]);
        $this->customer->assignRole(EnumRole::CUSTOMER);

        Sanctum::actingAs($this->customer);
    }

    private function save(array $overrides): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/profile', $overrides + [
            'name'         => 'Rima',
            'email'        => $this->customer->email,
            'phone'        => $this->customer->phone,
            'country_code' => '+880',
        ], ['x-api-key' => 'test-key']);
    }

    public function test_a_new_email_is_no_longer_a_verified_one(): void
    {
        $this->save(['email' => 'someone-else@example.com'])->assertOk();

        $customer = $this->customer->fresh();
        $this->assertSame('someone-else@example.com', $customer->email);
        $this->assertNull($customer->email_verified_at);
    }

    /** Saving the screen without touching the address must not unstamp it. */
    public function test_saving_the_same_email_keeps_the_stamp(): void
    {
        $this->save(['name' => 'Rima Akter'])->assertOk();

        $customer = $this->customer->fresh();
        $this->assertSame('Rima Akter', $customer->name);
        $this->assertNotNull($customer->email_verified_at);
    }
}
