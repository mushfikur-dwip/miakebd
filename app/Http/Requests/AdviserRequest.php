<?php

namespace App\Http\Requests;

use App\Enums\Activity;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Admin -> AI Helper: the mascot's switch, her name and her greeting. */
class AdviserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'adviser_status'      => ['required', 'numeric', Rule::in([Activity::ENABLE, Activity::DISABLE])],
            // Shown beside her picture in the panel's header: short.
            'adviser_name_bn'     => ['required', 'string', 'max:30'],
            'adviser_name_en'     => ['required', 'string', 'max:30'],
            // Her first chat bubble.
            'adviser_greeting_bn' => ['required', 'string', 'max:200'],
            'adviser_greeting_en' => ['required', 'string', 'max:200'],
        ];
    }
}
