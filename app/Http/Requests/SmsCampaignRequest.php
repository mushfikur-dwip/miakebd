<?php

namespace App\Http\Requests;

use App\Enums\SmsAudience;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SmsCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'title'   => ['nullable', 'string', 'max:190'],
            // A long message is billed as several SMS parts, so the cap keeps a
            // pasted essay from quietly costing five times what was expected.
            'message'  => ['required', 'string', 'max:800'],
            // Missing means "all", same as an old campaign row with no column -
            // the page does not have to send it explicitly for the default case.
            'audience' => ['nullable', 'string', Rule::in(SmsAudience::LIST)],
        ];
    }
}
