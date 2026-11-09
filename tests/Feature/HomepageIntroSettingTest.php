<?php

namespace Tests\Feature;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\CurrencyPosition;
use App\Enums\Status;
use App\Http\Requests\SiteRequest;
use App\Models\Currency;
use App\Models\User;
use Dipokhalder\EnvEditor\EnvEditor;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class HomepageIntroSettingTest extends TestCase
{
    use RefreshDatabase;

    private const DEFAULTS = [
        'site_homepage_label' => 'Suglow · Beauty & everyday care',
        'site_homepage_title' => 'Find your everyday glow.',
        'site_homepage_description' => 'Explore skincare, makeup and beauty essentials in Bangladesh.',
    ];

    private int $currencyId;

    protected function setUp(): void
    {
        parent::setUp();

        // Updating Settings > Site also updates environment values. Keep this
        // test on the real controller/service without touching the local .env.
        $this->mock(EnvEditor::class, function ($mock) {
            $mock->shouldReceive('getValue')->with('DEMO')->andReturn(false);
            $mock->shouldReceive('addData')->with(\Mockery::type('array'))->andReturnNull();
        });
        Artisan::shouldReceive('call')->with('optimize:clear')->andReturn(0);

        $this->currencyId = Currency::create([
            'name' => 'Taka', 'symbol' => '৳', 'code' => 'BDT', 'is_cryptocurrency' => Ask::NO,
        ])->id;

        Settings::group('site')->set($this->sitePayload() + ['site_default_currency_symbol' => '৳']);
        foreach ([
            'company' => ['company_name', 'company_email', 'company_calling_code', 'company_phone', 'company_country_code', 'company_address'],
            'shipping_setup' => ['shipping_setup_method', 'shipping_setup_flat_rate_wise_cost', 'shipping_setup_area_wise_default_cost'],
            'otp' => ['otp_type', 'otp_digit_limit', 'otp_expire_time'],
            'social_media' => ['social_media_facebook', 'social_media_instagram', 'social_media_twitter', 'social_media_youtube'],
            'cookies' => ['cookies_details_page_id', 'cookies_summary'],
            'notification' => ['notification_fcm_api_key', 'notification_fcm_auth_domain', 'notification_fcm_project_id', 'notification_fcm_storage_bucket', 'notification_fcm_messaging_sender_id', 'notification_fcm_app_id', 'notification_fcm_measurement_id', 'notification_fcm_public_vapid_key'],
        ] as $group => $keys) {
            Settings::group($group)->set(array_fill_keys($keys, null));
        }
        Settings::group('theme')->set(['theme_logo' => '', 'theme_footer_logo' => '', 'theme_favicon_logo' => '']);
    }

    private function sitePayload(array $overrides = []): array
    {
        return $overrides + [
            'site_date_format' => 'd-m-Y',
            'site_time_format' => 'h:i A',
            'site_default_timezone' => 'Asia/Dhaka',
            'site_default_currency' => $this->currencyId,
            'site_currency_position' => CurrencyPosition::LEFT,
            'site_digit_after_decimal_point' => 2,
            'site_email_verification' => Activity::DISABLE,
            'site_phone_verification' => Activity::DISABLE,
            'site_default_language' => 1,
            'site_language_switch' => Activity::ENABLE,
            'site_app_debug' => Activity::DISABLE,
            'site_auto_update' => Activity::DISABLE,
            'site_android_app_link' => '',
            'site_ios_app_link' => '',
            'site_copyright' => 'Suglow',
            'site_online_payment_gateway' => Activity::DISABLE,
            'site_default_sms_gateway' => 0,
            'site_cash_on_delivery' => Activity::ENABLE,
            'site_non_purchase_product_maximum_quantity' => 100,
            'site_is_return_product_price_add_to_credit' => Ask::YES,
            'site_receipt_footer' => 'Call our shop for returns.',
        ];
    }

    private function staff(string $permission = 'settings'): void
    {
        Permission::findOrCreate($permission, 'sanctum');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user = User::create([
            'name' => 'Owner', 'username' => 'owner', 'email' => 'owner@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        $user->givePermissionTo($permission);
        Sanctum::actingAs($user);
    }

    private function assertPublishedIntro(array $expected): void
    {
        $admin = $this->getJson('/api/admin/setting/site')->assertOk();
        $storefront = $this->getJson('/api/frontend/setting')->assertOk();
        $html = $this->get('/')->assertOk()->getContent();
        preg_match('/window\.__BOOT_SETTING__ = (.*?);<\/script>/s', $html, $matches);
        $this->assertNotEmpty($matches, 'The storefront shell must include boot settings.');
        $boot = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);

        foreach ($expected as $key => $value) {
            $admin->assertJsonPath('data.' . $key, $value);
            $storefront->assertJsonPath('data.' . $key, $value);
            $this->assertSame($value, $boot[$key]);
        }
    }

    public function test_an_existing_install_without_homepage_rows_keeps_the_original_copy(): void
    {
        $this->staff();

        foreach (self::DEFAULTS as $key => $value) {
            $this->assertDatabaseMissing('settings', ['key' => $key]);
        }

        $this->assertPublishedIntro(self::DEFAULTS);
    }

    public function test_bootstrap_and_settings_api_supply_the_schema_faq_for_spa_navigation(): void
    {
        $html = $this->get('/')->assertOk()->getContent();
        preg_match('/window\.__BOOT_SETTING__ = (.*?);<\/script>/s', $html, $bootMatch);
        $boot = json_decode($bootMatch[1], true, 512, JSON_THROW_ON_ERROR);
        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $scripts);
        $faqNode = null;
        foreach ($scripts[1] as $json) {
            foreach (json_decode($json, true, 512, JSON_THROW_ON_ERROR)['@graph'] ?? [] as $node) {
                if (($node['@type'] ?? null) === 'FAQPage') {
                    $faqNode = $node;
                }
            }
        }

        $this->assertNotNull($faqNode);
        $answers = array_map(fn (array $question) => [
            'question' => $question['name'],
            'answer' => $question['acceptedAnswer']['text'],
        ], $faqNode['mainEntity']);
        $this->assertNotEmpty($answers);
        $this->assertSame($answers, $boot['homepage_faqs']);
        $this->getJson('/api/frontend/setting')->assertOk()->assertJsonPath('data.homepage_faqs', $answers);

        // Arrival on a different route must still supply the answers when the
        // shopper navigates home without a full page load.
        $storeHtml = $this->get('/stores')->assertOk()->getContent();
        preg_match('/window\.__BOOT_SETTING__ = (.*?);<\/script>/s', $storeHtml, $storeBootMatch);
        $storeBoot = json_decode($storeBootMatch[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($answers, $storeBoot['homepage_faqs']);
    }

    public function test_admin_can_save_all_three_lines_for_the_storefront_and_boot_payload(): void
    {
        $this->staff();
        Settings::group('site')->set(['site_offer_banner_text' => 'Free delivery from our existing offer.']);
        // Populate the shared frontend response cache before saving, as a
        // shopper might. The next visit must see the changed introduction.
        $this->getJson('/api/frontend/setting')->assertOk();
        $copy = [
            'site_homepage_label' => 'Suglow · Made for your routine',
            'site_homepage_title' => 'Care for "you" & yours.',
            'site_homepage_description' => 'প্রতিদিনের যত্নের পণ্য এখন Suglow-তে।',
        ];

        $this->putJson('/api/admin/setting/site', $this->sitePayload($copy))->assertOk();

        $stored = Settings::group('site')->all();
        foreach ($copy as $key => $value) {
            $this->assertSame($value, $stored[$key]);
        }
        $this->assertSame('Call our shop for returns.', $stored['site_receipt_footer']);
        $this->assertSame('Asia/Dhaka', $stored['site_default_timezone']);
        $this->assertSame('Free delivery from our existing offer.', $stored['site_offer_banner_text']);
        $this->assertPublishedIntro($copy);
    }

    public function test_clearing_homepage_fields_restores_the_original_copy(): void
    {
        $this->staff();

        $this->putJson('/api/admin/setting/site', $this->sitePayload([
            'site_homepage_label' => null,
            'site_homepage_title' => '',
            'site_homepage_description' => " \n\t ",
        ]))->assertOk();

        $this->assertPublishedIntro(self::DEFAULTS);
    }

    public function test_homepage_fields_accept_the_character_limits_and_reject_longer_or_non_text_values(): void
    {
        $rules = (new SiteRequest())->rules();
        foreach (['site_homepage_label' => 160, 'site_homepage_title' => 255, 'site_homepage_description' => 1000] as $key => $limit) {
            $fieldRules = [$key => $rules[$key]];
            $this->assertTrue(Validator::make([], $fieldRules)->passes(), $key . ' must remain optional.');
            $this->assertTrue(Validator::make([$key => null], $fieldRules)->passes());
            $this->assertTrue(Validator::make([$key => str_repeat('ক', $limit)], $fieldRules)->passes());
            $this->assertFalse(Validator::make([$key => str_repeat('ক', $limit + 1)], $fieldRules)->passes());
            $this->assertFalse(Validator::make([$key => ['unexpected']], $fieldRules)->passes());
        }
    }

    public function test_invalid_homepage_copy_is_rejected_before_any_settings_are_changed(): void
    {
        $this->staff();

        $this->putJson('/api/admin/setting/site', $this->sitePayload([
            'site_homepage_label' => str_repeat('a', 161),
            'site_homepage_title' => str_repeat('b', 256),
            'site_homepage_description' => str_repeat('c', 1001),
            'site_receipt_footer' => 'Must not be saved.',
        ]))->assertUnprocessable()->assertJsonValidationErrors(array_keys(self::DEFAULTS));

        $this->assertSame('Call our shop for returns.', Settings::group('site')->get('site_receipt_footer'));
        $this->assertPublishedIntro(self::DEFAULTS);
    }

    public function test_staff_without_settings_permission_cannot_change_homepage_copy(): void
    {
        $this->staff('products');

        $this->putJson('/api/admin/setting/site', $this->sitePayload([
            'site_homepage_title' => 'Unauthorized change',
        ]))->assertForbidden();

        $this->assertDatabaseMissing('settings', ['key' => 'site_homepage_title']);
    }
}
