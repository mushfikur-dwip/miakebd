<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Libraries\AppLibrary;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The dashboard's "average per day" divided by the gap between the two dates
 * rather than the number of days in the range: 300 taka sold over the 1st
 * and 2nd showed 300 a day, not 150, and a single day was special-cased.
 */
class DashboardAveragePerDayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        Permission::findOrCreate('dashboard', 'sanctum');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $owner = User::create([
            'name' => 'Owner', 'username' => 'owner', 'email' => 'owner@example.com', 'password' => bcrypt('secret123'),
            'status' => Status::ACTIVE,
        ]);
        $owner->assignRole(EnumRole::ADMIN);
        $owner->givePermissionTo('dashboard');
        Sanctum::actingAs($owner);

        $customer = User::create([
            'name' => 'Rima', 'username' => 'rima', 'email' => 'rima@example.com', 'password' => bcrypt('secret123'),
            'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $customer->assignRole(EnumRole::CUSTOMER);

        foreach (['2026-10-01 10:00:00' => 100, '2026-10-02 10:00:00' => 200] as $when => $total) {
            Order::create([
                'user_id' => $customer->id, 'order_type' => OrderType::DELIVERY, 'subtotal' => $total, 'total' => $total,
                'discount' => 0, 'tax' => 0, 'shipping_charge' => 0, 'status' => OrderStatus::DELIVERED,
                'payment_status' => PaymentStatus::PAID, 'source' => 5, 'payment_method' => 1, 'active' => Ask::YES,
                'order_datetime' => $when,
            ]);
        }
    }

    private function summary(string $from, string $to): array
    {
        return $this->getJson('/api/admin/dashboard/sales-summary?first_date=' . $from . '&last_date=' . $to)
            ->assertOk()->json('data');
    }

    public function test_two_days_of_sales_average_over_two_days(): void
    {
        $summary = $this->summary('2026-10-01', '2026-10-02');

        $this->assertSame(AppLibrary::currencyAmountFormat(300), $summary['total_sales']);
        $this->assertSame(AppLibrary::currencyAmountFormat(150), $summary['avg_per_day']);
        $this->assertEquals([100, 200], $summary['per_day_sales']);
    }

    public function test_a_single_day_averages_to_its_own_total(): void
    {
        $summary = $this->summary('2026-10-02', '2026-10-02');

        $this->assertSame(AppLibrary::currencyAmountFormat(200), $summary['avg_per_day']);
    }

    public function test_a_week_with_sales_on_two_days_averages_over_seven(): void
    {
        $summary = $this->summary('2026-10-01', '2026-10-07');

        $this->assertSame(AppLibrary::currencyAmountFormat(300 / 7), $summary['avg_per_day']);
    }
}
