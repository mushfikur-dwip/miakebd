<?php

namespace App\Http\Resources;


use App\Support\HomepageIntro;
use Illuminate\Http\Resources\Json\JsonResource;

class SiteResource extends JsonResource
{

    public $info;

    public function __construct($info)
    {
        parent::__construct($info);
        $this->info = $info;
    }

    /**
     * Transform the resource into an array.
     *
     * @param \Illuminate\Http\Request $request
     * @return array
     */
    public function toArray($request): array
    {
        return [
            "site_date_format"                           => $this->info['site_date_format'],
            "site_time_format"                           => $this->info['site_time_format'],
            "site_default_timezone"                      => $this->info['site_default_timezone'],
            "site_default_currency"                      => $this->info['site_default_currency'],
            "site_default_currency_symbol"               => $this->info['site_default_currency_symbol'],
            "site_currency_position"                     => $this->info['site_currency_position'],
            "site_digit_after_decimal_point"             => $this->info['site_digit_after_decimal_point'],
            "site_email_verification"                    => $this->info['site_email_verification'],
            "site_phone_verification"                    => $this->info['site_phone_verification'],
            "site_default_language"                      => $this->info['site_default_language'],
            "site_language_switch"                       => $this->info['site_language_switch'],
            "site_app_debug"                             => $this->info['site_app_debug'],
            "site_auto_update"                           => $this->info['site_auto_update'],
            "site_android_app_link"                      => $this->info['site_android_app_link'],
            "site_ios_app_link"                          => $this->info['site_ios_app_link'],
            "site_copyright"                             => $this->info['site_copyright'],
            "site_online_payment_gateway"                => $this->info['site_online_payment_gateway'],
            "site_default_sms_gateway"                   => $this->info['site_default_sms_gateway'],
            "site_cash_on_delivery"                      => $this->info['site_cash_on_delivery'],
            "site_non_purchase_product_maximum_quantity" => $this->info['site_non_purchase_product_maximum_quantity'],
            "site_is_return_product_price_add_to_credit" => $this->info['site_is_return_product_price_add_to_credit'],
            "site_offer_banner_text"                     => $this->info['site_offer_banner_text'] ?? null,
            ...HomepageIntro::settings($this->info),
            "site_community_link"                        => $this->info['site_community_link'] ?? null,
            "site_checkout_notice"                       => \App\Support\CheckoutNotice::text($this->info),
            "site_checkout_notice_status"                => \App\Support\CheckoutNotice::status($this->info),
            "site_receipt_footer"                        => $this->info['site_receipt_footer'] ?? null,
            // On until switched off; absent on a live site until Settings > Site is next saved.
            "site_staff_login_otp"                       => (int) ($this->info['site_staff_login_otp'] ?? \App\Enums\Activity::ENABLE),
        ];
    }
}
