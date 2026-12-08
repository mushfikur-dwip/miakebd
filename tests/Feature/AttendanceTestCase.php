<?php

namespace Tests\Feature;

use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\AttendancePin;
use App\Models\Outlet;
use App\Models\User;
use App\Services\Attendance\AttendanceAdminService;
use App\Services\Attendance\AttendanceDayService;
use App\Services\Attendance\AttendanceDeviceService;
use App\Services\Attendance\AttendanceEventLog;
use App\Services\Attendance\AttendancePinService;
use App\Services\Attendance\AttendanceService;
use App\Services\Attendance\AttendanceSheetService;
use App\Support\AttendanceException;
use Carbon\Carbon;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The shop fixture every attendance test works from: the owner's account, two
 * Stuff employees with PINs (Rima 4321, Sumi 8765, both tracked from Tuesday
 * 2026-11-10) and the helpers that drive the Dhaka clock.
 *
 * Abstract on purpose - phpunit.xml collects only *Test.php, so this file is
 * never run as a test case of its own.
 */
abstract class AttendanceTestCase extends TestCase
{
    use RefreshDatabase;

    protected const ADMIN_PIN = '51920';

    protected User $owner;
    protected User $rima;
    protected User $sumi;

    private int $sequence = 0;
    private string $defaultTimezone = 'UTC';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.api_key' => 'test-key']);
        $this->defaultTimezone = date_default_timezone_get();

        // assignRole() resolves roles by id, and App\Enums\Role fixes the ids,
        // so the order here is the order of that enum.
        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::findOrCreate($name, 'sanctum');
        }
        foreach (['attendance', 'employees', 'dashboard', 'pos'] as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->owner = $this->user('Owner', EnumRole::ADMIN);
        $this->rima  = $this->user('Rima', EnumRole::STUFF);
        $this->sumi  = $this->user('Sumi', EnumRole::STUFF);

        $this->givePin($this->rima, '4321', '2026-11-10');
        $this->givePin($this->sumi, '8765', '2026-11-10');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        date_default_timezone_set($this->defaultTimezone);

        parent::tearDown();
    }

    // ------------------------------------------------------------ the clock

    /** Fixes "now" at a Dhaka wall-clock moment. */
    protected function at(string $dhakaTime): void
    {
        Carbon::setTestNow(Carbon::parse($dhakaTime, 'Asia/Dhaka'));
    }

    // ------------------------------------------------------------ the shop

    protected function outlet(string $name): Outlet
    {
        return Outlet::create([
            'name'     => $name,
            'email'    => str($name)->slug()->value() . '@example.test',
            'phone'    => '01700000000',
            'city'     => 'Dhaka',
            'state'    => 'Dhaka',
            'zip_code' => '1212',
            'address'  => $name . ', Dhaka',
            'status'   => Status::ACTIVE,
        ]);
    }

    /**
     * @param Outlet[] $branches the assignment; none = every branch
     * @param bool     $permitted holds the `attendance` permission
     */
    protected function user(string $name, int $role, array $branches = [], bool $permitted = true): User
    {
        $n    = ++$this->sequence;
        $user = User::create([
            'name'         => $name,
            'username'     => 'user' . $n,
            'email'        => 'user' . $n . '@example.test',
            'password'     => bcrypt('secret123'),
            'status'       => Status::ACTIVE,
            'country_code' => '+880',
            'phone'        => '17' . str_pad((string) $n, 8, '0', STR_PAD_LEFT),
        ]);
        $user->assignRole($role);
        if ($permitted) {
            $user->givePermissionTo('attendance');
        }
        $user->outlets()->sync(collect($branches)->pluck('id')->all());

        return $user;
    }

    protected function signIn(User $user): User
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);

        return $user;
    }

    protected function givePin(User $employee, string $pin, ?string $trackedFrom = null): void
    {
        AttendancePin::updateOrCreate(
            ['user_id' => $employee->id],
            ['pin_hash' => Hash::make($pin), 'tracked_from' => $trackedFrom, 'set_by' => null]
        );
    }

    // ------------------------------------------------------------ requests

    /**
     * One admin request. A null $pin leaves the key out altogether, which is
     * how the "no PIN at all" refusal is exercised.
     */
    protected function adminPost(string $path, array $body = [], ?string $pin = self::ADMIN_PIN)
    {
        if ($pin !== null) {
            $body['pin'] = $pin;
        }

        return $this->postJson('/api/admin/attendance/' . $path, $body);
    }

    // ------------------------------------------------------------ services

    protected function pins(): AttendancePinService
    {
        return app(AttendancePinService::class);
    }

    protected function days(): AttendanceDayService
    {
        return app(AttendanceDayService::class);
    }

    protected function events(): AttendanceEventLog
    {
        return app(AttendanceEventLog::class);
    }

    protected function devices(): AttendanceDeviceService
    {
        return app(AttendanceDeviceService::class);
    }

    protected function attendance(): AttendanceService
    {
        return app(AttendanceService::class);
    }

    protected function adminService(): AttendanceAdminService
    {
        return app(AttendanceAdminService::class);
    }

    protected function sheets(): AttendanceSheetService
    {
        return app(AttendanceSheetService::class);
    }

    /**
     * [reason, status, data] of the AttendanceException $work threw, or null
     * when it threw nothing. Anything else is left to fail the test.
     */
    protected function refusal(Closure $work): ?array
    {
        try {
            $work();
        } catch (AttendanceException $exception) {
            return [$exception->reason(), $exception->status(), $exception->data()];
        }

        return null;
    }
}
