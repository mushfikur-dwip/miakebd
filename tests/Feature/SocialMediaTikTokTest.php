<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\CurrencyPosition;
use App\Enums\Status;
use App\Models\Currency;
use App\Models\User;
use App\Support\SiteSchema;
use Dipokhalder\EnvEditor\EnvEditor;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The shop's TikTok profile, added beside Facebook, Instagram, X and YouTube
 * in Admin -> Settings -> Social Media. The storefront shows it with the
 * others in the header, footer and phone menu, and the Organization schema
 * lists it in sameAs.
 */
class SocialMediaTikTokTest extends TestCase
{
    use RefreshDatabase;

    private const TIKTOK = 'https://www.tiktok.com/@suglow';

    protected function setUp(): void
    {
        parent::setUp();

        // The storefront settings endpoint reads every settings group; the
        // .env editor is mocked so nothing here touches the local .env.
        $this->mock(EnvEditor::class, function ($mock) {
            $mock->shouldReceive('getValue')->with('DEMO')->andReturn(false);
            $mock->shouldReceive('addData')->with(\Mockery::type('array'))->andReturnNull();
        });
        Artisan::shouldReceive('call')->with('optimize:clear')->andReturn(0);

        $currency = Currency::create(['name' => 'Taka', 'symbol' => '৳', 'code' => 'BDT', 'is_cryptocurrency' => Ask::NO]);
        Settings::group('site')->set([
            'site_date_format' => 'd-m-Y', 'site_time_format' => 'h:i A', 'site_default_timezone' => 'Asia/Dhaka',
            'site_default_currency' => $currency->id, 'site_default_currency_symbol' => '৳',
            'site_currency_position' => CurrencyPosition::LEFT, 'site_digit_after_decimal_point' => 2,
            'site_email_verification' => Activity::DISABLE, 'site_phone_verification' => Activity::DISABLE,
            'site_default_language' => 1, 'site_language_switch' => Activity::ENABLE, 'site_app_debug' => Activity::DISABLE,
            'site_auto_update' => Activity::DISABLE, 'site_android_app_link' => '', 'site_ios_app_link' => '',
            'site_copyright' => 'Suglow', 'site_online_payment_gateway' => Activity::DISABLE, 'site_default_sms_gateway' => 0,
            'site_cash_on_delivery' => Activity::ENABLE, 'site_non_purchase_product_maximum_quantity' => 100,
            'site_is_return_product_price_add_to_credit' => Ask::YES, 'site_receipt_footer' => '',
        ]);
        foreach ([
            'company' => ['company_name', 'company_email', 'company_calling_code', 'company_phone', 'company_country_code', 'company_address'],
            'shipping_setup' => ['shipping_setup_method', 'shipping_setup_flat_rate_wise_cost', 'shipping_setup_area_wise_default_cost'],
            'otp' => ['otp_type', 'otp_digit_limit', 'otp_expire_time'],
            // An install from before TikTok: the four original keys only.
            'social_media' => ['social_media_facebook', 'social_media_instagram', 'social_media_twitter', 'social_media_youtube'],
            'cookies' => ['cookies_details_page_id', 'cookies_summary'],
            'notification' => ['notification_fcm_api_key', 'notification_fcm_auth_domain', 'notification_fcm_project_id', 'notification_fcm_storage_bucket', 'notification_fcm_messaging_sender_id', 'notification_fcm_app_id', 'notification_fcm_measurement_id', 'notification_fcm_public_vapid_key'],
        ] as $group => $keys) {
            Settings::group($group)->set(array_fill_keys($keys, null));
        }
        Settings::group('theme')->set(['theme_logo' => '', 'theme_footer_logo' => '', 'theme_favicon_logo' => '']);
    }

    private function staff(): void
    {
        Permission::findOrCreate('settings', 'sanctum');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user = User::create([
            'name' => 'Owner', 'username' => 'owner', 'email' => 'owner@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        $user->givePermissionTo('settings');
        Sanctum::actingAs($user);
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            // The page's own address: a share link is refused now (SocialProfilesTest).
            'social_media_facebook' => 'https://www.facebook.com/suglow01',
            'social_media_youtube' => 'https://www.youtube.com/@suglow01',
            'social_media_instagram' => '',
            'social_media_twitter' => '',
        ];
    }

    public function test_an_install_without_a_tiktok_row_still_serves_its_settings(): void
    {
        $this->assertDatabaseMissing('settings', ['key' => 'social_media_tiktok']);

        $this->getJson('/api/frontend/setting')->assertOk()
            ->assertJsonPath('data.social_media_facebook', null)
            ->assertJsonPath('data.social_media_tiktok', null);

        $this->staff();
        $this->getJson('/api/admin/setting/social-media')->assertOk()
            ->assertJsonPath('data.social_media_tiktok', null);
    }

    public function test_admin_saves_the_tiktok_link_and_the_storefront_receives_it(): void
    {
        $this->staff();

        $this->putJson('/api/admin/setting/social-media', $this->payload(['social_media_tiktok' => self::TIKTOK]))
            ->assertOk();

        $this->getJson('/api/admin/setting/social-media')->assertOk()
            ->assertJsonPath('data.social_media_tiktok', self::TIKTOK)
            ->assertJsonPath('data.social_media_youtube', 'https://www.youtube.com/@suglow01');
        $this->getJson('/api/frontend/setting')->assertOk()
            ->assertJsonPath('data.social_media_tiktok', self::TIKTOK);
    }

    public function test_a_tiktok_value_that_is_not_a_link_is_refused(): void
    {
        $this->staff();

        $this->putJson('/api/admin/setting/social-media', $this->payload(['social_media_tiktok' => '@suglow']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('social_media_tiktok');

        $this->assertDatabaseMissing('settings', ['key' => 'social_media_tiktok', 'value' => '@suglow']);
    }

    public function test_the_organization_schema_lists_the_tiktok_profile(): void
    {
        Settings::group('social_media')->set(['social_media_tiktok' => self::TIKTOK]);

        $this->assertContains(self::TIKTOK, SiteSchema::sameAs());
    }
}
