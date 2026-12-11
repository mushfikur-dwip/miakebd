<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The Wishlist Box's list: which wishes, and from where. */
class WishlistBoxRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'paginate' => ['nullable', 'in:0,1'],
            'page'     => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:' . PaginateRequest::ADMIN_ALL],
            'search'   => ['nullable', 'string', 'max:100'],
            'source'   => ['nullable', 'in:all,website,staff'],
        ];
    }
}
