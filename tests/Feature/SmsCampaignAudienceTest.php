<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\FollowUpGroup;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Role as EnumRole;
use App\Enums\SmsAudience;
use App\Enums\SmsCampaignStatus;
use App\Enums\Status;
use App\Http\Resources\SmsCampaignResource;
use App\Models\Order;
use App\Models\SmsCampaign;
use App\Models\User;
use App\Services\SmsCampaignService;
use App\Services\SmsManagerService;
use App\Services\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The "Customer Message" tool now targets one Customer Follow-up group
 * instead of always texting every customer. Every recipient is one paid
 * SMS, so the frozen list must be exactly the group - not the whole
 * customer table, and not the group double-counted by phone.
 */
class SmsCampaignAudienceTest extends TestCase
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

    private function customer(string $name, string $phone, string $code = '+880', int $guest = Ask::NO): User
    {
        $slug = strtolower(str_replace(' ', '', $name)) . rand(1, 999999);

        $user = User::create([
            'name'         => $name,
            'username'     => $slug,
            'email'        => $slug . '@example.com',
            'password'     => bcrypt('secret123'),
            'phone'        => $phone,
            'country_code' => $code,
            'is_guest'     => $guest,
            'status'       => Status::ACTIVE,
        ]);
        $user->assignRole(EnumRole::CUSTOMER);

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
            'order_datetime'  => \Carbon\Carbon::parse($when),
        ], $extra));
    }

    /** A gateway that records what it was asked to send instead of sending it. */
    private function fakeGateway(array &$sent, bool $enabled = true): void
    {
        $this->mock(SmsService::class, function (MockInterface $mock) {
            $mock->shouldReceive('gateway')->andReturn('twilio');
        });

        $this->mock(SmsManagerService::class, function (MockInterface $mock) use (&$sent, $enabled) {
            $mock->shouldReceive('gateway')->andReturnSelf();
            $mock->shouldReceive('status')->andReturn($enabled);
            $mock->shouldReceive('send')->andReturnUsing(function ($code, $phone, $message) use (&$sent) {
                $sent[] = ['phone' => $phone, 'message' => $message];
                return true;
            });
        });
    }

    private function manager(): User
    {
        $manager = $this->customer('Store Manager', '01711119999');
        $manager->syncRoles([EnumRole::MANAGER]);
        $manager->givePermissionTo('customers');

        return $manager;
    }

    public function test_audience_size_counts_only_the_group(): void
    {
        $l = $this->customer('L', '01711100001');
        $this->order($l, '-40 days');

        $m = $this->customer('M', '01711100002');
        $this->order($m, '-1 day');

        $this->customer('N', '01711100003'); // never bought

        $service = app(SmsCampaignService::class);

        $this->assertSame(1, $service->audienceSize(FollowUpGroup::LAPSED_30));
        $this->assertSame(3, $service->audienceSize(SmsAudience::ALL));
        $this->assertSame(0, $service->audienceSize(FollowUpGroup::REGULAR));
    }

    public function test_a_campaign_freezes_only_the_group_and_remembers_it(): void
    {
        $l = $this->customer('L', '01711100001');
        $this->order($l, '-40 days');

        $m = $this->customer('M', '01711100002');
        $this->order($m, '-1 day');

        $service  = app(SmsCampaignService::class);
        $campaign = $service->create('Hi {name}', null, FollowUpGroup::LAPSED_30);

        $this->assertSame(1, $campaign->total_count);
        $this->assertSame($l->phone, $campaign->recipients()->first()->phone);
        $this->assertSame(FollowUpGroup::LAPSED_30, $campaign->audience);

        $json = (new SmsCampaignResource($campaign->fresh()))->toArray(request());
        $this->assertSame(FollowUpGroup::LAPSED_30, $json['audience']);
    }

    public function test_a_group_audience_still_lists_each_phone_once(): void
    {
        $web = $this->customer('Web Account', '01711100005');
        $this->order($web, '-40 days');

        $guest = $this->customer('POS Guest', '01711100005', '+880', Ask::YES);
        $this->order($guest, '-40 days', [
            'order_type' => OrderType::POS, 'payment_status' => PaymentStatus::PAID,
        ]);

        $noPhone = User::create([
            'name'         => 'No Phone',
            'username'     => 'nophonelapsed' . rand(1, 999999),
            'email'        => 'nophonelapsed' . rand(1, 999999) . '@example.com',
            'password'     => bcrypt('secret123'),
            'is_guest'     => Ask::NO,
            'status'       => Status::ACTIVE,
        ]);
        $noPhone->assignRole(EnumRole::CUSTOMER);
        $this->order($noPhone, '-40 days');

        $service = app(SmsCampaignService::class);

        $this->assertSame(1, $service->audienceSize(FollowUpGroup::LAPSED_30));
        $this->assertSame(1, $service->create('Hi {name}', null, FollowUpGroup::LAPSED_30)->total_count);
    }

    /**
     * Guest checkout gives one shopper a new row per order. A "we miss you"
     * SMS to someone who bought two days ago - because their older row has
     * not bought in 40 - is paid for and wrong.
     */
    public function test_a_recent_buy_on_another_row_keeps_the_phone_out_of_lapsed_sms(): void
    {
        $old = $this->customer('Old Guest Row', '01711100009', '+880', Ask::YES);
        $this->order($old, '-40 days');

        $new = $this->customer('New Guest Row', '01711100009', '+880', Ask::YES);
        $this->order($new, '-2 days');

        $this->assertSame(0, app(SmsCampaignService::class)->audienceSize(FollowUpGroup::LAPSED_30));
    }

    public function test_an_unknown_audience_is_refused_by_the_api(): void
    {
        $manager = $this->manager();
        Sanctum::actingAs($manager);

        $this->getJson('/api/admin/customer-message/audience?audience=vip')->assertStatus(422);
        $this->postJson('/api/admin/customer-message', ['message' => 'Hi {name}', 'audience' => 'vip'])
            ->assertStatus(422);

        $l = $this->customer('L', '01711100006');
        $this->order($l, '-10 days');

        $this->getJson('/api/admin/customer-message/audience?audience=' . FollowUpGroup::LAPSED_7)
            ->assertOk()
            ->assertJson(['status' => true, 'total' => 1]);
    }

    /**
     * {"audience": null} is a present key, not a missing one - input()'s own
     * default would not catch it, so this pins the fix that makes an
     * explicit null mean "everyone" rather than crash create().
     */
    public function test_an_explicit_null_audience_means_everyone(): void
    {
        $manager = $this->manager();
        Sanctum::actingAs($manager);

        $l = $this->customer('L', '01711100007');
        $this->order($l, '-40 days');

        $m = $this->customer('M', '01711100008');
        $this->order($m, '-1 day');

        $expectedTotal = app(SmsCampaignService::class)->audienceSize(SmsAudience::ALL);

        $response = $this->postJson('/api/admin/customer-message', [
            'message'  => 'Hi {name}',
            'audience' => null,
        ]);

        $response->assertSuccessful();
        $this->assertSame('all', $response->json('data.audience'));
        $this->assertSame($expectedTotal, $response->json('data.total_count'));

        $this->assertSame('all', SmsCampaign::find($response->json('data.id'))->audience);
    }

    public function test_an_old_campaign_without_an_audience_reads_as_all(): void
    {
        DB::table('sms_campaigns')->insert([
            'title'        => null,
            'message'      => 'Hi',
            'status'       => SmsCampaignStatus::DRAFT,
            'total_count'  => 0,
            'sent_count'   => 0,
            'failed_count' => 0,
            'audience'     => null,
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);

        $campaign = SmsCampaign::first();

        $json = (new SmsCampaignResource($campaign))->toArray(request());

        $this->assertSame('all', $json['audience']);
    }
}
