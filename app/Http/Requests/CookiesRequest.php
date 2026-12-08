<?php

namespace App\Http\Requests;

use App\Enums\Activity;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CookiesRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize() : bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules() : array
    {
        return [
            'cookies_popup_status'    => ['required', 'numeric', Rule::in([Activity::ENABLE, Activity::DISABLE])],
            // Only the pop-up shows these, so they are needed only to turn it on.
            'cookies_details_page_id' => ['required_if:cookies_popup_status,' . Activity::ENABLE, 'nullable', 'numeric'],
            'cookies_summary'         => ['required_if:cookies_popup_status,' . Activity::ENABLE, 'nullable', 'string'],
        ];
    }

    public function messages() : array
    {
        return [
            'cookies_details_page_id.required_if' => trans('all.message.cookies_popup_needs_page'),
            'cookies_summary.required_if'         => trans('all.message.cookies_popup_needs_summary'),
        ];
    }
}
