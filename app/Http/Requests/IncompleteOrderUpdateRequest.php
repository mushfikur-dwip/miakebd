<?php

namespace App\Http\Requests;

use App\Models\CheckoutLead;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** PATCH /incomplete-orders/{lead}: staff set status and/or note only - never the capture fields. */
class IncompleteOrderUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'integer', Rule::in([
                CheckoutLead::STATUS_NEW,
                CheckoutLead::STATUS_NO_ANSWER,
                CheckoutLead::STATUS_CALL_BACK,
                CheckoutLead::STATUS_NOT_INTERESTED,
            ])],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }
}
