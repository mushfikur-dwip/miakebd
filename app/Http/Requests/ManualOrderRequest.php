<?php

namespace App\Http\Requests;

use App\Enums\OrderType;
use App\Enums\Source;
use App\Enums\Status;
use App\Services\ManualOrderService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Online Orders -> Add Order: an order staff type in from Facebook,
 * Messenger, WhatsApp, Instagram, a phone call...
 *
 * Only what staff choose is taken from the form - the channel, the branch
 * that packs it, the customer and where it goes, the items and how many, the
 * order discount, the coupon, the delivery charge and whether it was paid. Every price
 * and the tax are worked out by ManualOrderService from the catalogue; the
 * total sent is only compared with the server's figure.
 */
class ManualOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The number as the customer's account and the order address store it
     * ("1712345678"), however it was typed - see ManualOrderService::normalisePhone().
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'phone'     => ManualOrderService::normalisePhone($this->input('phone')),
            'full_name' => trim((string) $this->input('full_name')),
            'address'   => trim((string) $this->input('address')),
            'note'      => trim((string) $this->input('note')),
        ]);
    }

    public function rules(): array
    {
        $delivery = (int) $this->input('order_type') === OrderType::DELIVERY;

        return [
            'source'               => ['required', 'integer', Rule::in(Source::MANUAL)],
            'outlet_id'            => ['required', 'integer', Rule::exists('outlets', 'id')->where('status', Status::ACTIVE)],
            'order_type'           => ['required', 'integer', Rule::in([OrderType::DELIVERY, OrderType::PICK_UP])],
            // 1 + an operator digit 3-9 + 8 digits once the leading 0 is gone:
            // the order SMS and the rider both need a number that works.
            'phone'                => ['required', 'string', 'regex:/^1[3-9][0-9]{8}$/'],
            'full_name'            => ['required', 'string', 'max:190'],
            'state'                => $delivery ? ['required', 'string', 'max:100'] : ['nullable', 'string', 'max:100'],
            // The thana of that district: the courier sorts parcels by it.
            'thana'                => $delivery
                ? ['required', 'string', 'max:100', function ($attribute, $value, $fail) {
                    if (!\App\Support\Thanas::valid($this->input('state'), $value)) {
                        $fail('Please select a thana of the chosen district.');
                    }
                }]
                : ['nullable', 'string', 'max:100'],
            'address'              => $delivery ? ['required', 'string', 'max:500'] : ['nullable', 'string', 'max:500'],
            'lines'                => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.product_id'   => ['required', 'integer', 'min:1'],
            'lines.*.variation_id' => ['nullable', 'integer', 'min:0'],
            'lines.*.quantity'     => ['required', 'integer', 'min:1', 'max:10000'],
            'discount'             => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            // The coupon the form showed; 0 or missing (a page from before coupons) = none.
            'coupon_id'            => ['nullable', 'integer', 'min:0'],
            'shipping_charge'      => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'paid'                 => ['nullable', 'boolean'],
            'note'                 => ['nullable', 'string', 'max:1000'],
            'total'                => ['required', 'numeric', 'min:0'],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.regex'       => 'Please enter a valid mobile number.',
            'state.required'    => 'Please select the district.',
            'thana.required'    => 'Please select the thana.',
            'address.required'  => 'The full address field is required.',
            'lines.required'    => 'Add at least one product.',
            'lines.min'         => 'Add at least one product.',
        ];
    }

    // The column is `state`, but every screen calls it the district.
    public function attributes(): array
    {
        return [
            'state'            => 'district',
            'full_name'        => 'name',
            'lines.*.quantity' => 'quantity',
            'source'           => 'channel',
            'outlet_id'        => 'branch',
        ];
    }
}
