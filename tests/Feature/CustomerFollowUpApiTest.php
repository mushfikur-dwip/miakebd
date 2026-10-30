<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\FollowUpChannel;
use App\Enums\FollowUpGroup;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Exports\CustomerFollowUpExport;
use App\Http\Requests\CustomerFollowUpListRequest;
use App\Models\Order;
use App\Models\User;
use App\Services\CustomerFollowUpService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The Customer Follow-up page's HTTP layer: the grouped/searchable list with
 * contact fields, the summary counts, notes (store + list), the Excel
 * export, and the permission gate around all of it.
 */
class CustomerFollowUpApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::findOrCreate($name, 'sanctum');
        }
        Permission::findOrCreate('customers', 'sanctum');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function customer(string $name, string $phone, array $extra = []): User
    {
        $role = $extra['role'] ?? EnumRole::CUSTOMER;
        unset($extra['role']);

        $slug = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $name)) . random_int(1, 999999);

        $user = User::create(array_merge([
            'name'         => $name,
            'username'     => $slug,
            'email'        => $slug . '@example.com',
            'password'     => bcrypt('secret123'),
            'phone'        => $phone,
            'country_code' => '+880',
            'is_guest'     => Ask::NO,
            'status'       => Status::ACTIVE,
        ], $extra));

        $user->assignRole($role);

        return $user;
    }

    /** A delivered, paid online order by default - override whatever should make it not a purchase. */
    private function order(User $user, string $when, array $extra = []): Order
    {
        return Order::create(array_merge([
            'user_id'         => $user->id,
            'order_type'      => OrderType::DELIVERY,
            'subtotal'        => 500,
            'total'           => 500,
            'discount'        => 0,
            'tax'             => 0,
            'shipping_charge' => 0,
            'status'          => OrderStatus::DELIVERED,
            'payment_status'  => PaymentStatus::PAID,
            'active'          => Ask::YES,
            'payment_method'  => 2,
            'source'          => 5,
            'order_datetime'  => Carbon::parse($when),
        ], $extra));
    }

    private function manager(): User
    {
        $manager = $this->customer('Store Manager', '01711119999', ['role' => EnumRole::MANAGER]);
        $manager->givePermissionTo('customers');

        return $manager;
    }

    public function test_the_list_returns_the_group_with_contact_fields(): void
    {
        $manager = $this->manager();
        Sanctum::actingAs($manager);

        $k = $this->customer('K', '01711100099');
        $this->order($k, '-40 days', [
            'order_type' => OrderType::POS, 'payment_status' => PaymentStatus::PAID, 'total' => 500,
        ]);

        app(CustomerFollowUpService::class)->addNote($k, $manager, FollowUpChannel::CALL, 'called, will order Friday');

        $response = $this->getJson('/api/admin/customer-follow-up?group=' . FollowUpGroup::LAPSED_30 . '&paginate=1&per_page=10');

        $response->assertOk();

        $row = $response->json('data.0');

        $this->assertSame('K', $row['name']);
        $this->assertStringStartsWith('880', $row['dial']);
        $this->assertSame(40, $row['days_since']);
        $this->assertSame(1, $row['purchase_count']);
        $this->assertStringContainsString('500', $row['purchase_total']);
        $this->assertSame('called, will order Friday', $row['last_note']['note']);
        $this->assertSame($manager->name, $row['last_note']['by']);
    }

    public function test_summary_counts_every_group(): void
    {
        $manager = $this->manager();
        Sanctum::actingAs($manager);

        $response = $this->getJson('/api/admin/customer-follow-up/summary');

        $response->assertOk();

        $data = $response->json('data');

        foreach ([FollowUpGroup::LAPSED_7, FollowUpGroup::LAPSED_14, FollowUpGroup::LAPSED_30, FollowUpGroup::REGULAR, 'never_bought'] as $key) {
            $this->assertArrayHasKey($key, $data);
        }
    }

    public function test_an_unknown_sort_is_refused_and_a_known_one_accepted(): void
    {
        Sanctum::actingAs($this->manager());

        $this->getJson('/api/admin/customer-follow-up?group=' . FollowUpGroup::LAPSED_7 . '&sort=price')
            ->assertStatus(422);

        $this->getJson('/api/admin/customer-follow-up?group=' . FollowUpGroup::LAPSED_7 . '&sort=spent&paginate=1&per_page=10')
            ->assertOk();
    }

    public function test_an_unknown_group_is_refused(): void
    {
        $manager = $this->manager();
        Sanctum::actingAs($manager);

        $this->getJson('/api/admin/customer-follow-up?group=lapsed_90')->assertStatus(422);
        $this->getJson('/api/admin/customer-follow-up')->assertStatus(422);
    }

    public function test_a_note_is_stored_with_its_author_and_listed_newest_first(): void
    {
        $manager = $this->manager();
        Sanctum::actingAs($manager);

        $k = $this->customer('K', '01711100098');

        $this->postJson("/api/admin/customer-follow-up/notes/{$k->id}", ['note' => 'no answer', 'channel' => 2])
            ->assertStatus(201);
        $this->postJson("/api/admin/customer-follow-up/notes/{$k->id}", ['note' => 'will visit', 'channel' => 1])
            ->assertStatus(201);

        $response = $this->getJson("/api/admin/customer-follow-up/notes/{$k->id}");

        $response->assertOk();

        $notes = $response->json('data');

        $this->assertSame('will visit', $notes[0]['note']);
        $this->assertSame('no answer', $notes[1]['note']);
        $this->assertSame($manager->name, $notes[0]['by']);
    }

    public function test_a_note_must_be_between_1_and_1000_characters(): void
    {
        $manager = $this->manager();
        Sanctum::actingAs($manager);

        $k = $this->customer('K', '01711100097');

        $this->postJson("/api/admin/customer-follow-up/notes/{$k->id}", ['note' => '', 'channel' => 1])
            ->assertStatus(422);
        $this->postJson("/api/admin/customer-follow-up/notes/{$k->id}", ['note' => str_repeat('x', 1001), 'channel' => 1])
            ->assertStatus(422);
        $this->postJson("/api/admin/customer-follow-up/notes/{$k->id}", ['note' => 'fine', 'channel' => 9])
            ->assertStatus(422);
    }

    public function test_a_customer_token_cannot_reach_the_follow_up_api(): void
    {
        $customer = $this->customer('Plain Customer', '01711100096');
        Sanctum::actingAs($customer);

        $this->getJson('/api/admin/customer-follow-up?group=' . FollowUpGroup::LAPSED_30)->assertStatus(403);
        $this->postJson("/api/admin/customer-follow-up/notes/{$customer->id}", ['note' => 'x', 'channel' => 1])
            ->assertStatus(403);
    }

    public function test_the_export_has_the_same_rows_as_the_page(): void
    {
        $manager = $this->manager();

        $k = $this->customer('K', '01711100095');
        $this->order($k, '-40 days', [
            'order_type' => OrderType::POS, 'payment_status' => PaymentStatus::PAID, 'total' => 500,
        ]);

        app(CustomerFollowUpService::class)->addNote($k, $manager, FollowUpChannel::CALL, 'called, will order Friday');

        $request = CustomerFollowUpListRequest::create('/', 'GET', ['group' => FollowUpGroup::LAPSED_30]);

        $export = new CustomerFollowUpExport(app(CustomerFollowUpService::class), $request);

        $rows = $export->collection();

        $this->assertCount(1, $rows);
        $row = $rows->first();

        $this->assertSame('K', $row[0]);
        $this->assertStringStartsWith('+880', $row[1]);
        $this->assertSame(40, $row[3]);
        $this->assertSame(1, $row[4]);
        $this->assertStringContainsString('500', $row[5]);
        $this->assertSame('called, will order Friday', $row[6]);
        $this->assertSame('', $row[7]);

        $this->assertSame(
            ['Name', 'Phone', 'Last purchase', 'Days since', 'Purchases', 'Spent', 'Last note', 'Last SMS'],
            $export->headings()
        );
    }

    /**
     * "+8801711..." looks like a number to Excel's default binder, so the
     * owner's sheet showed 8.80171E+12 - a number nobody can dial. The phone
     * column is bound and formatted as text; the counts stay numbers.
     */
    public function test_the_export_keeps_the_phone_as_text(): void
    {
        $this->assertSame(
            DataType::TYPE_NUMERIC,
            DefaultValueBinder::dataTypeForValue('+8801711100095'),
            'premise: the default binder turns the phone into a number'
        );

        $request = CustomerFollowUpListRequest::create('/', 'GET', ['group' => FollowUpGroup::LAPSED_30]);
        $export  = new CustomerFollowUpExport(app(CustomerFollowUpService::class), $request);

        $this->assertInstanceOf(WithCustomValueBinder::class, $export, 'maatwebsite only uses a binder the export declares');
        $this->assertInstanceOf(WithColumnFormatting::class, $export);
        $this->assertSame(NumberFormat::FORMAT_TEXT, $export->columnFormats()['B'] ?? null);

        $sheet = (new Spreadsheet())->getActiveSheet();

        $phone = $sheet->getCell('B2');
        $export->bindValue($phone, '+8801711100095');
        $this->assertSame(DataType::TYPE_STRING, $phone->getDataType());
        $this->assertSame('+8801711100095', $phone->getValue());

        $days = $sheet->getCell('D2');
        $export->bindValue($days, 40);
        $this->assertSame(DataType::TYPE_NUMERIC, $days->getDataType(), 'only the phone column is forced to text');
    }
}
