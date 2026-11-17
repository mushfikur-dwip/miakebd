<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OtpType;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Events\SendEmailCode;
use App\Events\SendSmsCode;
use App\Models\User;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The guest claim turns a guest checkout row into a real account: it writes
 * the password the caller chose and hands back a token. It resolved the
 * target from the phone number alone, with no role filter, so a staff number
 * that also had a guest order (or just an account on that number) could be
 * claimed: the administrator's password was rewritten, the staff second step
 * was never reached, and the account quietly gained the Customer role, which
 * is what the menu and the token's idle window are judged by.
 */
class GuestClaimStaffTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '1712345678';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.api_key'                 => 'test-key',
            'services.meta_pixel.token'   => null,
            'services.tiktok_pixel.token' => null,
        ]);
        Http::fake();
        Event::fake([SendSmsCode::class, SendEmailCode::class]);

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Settings::group('otp')->set(['otp_type' => OtpType::SMS, 'otp_digit_limit' => 4, 'otp_expire_time' => 10]);
    }

    private function account(int $role, int $guest = Ask::NO): User
    {
        $user = User::create([
            'name' => 'Rakib', 'username' => 'rakib' . uniqid(), 'phone' => self::PHONE, 'country_code' => '+880',
            'is_guest' => $guest, 'status' => Status::ACTIVE, 'password' => bcrypt('secret123'),
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function code(string $token = '4821'): void
    {
        DB::table('otps')->insert(['phone' => self::PHONE, 'code' => '+880', 'token' => $token, 'created_at' => now()]);
    }

    private function claim(): \Illuminate\Testing\TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->withHeaders(['x-api-key' => 'test-key'])
            ->postJson('/api/auth/guest/claim', [
                'phone' => self::PHONE, 'country_code' => '+880', 'token' => '4821', 'password' => 'attacker123',
            ]);
    }

    public function test_a_claim_on_an_administrators_number_is_refused(): void
    {
        $admin = $this->account(EnumRole::ADMIN);
        $this->code();

        $this->claim()->assertStatus(403)->assertJsonPath('message', trans('all.message.permission_denied'));

        $admin->refresh();
        $this->assertTrue(Hash::check('secret123', $admin->password));
        $this->assertFalse($admin->hasRole(EnumRole::CUSTOMER));
        $this->assertSame([EnumRole::ADMIN], $admin->roles->pluck('id')->map(fn($id) => (int) $id)->all());
    }

    /** A guest order left on a staff number must not open the staff account either. */
    public function test_a_guest_row_on_a_staff_number_does_not_open_the_staff_account(): void
    {
        $manager = $this->account(EnumRole::MANAGER);
        $guest   = User::create([
            'name' => 'Rakib', 'username' => 'guest' . uniqid(), 'phone' => self::PHONE, 'country_code' => '+880',
            'is_guest' => Ask::YES, 'status' => Status::ACTIVE, 'password' => bcrypt('x'),
        ]);
        $this->code();

        $this->claim()->assertStatus(403);

        $this->assertTrue(Hash::check('secret123', $manager->fresh()->password));
        $this->assertSame(Ask::YES, (int) $guest->fresh()->is_guest);
    }

    /** An account carrying a permission directly, with no staff role, is staff too. */
    public function test_an_account_with_a_direct_permission_is_refused(): void
    {
        Permission::findOrCreate('customers', 'sanctum');
        $shopper = $this->account(EnumRole::CUSTOMER);
        $shopper->givePermissionTo('customers');
        $this->code();

        $this->claim()->assertStatus(403);

        $this->assertTrue(Hash::check('secret123', $shopper->fresh()->password));
    }

    /** The shopper's own claim is untouched. */
    public function test_a_plain_customers_claim_still_works(): void
    {
        $customer = $this->account(EnumRole::CUSTOMER);
        $this->code();

        $this->claim()->assertCreated()->assertJsonStructure(['token']);

        $this->assertTrue(Hash::check('attacker123', $customer->fresh()->password));
    }
}
