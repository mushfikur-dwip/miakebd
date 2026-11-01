<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ProductReviewRequest extends FormRequest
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
        // 'images[]' as a rule key never matched anything: PHP files the
        // browser's images[] fields under `images`, so every upload skipped
        // validation. An .html or .svg "photo" was then served from this
        // origin by /storage - stored XSS that could read the admin's token
        // out of localStorage. The array and its members are validated now.
        //
        // star was unbounded (and 0 was accepted), so one review could carry
        // 1000 stars, or none, and drag a product's average wherever it
        // liked. A star is now required, 1-5; the write-up is optional - a
        // shopper who just wants to leave a rating shouldn't be blocked.
        return [
            'product_id' => ['required', 'numeric', 'exists:products,id'],
            'star'       => ['required', 'integer', 'between:1,5'],
            'review'     => ['nullable', 'string', 'max:5000'],
            'images'     => ['nullable', 'array', 'max:5'],
            'images.*'   => ['image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ];
    }
}
