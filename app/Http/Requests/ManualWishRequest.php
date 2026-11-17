<?php

namespace App\Http\Requests;

use App\Enums\Role as EnumRole;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A wish staff note down by hand in the Wishlist Box.
 *
 * The customer and the product are each either picked from the list (an id)
 * or typed by hand (a name): the customer may have no account, and the
 * product may be one the shop does not stock.
 */
class ManualWishRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The names and the note are shown as plain text and may be read out or
     * sent on, so markup typed or pasted into them is dropped before anything
     * else looks at them.
     */
    protected function prepareForValidation(): void
    {
        $clean = [];

        foreach (['customer_name', 'product_name', 'note'] as $field) {
            if (is_string($this->input($field))) {
                $clean[$field] = trim(strip_tags($this->input($field)));
            }
        }

        $this->merge($clean);
    }

    public function rules(): array
    {
        return [
            'user_id'        => ['nullable', 'integer'],
            'customer_name'  => ['nullable', 'required_without:user_id', 'string', 'max:190'],
            'customer_phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+\-\s]*$/'],
            'product_id'     => ['nullable', 'integer', Rule::exists('products', 'id')->whereNull('deleted_at')],
            'product_name'   => ['nullable', 'required_without:product_id', 'string', 'max:190'],
            'note'           => ['nullable', 'string', 'max:500'],
        ];
    }

    /** Said the way the form is used: each box is typed in, or picked from its list. */
    public function messages(): array
    {
        return [
            'customer_name.required_without' => "Type the customer's name, or pick one from the list.",
            'product_name.required_without'  => 'Type the product, or pick one from the list.',
            'customer_phone.regex'           => 'A phone number is digits only.',
            'product_id.exists'              => 'The selected product was not found.',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if (!$this->filled('user_id') || $validator->errors()->has('user_id')) {
                return;
            }

            // A wish belongs to a customer. Staff and the owner are users too,
            // and must not be picked through a crafted request.
            if (!User::role(EnumRole::CUSTOMER)->whereKey((int) $this->input('user_id'))->exists()) {
                $validator->errors()->add('user_id', 'The selected customer was not found.');
            }
        });
    }
}
