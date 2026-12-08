<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The token in the URL is the authority for /rate/{order}/{token} (see
 * App\Support\ReviewLink), not a logged-in session, so this never checks who
 * is asking. The star, text and photo rules are ProductReviewRequest's;
 * whether the product was on the order is checked by RateLinkController.
 */
class RateLinkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'product_id' => ['required', 'integer'],
            'star'       => ['required', 'integer', 'between:1,5'],
            'review'     => ['nullable', 'string', 'max:5000'],
            'images'     => ['nullable', 'array', 'max:5'],
            'images.*'   => ['image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ];
    }
}
