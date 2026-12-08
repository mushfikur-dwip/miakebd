<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Exports\CustomerExport;
use App\Libraries\AppLibrary;
use App\Models\Order;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The admin Customers page (2026-10-31 audit).
 *
 * Most of the shop's customers have no email: the till saves a name and a
 * phone, and guest checkout writes a new guest row per order on the same
 * phone. The page's edit form used to demand an email and a phone nobody else
 * has, so a POS customer could not be renamed and a real account whose number
 * also sits on old guest rows could not be saved at all. The Excel export
 * carried the ten rows on screen instead of the list, and the wallet answered
 * in hard-coded English without locking the row it changed.
 */
class CustomerAdminPageTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        foreach (['customers', 'customers_create', 'customers_edit', 'customers_show', 'customers_delete'] as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // Staff take ids 1 and 2: destroy() keeps user 2 as the demo account,
        // so no customer under test may land on that id.
        $this->owner = $this->staff('Owner', EnumRole::MANAGER);
        $this->staff('Clerk', EnumRole::STUFF);
        $this->owner->givePermissionTo(['customers', 'customers_create', 'customers_edit', 'customers_show', 'customers_delete']);
        Sanctum::actingAs($this->owner);
    }

    // ------------------------------------------------------------ helpers

    private function staff(string $name, int $role): User
    {
        $n    = ++$this->sequence;
        $user = User::create([
            'name' => $name, 'username' => 'staff' . $n, 'email' => 'staff' . $n . '@example.test',
            'password' => bcrypt('secret123'), 'phone' => '19000000' . sprintf('%02d', $n), 'country_code' => '+880',
            'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $user->assignRole($role);

        return $user;
    }

    /** A customer row: a real account by default; a guest row (till or guest checkout) when asked. */
    private function customer(string $name, string $phone, array $extra = []): User
    {
        $n    = ++$this->sequence;
        $slug = strtolower(preg_replace('/[^a-z]/i', '', $name)) . $n;
        $user = User::create(array_merge([
            'name' => $name, 'username' => $slug, 'email' => $slug . '@example.test',
            'password' => bcrypt('secret123'), 'phone' => $phone, 'country_code' => '+880',
            'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ], $extra));
        $user->assignRole(EnumRole::CUSTOMER);

        return $user;
    }

    /** The edit form as the page sends it: every field, the password left blank. */
    private function profile(User $user, array $overrides = []): array
    {
        return $overrides + [
            'name' => $user->name, 'email' => $user->email ?? '', 'phone' => $user->phone, 'country_code' => '+880',
            'status' => Status::ACTIVE,
        ];
    }

    private function newCustomer(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'New Person', 'email' => 'new.person@example.test', 'phone' => '1715000004', 'country_code' => '+880',
            'password' => 'secret123', 'password_confirmation' => 'secret123', 'status' => Status::ACTIVE,
        ];
    }

    private function paidTillSale(User $customer): Order
    {
        return Order::create([
            'user_id' => $customer->id, 'order_type' => OrderType::POS, 'subtotal' => 500, 'total' => 500, 'discount' => 0,
            'tax' => 0, 'shipping_charge' => 0, 'status' => OrderStatus::DELIVERED, 'payment_status' => PaymentStatus::PAID,
            'active' => Ask::YES, 'payment_method' => 2, 'source' => 10, 'order_datetime' => now(),
        ]);
    }

    // ------------------------------------------------------------- export

    public function test_the_excel_export_carries_the_whole_list_not_the_page_on_screen(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->customer('Buyer' . $i, '1711' . sprintf('%06d', $i));
        }

        Excel::fake();

        // The Excel button sends the search the table is showing: page one of ten.
        $this->get('/api/admin/customer/export?paginate=1&per_page=10&order_column=id&order_type=desc')->assertOk();

        Excel::assertDownloaded('Customer.xlsx', fn (CustomerExport $export) => $export->collection()->count() === 12);
    }

    // -------------------------------------------------------------- edit

    public function test_a_guest_row_can_be_renamed_without_inventing_an_email(): void
    {
        $guest = $this->customer('Walk In Shopper', '1712000001', ['email' => null, 'is_guest' => Ask::YES]);

        $this->postJson('/api/admin/customer/' . $guest->id, $this->profile($guest, ['name' => 'Rahima Begum', 'email' => '']))
            ->assertOk()
            ->assertJsonPath('data.name', 'Rahima Begum');

        $guest->refresh();
        $this->assertNull($guest->email);
        $this->assertSame(Ask::YES, (int) $guest->is_guest, 'editing does not turn a guest row into an account');
    }

    public function test_an_account_can_be_saved_while_guest_rows_share_its_phone(): void
    {
        $rina = $this->customer('Rina', '1713000002');
        // Two guest checkouts on the same number: the same person, two rows.
        $this->customer('Rina Guest', '1713000002', ['email' => null, 'is_guest' => Ask::YES]);
        $this->customer('Rina Guest Again', '1713000002', ['email' => null, 'is_guest' => Ask::YES]);

        $this->postJson('/api/admin/customer/' . $rina->id, $this->profile($rina, ['name' => 'Rina Akter']))
            ->assertOk()
            ->assertJsonPath('data.name', 'Rina Akter');
    }

    public function test_two_accounts_still_cannot_share_a_phone(): void
    {
        $rina = $this->customer('Rina', '1713000002');
        $this->customer('Mita', '1714000003');

        $this->postJson('/api/admin/customer/' . $rina->id, $this->profile($rina, ['phone' => '1714000003']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone']);
    }

    public function test_a_deleted_customers_phone_can_be_given_to_a_new_one(): void
    {
        $old = $this->customer('Old Account', '1715000004');

        $this->deleteJson('/api/admin/customer/' . $old->id)->assertStatus(202);

        $this->postJson('/api/admin/customer', $this->newCustomer(['phone' => '1715000004']))
            ->assertCreated()
            ->assertJsonPath('data.phone', '1715000004');
    }

    // ------------------------------------------------------------ create

    public function test_a_customer_can_be_added_with_a_phone_and_no_email(): void
    {
        $this->postJson('/api/admin/customer', $this->newCustomer(['email' => '', 'phone' => '1716000005', 'name' => 'Phone Only']))
            ->assertCreated()
            ->assertJsonPath('data.phone', '1716000005');

        $user = User::where('phone', '1716000005')->firstOrFail();
        $this->assertNull($user->email);
        $this->assertNotSame('', (string) $user->username, 'a username is still generated, from the name');
        $this->assertTrue($user->hasRole(EnumRole::CUSTOMER));
        $this->assertSame(Ask::NO, (int) $user->is_guest, 'an account the owner creates can sign in by phone');
    }

    public function test_a_customer_needs_an_email_or_a_phone(): void
    {
        $this->postJson('/api/admin/customer', $this->newCustomer(['email' => '', 'phone' => '']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'phone']);
    }

    // -------------------------------------------------------------- list

    public function test_the_list_says_who_is_a_guest_when_they_joined_and_how_to_dial_them(): void
    {
        $account = $this->customer('Account Holder', '01717000006');
        $this->paidTillSale($account);
        $this->customer('Guest Row', '1718000007', ['email' => null, 'is_guest' => Ask::YES]);

        $this->getJson('/api/admin/customer?paginate=1&per_page=10&order_column=id&order_type=asc')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Account Holder')
            ->assertJsonPath('data.0.is_guest', Ask::NO)
            ->assertJsonPath('data.0.joined', AppLibrary::date(now()))
            // The leading zero goes once the country code is in front.
            ->assertJsonPath('data.0.dial', '8801717000006')
            ->assertJsonPath('data.0.purchases', 1)
            ->assertJsonPath('data.1.is_guest', Ask::YES)
            ->assertJsonPath('data.1.purchases', 0);
    }

    public function test_the_list_filters_by_the_exact_status(): void
    {
        $this->customer('Active One', '1719000001');
        $this->customer('Switched Off', '1719000002', ['status' => Status::INACTIVE]);

        $this->getJson('/api/admin/customer?paginate=1&per_page=10&status=' . Status::INACTIVE)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Switched Off');
    }

    // ------------------------------------------------------------ wallet

    public function test_wallet_money_moves_with_a_full_record_and_in_the_shops_words(): void
    {
        $customer = $this->customer('Wallet Owner', '1719000008');

        $this->postJson("/api/admin/customer/wallet-credit/{$customer->id}", ['amount' => 300, 'note' => 'Goodwill'])
            ->assertOk()
            ->assertJsonPath('message', trans('all.message.wallet_credit_added'));
        $this->postJson("/api/admin/customer/wallet-debit/{$customer->id}", ['amount' => 100, 'note' => 'Used in shop'])
            ->assertOk()
            ->assertJsonPath('message', trans('all.message.wallet_credit_deducted'));

        $this->assertEqualsWithDelta(200, (float) $customer->fresh()->balance, 0.001);

        $rows = Transaction::where('user_id', $customer->id)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(['+', '-'], $rows->pluck('sign')->all());
        $this->assertEqualsWithDelta(0, (float) $rows[0]->balance_before, 0.001);
        $this->assertEqualsWithDelta(300, (float) $rows[0]->balance_after, 0.001);
        $this->assertEqualsWithDelta(300, (float) $rows[1]->balance_before, 0.001);
        $this->assertEqualsWithDelta(200, (float) $rows[1]->balance_after, 0.001);
        $this->assertSame((int) $this->owner->id, (int) $rows[0]->admin_id, 'the record names who moved the money');
        $this->assertCount(2, $rows->pluck('transaction_no')->unique(), 'two movements, two numbers');

        // More than the wallet holds: refused, and the balance stays.
        $this->postJson("/api/admin/customer/wallet-debit/{$customer->id}", ['amount' => 500, 'note' => 'Too much'])
            ->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.wallet_insufficient_balance'));
        $this->assertEqualsWithDelta(200, (float) $customer->fresh()->balance, 0.001);
    }

    public function test_a_wallet_can_only_be_touched_for_a_plain_customer(): void
    {
        $colleague = User::where('username', 'staff2')->firstOrFail();

        $this->postJson("/api/admin/customer/wallet-credit/{$colleague->id}", ['amount' => 1000, 'note' => 'bonus'])
            ->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.permission_denied'));

        $this->assertEqualsWithDelta(0, (float) $colleague->fresh()->balance, 0.001);
    }
}
