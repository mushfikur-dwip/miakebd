<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\SanitizesHtml;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PageRequest extends FormRequest
{
    use SanitizesHtml;

    // Rich text shown with v-html later (App\Support\HtmlSanitizer):
    // formatting stays, scripts and event handlers go, before validation.
    protected function prepareForValidation(): void
    {
        $this->sanitizeHtmlFields(['description']);
    }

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
        return [
            'title'        => [
                'required',
                'string',
                'max:190',
                Rule::unique("pages", "title")->ignore($this->route('page.id'))
            ],
            'description'     => ['required', 'string'],
            'menu_section_id' => ['required', 'numeric'],
            'menu_template_id'     => ['nullable', 'numeric'],
            'status'          => ['required', 'numeric', 'max:24'],
            'image'           => ['nullable', 'image', 'mimes:jpg,jpeg,png', 'max:2048']
        ];
    }

    public function messages()
    {
        return [
            'menu_section_id.required' => 'The menu section field is required'
        ];
    }
}
