<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\CashPin;
use App\Models\User;
use App\Services\CashPinService;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * `php artisan security:audit` - the checks the release cannot do for the
 * owner: default passwords and PINs, debug mode, cookie flags.
 */
class SecurityAuditCommandTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // The environment side of the audit, as a well-set production box.
        config([
            'app.debug'            => false,
            'app.env'              => 'production',
            'app.url'              => 'https://suglow.com',
            'session.secure'       => true,
            'debugbar.enabled'     => false,
            'cors.allowed_origins' => ['https://suglow.com'],
        ]);
        Settings::group('site')->set(['site_default_sms_gateway' => 1]);

        $this->owner = User::create([
            'name' => 'Owner', 'username' => 'owner', 'email' => 'owner@example.com', 'password' => bcrypt('123456'),
            'phone' => '1711111111', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $this->owner->assignRole(EnumRole::ADMIN);

        $customer = User::create([
            'name' => 'Rima', 'username' => 'rima', 'email' => 'rima@example.com', 'password' => bcrypt('123456'),
            'phone' => '1722222222', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $customer->assignRole(EnumRole::CUSTOMER);
    }

    public function test_a_staff_account_on_the_install_password_fails_the_audit(): void
    {
        $this->artisan('security:audit')
            ->expectsOutputToContain('owner@example.com')
            ->assertExitCode(1);
    }

    public function test_a_customer_on_a_weak_password_is_not_the_shops_problem(): void
    {
        $this->owner->update(['password' => Hash::make('Str0ng-pass!')]);
        CashPin::create(['outlet_id' => CashPinService::METHOD_PIN_ROW, 'pin_hash' => Hash::make('987654'), 'updated_by' => $this->owner->id]);

        $this->artisan('security:audit')
            ->doesntExpectOutputToContain('rima@example.com')
            ->expectsOutputToContain('0 FAIL')
            ->assertExitCode(0);
    }

    public function test_the_install_pins_and_debug_mode_fail_the_audit(): void
    {
        $this->owner->update(['password' => Hash::make('Str0ng-pass!')]);
        config(['app.debug' => true]);

        $this->artisan('security:audit')
            ->expectsOutputToContain('Debug is ON')
            ->expectsOutputToContain('Still the install PIN')
            ->assertExitCode(1);
    }
}
