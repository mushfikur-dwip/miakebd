<?php

namespace App\Http\Requests;

use App\Models\User;

use App\Enums\Activity;
use App\Enums\OrderType;
use App\Enums\Status;
use App\Rules\ValidJsonOrder;
use App\Enums\PosPaymentMethod;
use Illuminate\Validation\Rule;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Http\FormRequest;

class PosOrderRequest extends FormRequest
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
        // Form submissions encode this as a string; compare the numeric value
        // so they receive the same cash/reference checks as JSON requests.
        $paymentMethod = (int) $this->input('pos_payment_method');

        return [
            'customer_id'        => ['required', 'numeric'],
            // The employee the sale is credited to. Optional, so API clients that
            // predate it keep working; when sent it must be an active employee -
            // never a customer or an admin - or the Employees figures would lie.
            'sales_by_id'        => ['nullable', 'integer', function ($attribute, $value, $fail) {
                if (!User::employees()->where('status', Status::ACTIVE)->whereKey($value)->exists()) {
                    $fail(trans('validation.exists', ['attribute' => 'sale by']));
                    return;
                }
                // Credited at the branch of the sale: someone assigned to other
                // branches only cannot be (see User::scopeWorksAt).
                $outletId = (int) $this->input('outlet_id');
                if ($outletId > 0 && !User::whereKey($value)->worksAt([$outletId])->exists()) {
                    $fail(trans('all.message.sales_by_not_in_branch'));
                }
            }],
            'outlet_id'          => ['required', 'numeric', Rule::exists('outlets', 'id')->where('status', Status::ACTIVE)],
            'subtotal'           => ['required', 'numeric'],
            'discount'           => ['nullable', 'numeric'],
            'tax'                => ['required', 'numeric'],
            'total'              => ['required', 'numeric'],
            'order_type'         => ['required', 'numeric'],
            'source'             => ['required', 'numeric'],
            'products'           => ['required', 'json', new ValidJsonOrder],
            'pos_payment_method' => ['required', 'integer', Rule::in([
                PosPaymentMethod::CASH, PosPaymentMethod::CARD,
                PosPaymentMethod::MOBILE_BANKING, PosPaymentMethod::OTHER,
            ])],
            'pos_payment_note' => $paymentMethod === PosPaymentMethod::CARD
                ? ['required', 'numeric', 'min_digits:4', 'max_digits:4']
                : (in_array($paymentMethod, [PosPaymentMethod::MOBILE_BANKING, PosPaymentMethod::OTHER], true)
                    ? ['required', 'string']
                    : ['nullable', 'string']),
            'pos_received_amount' => $paymentMethod === PosPaymentMethod::CASH
                ? ['required', 'numeric', 'gte:total', 'between:0,999999999999']
                : ['nullable', 'numeric'],
        ];
    }
    public function messages()
    {
        return [
            'pos_payment_note.required'    => request('pos_payment_method') == PosPaymentMethod::CARD ? 'Last 4 digits of card is required' : (request('pos_payment_method') == PosPaymentMethod::MOBILE_BANKING ? 'Transaction ID field is required' : 'Payment note field is required'),
            'pos_received_amount.required' => 'The received amount field is required'
        ];
    }
}
