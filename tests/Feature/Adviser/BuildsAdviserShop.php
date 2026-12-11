<?php

namespace Tests\Feature\Adviser;

use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Currency;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\Stock;
use App\Models\User;
use App\Support\Adviser\AdviserAi;
use App\Support\Adviser\AdviserSettings;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * What the AI adviser's tests share (2026-12-06): a shop with settings, a
 * staff member, products on the shelf, and an AI that is set up.
 *
 * The key below is made up. No test ever holds a real one, and every test
 * that reaches the model fakes the HTTP call.
 */
trait BuildsAdviserShop
{
    protected const FAKE_KEY = 'sk-ant-api03-TESTtestTESTtestTESTtestTESTtest-9xQ4';

    protected ?ProductCategory $shelfCategory = null;
    protected ?ProductBrand $shelfBrand = null;
    protected int $shelfSequence = 0;

    /** Every settings group the storefront reads, as an install has them. */
    protected function bootShopSettings(): void
    {
        $currencyId = Currency::create([
            'name' => 'Taka', 'symbol' => '৳', 'code' => 'BDT', 'is_cryptocurrency' => Ask::NO,
        ])->id;

        foreach ([
            'company' => ['company_name', 'company_email', 'company_calling_code', 'company_phone', 'company_country_code', 'company_address'],
            'site' => ['site_date_format', 'site_time_format', 'site_default_timezone', 'site_default_language', 'site_android_app_link', 'site_ios_app_link', 'site_copyright', 'site_digit_after_decimal_point', 'site_phone_verification', 'site_email_verification', 'site_language_switch', 'site_online_payment_gateway', 'site_cash_on_delivery'],
            'shipping_setup' => ['shipping_setup_method', 'shipping_setup_flat_rate_wise_cost', 'shipping_setup_area_wise_default_cost'],
            'otp' => ['otp_type', 'otp_digit_limit', 'otp_expire_time'],
            'social_media' => ['social_media_facebook', 'social_media_instagram', 'social_media_twitter', 'social_media_youtube'],
            'notification' => ['notification_fcm_api_key', 'notification_fcm_auth_domain', 'notification_fcm_project_id', 'notification_fcm_storage_bucket', 'notification_fcm_messaging_sender_id', 'notification_fcm_app_id', 'notification_fcm_measurement_id', 'notification_fcm_public_vapid_key'],
            'cookies' => ['cookies_details_page_id', 'cookies_summary'],
        ] as $group => $keys) {
            Settings::group($group)->set(array_fill_keys($keys, null));
        }
        Settings::group('site')->set([
            'site_default_currency' => $currencyId,
            'site_default_currency_symbol' => '৳',
            'site_currency_position' => 5,
        ]);
        Settings::group('theme')->set(['theme_logo' => '', 'theme_footer_logo' => '', 'theme_favicon_logo' => '']);
    }

