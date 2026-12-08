<?php

namespace App\Http\Requests;

use App\Enums\FollowUpChannel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CustomerFollowUpNoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'note'    => ['required', 'string', 'min:1', 'max:1000'],
            'channel' => ['required', 'integer', Rule::in(FollowUpChannel::ALL)],
        ];
    }
}
