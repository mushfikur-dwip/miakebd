<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use App\Rules\SafeLink;

class SiteRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {
        return [
            'site_date_format'                            => ['required', 'string', 'max:190'],
            'site_time_format'                            => ['required', 'string', 'max:190'],
            'site_default_timezone'                       => ['required', 'string', 'max:190'],
            'site_default_currency'                       => ['required', 'numeric'],
            'site_currency_position'                      => ['required', 'numeric'],
            'site_digit_after_decimal_point'              => ['required', 'numeric', 'max:6'],
            'site_email_verification'                     => ['required', 'numeric'],
            'site_phone_verification'                     => ['required', 'numeric'],
            'site_default_language'                       => ['required', 'numeric'],
            'site_language_switch'                        => ['required', 'numeric'],
            'site_app_debug'                              => ['required', 'numeric'],
            'site_auto_update'                            => ['nullable', 'numeric'],
            'site_android_app_link'                       => ['nullable', 'string', 'max:190'],
            'site_ios_app_link'                           => ['nullable', 'string', 'max:190'],
            'site_copyright'                              => ['required', 'string', 'max:190'],
            'site_online_payment_gateway'                 => ['required', 'numeric'],
            'site_default_sms_gateway'                    => ['nullable', 'numeric'],
            'site_cash_on_delivery'                       => ['required', 'numeric'],
            'site_non_purchase_product_maximum_quantity'  => ['required', 'numeric'],
            'site_is_return_product_price_add_to_credit' => ['required', 'numeric'],
            'site_offer_banner_text'                      => ['nullable', 'string', 'max:500'],
            'site_homepage_label'                         => ['nullable', 'string', 'max:160'],
            'site_homepage_title'                         => ['nullable', 'string', 'max:255'],
            'site_homepage_description'                   => ['nullable', 'string', 'max:1000'],
            // Rendered into an href in the site header - see SafeLink.
            'site_community_link'                         => ['nullable', 'string', 'max:190', new SafeLink],
            // Shown above the checkout form. Bangla runs ~3 bytes per character
            // in UTF-8, so max is generous enough for a two-sentence notice.
            'site_checkout_notice'                        => ['nullable', 'string', 'max:1000'],
            'site_checkout_notice_status'                 => ['nullable', 'numeric'],
            // Printed under "Thank You" on POS receipts: a return policy, a
            // hotline, a Facebook page. Line breaks are kept.
            'site_receipt_footer'                         => ['nullable', 'string', 'max:500'],
            // Staff sign-ins ask for a one-time code on a new device - see
            // App\Support\StaffLoginOtp. Absent means on.
            'site_staff_login_otp'                        => ['nullable', 'numeric', 'in:' . \App\Enums\Activity::ENABLE . ',' . \App\Enums\Activity::DISABLE],
        ];
    }
}