    protected function staff(string $permission = 'settings'): User
    {
        Permission::findOrCreate('settings', 'sanctum');
        Permission::findOrCreate($permission, 'sanctum');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::create([
            'name' => 'Owner', 'username' => 'owner-' . $permission, 'email' => $permission . '@example.test',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        $user->givePermissionTo($permission);
        Sanctum::actingAs($user);

        return $user;
    }

    /** The mascot shown on the shop, a key, a model, a daily cap, and (by default) the AI's switch on. */
    protected function aiReady(array $over = []): void
    {
        Settings::group(AdviserSettings::GROUP)->set(['adviser_status' => Activity::ENABLE]);
        AdviserAi::setKey(self::FAKE_KEY);
        AdviserAi::write($over + [
            'ai_status' => Activity::ENABLE,
            'ai_model'  => 'claude-haiku-5-5',
            'ai_budget' => '2',
            'ai_signin' => Activity::DISABLE,
            'ai_notes'  => '',
        ]);
    }

    /**
     * A product of one type, on the shelf, with a photo.
     *
     * $with: concerns (list), stock (int), photo (bool), plus any product
     * column (name, product_category_id, ...).
     */
    protected function shelfProduct(string $type, float $price, array $with = []): Product
    {
        $this->shelfCategory ??= ProductCategory::create(['name' => 'Skin Care', 'slug' => 'skin-care', 'status' => Status::ACTIVE]);
        $this->shelfBrand    ??= ProductBrand::create(['name' => 'Cosrx', 'slug' => 'cosrx', 'status' => Status::ACTIVE]);

        $n        = ++$this->shelfSequence;
        $concerns = $with['concerns'] ?? [];
        $stock    = $with['stock'] ?? 7;
        $photo    = $with['photo'] ?? true;
        unset($with['concerns'], $with['stock'], $with['photo']);

        $product = Product::create($with + [
            'name'                => ucfirst($type) . ' ' . $n,
            'slug'                => $type . '-' . $n,
            'sku'                 => 'SKU' . $n,
            'status'              => Status::ACTIVE,
            'can_purchasable'     => Ask::YES,
            'show_stock_out'      => Activity::DISABLE,
            'buying_price'        => 100,
            'selling_price'       => $price,
            'variation_price'     => $price,
            'product_category_id' => $this->shelfCategory->id,
            'product_brand_id'    => $this->shelfBrand->id,
            'seo_type'            => $type,
            'seo_concerns'        => $concerns ? ',' . implode(',', $concerns) . ',' : null,
        ]);

        Stock::create([
            'product_id' => $product->id, 'outlet_id' => null, 'model_type' => Product::class,
            'model_id' => $product->id, 'item_type' => Product::class, 'item_id' => $product->id,
            'quantity' => $stock, 'status' => Status::ACTIVE,
        ]);

        if ($photo) {
            DB::table('media')->insert([
                'model_type' => $product->getMorphClass(), 'model_id' => $product->id, 'uuid' => (string) Str::uuid(),
                'collection_name' => 'product', 'name' => 'photo', 'file_name' => 'photo.jpg', 'mime_type' => 'image/jpeg',
                'disk' => 'public', 'conversions_disk' => 'public', 'size' => 1000, 'manipulations' => '[]',
                'custom_properties' => '[]', 'generated_conversions' => '[]', 'responsive_images' => '[]',
                'order_column' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $product;
    }

    // --- Telegram, faked. ---

    protected function telegramOn(): void
    {
        Settings::group('telegram')->set([
            'telegram_status' => Ask::YES, 'telegram_bot_token' => 'TEST-TOKEN', 'telegram_chat_id' => '-100123',
        ]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    }

    /** @return string[] the text of every Telegram message sent so far */
    protected function telegramAlerts(): array
    {
        return Http::recorded()
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), 'api.telegram.org'))
            ->map(fn (array $pair) => (string) $pair[0]['text'])
            ->values()->all();
    }

    // --- The model, faked. No test ever calls the real API. ---

    protected function reply(array $content, string $stop = 'end_turn', array $usage = ['input_tokens' => 900, 'output_tokens' => 120]): array
    {
        return [
            'id' => 'msg_01', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5',
            'content' => $content, 'stop_reason' => $stop, 'usage' => $usage,
        ];
    }

    protected function says(string $text): array
    {
        return ['type' => 'text', 'text' => $text];
    }

    protected function looksUp(string $id, string $tool, array|object $input): array
    {
        return ['type' => 'tool_use', 'id' => $id, 'name' => $tool, 'input' => $input];
    }

    /** The model's answers, in the order the requests will get them. */
    protected function modelAnswers(array ...$answers): void
    {
        $sequence = Http::sequence();
        foreach ($answers as $answer) {
            isset($answer['__status'])
                ? $sequence->push($answer['body'], $answer['__status'])
                : $sequence->push($answer);
        }
        Http::fake(['api.anthropic.com/*' => $sequence]);
    }

    /** @return string[] the body of every request sent to the model, as sent */
    protected function sentRaw(): array
    {
        return Http::recorded()
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), 'api.anthropic.com/v1/messages'))
            ->map(fn (array $pair) => $pair[0]->body())
            ->values()->all();
    }

    /** @return array<int,array> the same bodies, decoded */
    protected function sent(): array
    {
        return array_map(fn (string $body) => json_decode($body, true), $this->sentRaw());
    }
}
