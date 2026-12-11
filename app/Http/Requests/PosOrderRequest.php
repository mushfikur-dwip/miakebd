<?php

namespace App\Http\Requests;

use App\Models\User;

use App\Enums\Activity;
use App\Enums\OrderType;
use App\Enums\Status;
use App\Rules\ValidJsonOrder;
use App\Enums\PosPaymentMethod;
use App\Services\PosOrderSmsNotificationBuilder;
use App\Support\PosRounding;
use App\Support\PosTenders;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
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

        $rules = [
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
            // Set by prepareForValidation(), whatever the client sent.
            'rounding'           => ['required', 'numeric'],
            'order_type'         => ['required', 'numeric'],
            'source'             => ['required', 'numeric'],
            'products'           => ['required', 'json', new ValidJsonOrder],
            'pos_payment_method' => ['required', 'integer', Rule::in([
                PosPaymentMethod::CASH, PosPaymentMethod::CARD,
                PosPaymentMethod::MOBILE_BANKING, PosPaymentMethod::OTHER,
                PosPaymentMethod::SPLIT,
            ])],
            'pos_payment_note' => $paymentMethod === PosPaymentMethod::CARD
                ? ['required', 'numeric', 'min_digits:4', 'max_digits:4']
                : (in_array($paymentMethod, [PosPaymentMethod::MOBILE_BANKING, PosPaymentMethod::OTHER], true)
                    ? ['required', 'string']
                    : ['nullable', 'string']),
            'pos_received_amount' => $paymentMethod === PosPaymentMethod::CASH
                ? ['required', 'numeric', 'gte:total', 'between:0,999999999999']
                : ['nullable', 'numeric'],
            // "E-receipt" in the payment box: this sale's receipt goes to the
            // customer by SMS (PosOrderSmsNotificationBuilder). Who it can go
            // to is checked in withValidator().
            'e_receipt'           => ['nullable', 'boolean'],
        ];

        // Paid by several methods: each part carries its own amount and
        // reference (PosTenders::rules), the summary note is written by the
        // server, and the notes handed over are checked against the cash
        // part in withValidator().
        if ($paymentMethod === PosPaymentMethod::SPLIT) {
            $rules += PosTenders::rules();
        }

        return $rules;
    }

    /**
     * The bill is rounded UP to a whole taka here, before anything is
     * checked: the cash received and the split parts must cover 56, not
     * 55.50. The till sends the exact total; `rounding` is never taken from
     * the client.
     */
    protected function prepareForValidation(): void
    {
        // A non-numeric total fails its own rule; rounding is then 0.
        $total = $this->input('total');
        $this->merge(is_numeric($total) ? PosRounding::apply((float) $total) : ['rounding' => 0]);
    }

    public function withValidator(Validator $validator): void
    {
        // An e-receipt is an SMS, so it needs somebody to send it to: a saved
        // customer with a name and a phone, never the Walking Customer. The
        // till does not offer it otherwise; this is for a till whose list of
        // customers has gone stale. Refused before the sale is made, while
        // the cashier can still pick the customer or print instead.
        if ($this->boolean('e_receipt')) {
            $validator->after(function (Validator $validator) {
                $customer = is_numeric($this->input('customer_id')) ? User::find((int) $this->input('customer_id')) : null;

                if (!PosOrderSmsNotificationBuilder::canReach($customer)) {
                    $validator->errors()->add('e_receipt', trans('all.message.pos_e_receipt_needs_customer'));
                }
            });
        }

        // What the parts of a split mean together: see PosTenders::check().
        if ((int) $this->input('pos_payment_method') === PosPaymentMethod::SPLIT) {
            $validator->after(fn(Validator $validator) => PosTenders::check(
                $validator,
                $this->input('pos_payments'),
                (float) $this->input('total'),
                $this->input('pos_received_amount')
            ));
        }
    }
    public function messages()
    {
        return [
            'pos_payment_note.required'    => request('pos_payment_method') == PosPaymentMethod::CARD ? 'Last 4 digits of card is required' : (request('pos_payment_method') == PosPaymentMethod::MOBILE_BANKING ? 'Transaction ID field is required' : 'Payment note field is required'),
            'pos_received_amount.required' => 'The received amount field is required'
        ];
    }
}
