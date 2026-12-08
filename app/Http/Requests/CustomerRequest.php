<?php

namespace App\Http\Requests;

use App\Enums\Ask;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The admin Customers page's add and edit form.
 *
 * A customer needs an email or a phone, not both: most of the shop's
 * customers have no email, and the storefront signs them in by phone
 * (SignupRequest and LoginController draw the same line). The old form
 * demanded an email, so a customer the till had saved could not even be
 * renamed here without inventing one.
 *
 * Uniqueness is judged against real accounts only. Guest checkout leaves a
 * guest row per order on the same phone and the till writes guest rows too,
 * so a registered customer's number is almost always on other rows as well -
 * the old rule refused to save such a customer at all. A guest row itself is
 * not an account (nothing signs in with it), so it is not held to uniqueness;
 * and a deleted account frees its email and phone.
 */
class CustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $target   = $this->route('customer');
        $editing  = $target?->id;
        $guestRow = $target !== null && (int) $target->is_guest === Ask::YES;
        $accounts = fn ($query) => $query->where('is_guest', Ask::NO)->whereNull('deleted_at');

        return [
            'name'                  => ['required', 'string', 'max:190'],
            'email'                 => array_filter([
                $this->filled('phone') ? 'nullable' : 'required',
                'email',
                'max:190',
                $guestRow ? null : Rule::unique('users', 'email')->where($accounts)->ignore($editing),
            ]),
            'phone'                 => array_filter([
                $this->filled('email') ? 'nullable' : 'required',
                'string',
                'max:20',
                $guestRow ? null : Rule::unique('users', 'phone')->where($accounts)->ignore($editing),
            ]),
            'country_code'          => ['required', 'string', 'max:20'],
            'password'              => [$editing ? 'nullable' : 'required', 'string', 'min:6'],
            'password_confirmation' => [$editing ? 'nullable' : 'required', 'string', 'min:6', 'same:password'],
            'username'              => ['nullable', 'max:190', Rule::unique('users', 'username')->ignore($editing)],
            'device_token'          => ['nullable', 'string'],
            'web_token'             => ['nullable', 'string'],
            'status'                => ['required', 'numeric', 'max:24'],
        ];
    }

    public function messages(): array
    {
        return [
            'password_confirmation.same' => 'Password confirmation does not match.',
        ];
    }
}
