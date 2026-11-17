<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The storefront's own listing and search endpoint (POST
 * frontend/product/category-wise-products). It is anonymous, so junk in the
 * filters used to reach the query builder as a TypeError - an Error, which the
 * controller's catch (Exception) does not catch - and the request ended as a
 * 500 with a stack trace in laravel.log instead of the 422 every other bad
 * input on this endpoint returns.
 *
 * What the listing page really sends (ProductComponent.vue): page, paginate,
 * per_page 30, sort_by, category, the page slugs (brand_slug, type, concern,
 * origin), the typed term as `name`, the price slider, and brand/variation
 * either as a JSON string ('[]' included) or as the empty array they start as.
 */
class CategoryWiseProductRequest extends FormRequest
{
    // One page of a listing, with its media, variations and reviews. The shop
    // asks for 30; nothing legitimate asks for the whole catalogue at once.
    public const MAX_PER_PAGE = 100;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * The listing page holds brand and variation as empty arrays until the
     * shopper ticks a facet, so an empty array is a shape the shop really
     * sends: read it as "no filter" rather than answering 422.
     */
    protected function prepareForValidation(): void
    {
        $cleared = [];

        foreach (['brand', 'variation'] as $key) {
            if ($this->input($key) === []) {
                $cleared[$key] = null;
            }
        }

        if ($cleared) {
            $this->merge($cleared);
        }
    }

    public function rules(): array
    {
        return [
            'per_page'  => ['nullable', 'integer', 'min:1', 'max:' . self::MAX_PER_PAGE],
            'brand'     => ['nullable', 'string', 'max:2000'],
            'variation' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
