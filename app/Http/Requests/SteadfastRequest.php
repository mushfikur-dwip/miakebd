<?php

namespace App\Http\Requests;

use App\Enums\Ask;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SteadfastRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'steadfast_status'     => ['required', 'numeric', Rule::in([Ask::YES, Ask::NO])],
            // Left empty, a key stays as it was saved: the page never gets
            // the saved keys back, so it cannot send them again.
            'steadfast_api_key'    => ['nullable', 'string', 'max:255'],
            'steadfast_secret_key' => ['nullable', 'string', 'max:255'],
        ];
    }
}
