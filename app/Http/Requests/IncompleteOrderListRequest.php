<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The Incomplete Orders list: which tab, matched by name or phone, one page at a time. */
class IncompleteOrderListRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'tab'      => ['nullable', Rule::in(['open', 'ordered', 'closed', 'all'])],
            'search'   => ['nullable', 'string', 'max:60'],
            'page'     => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
