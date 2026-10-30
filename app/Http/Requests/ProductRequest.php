<?php

namespace App\Http\Requests;

use App\Enums\Ask;
use App\Models\ProductVariation;
use App\Rules\IniAmount;
use App\Http\Requests\Concerns\SanitizesHtml;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProductRequest extends FormRequest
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
            'name'                       => [
                'required',
                'string',
                'max:190',
                Rule::unique("products", "name")->whereNull('deleted_at')->ignore($this->route('product.id'))
            ],
            'sku'                        => [
                'required',
                'numeric',
                'max_digits:20',
                // Unique among products that still exist. A deleted product
                // used to keep its SKU (the barcode) forever, so a product
                // that was deleted could never be added again (owner,
                // 2026-10-24). ProductService::releaseSkuFromDeleted() moves
                // a deleted product's SKU aside before the save, so the
                // database's own unique index is still satisfied.
                Rule::unique("products", "sku")->whereNull('deleted_at')->ignore($this->route('product.id'))
            ],
            'product_category_id'        => ['required', 'numeric', 'not_in:0', 'exists:product_categories,id'],
            'barcode_id'                 => ['required', 'numeric', 'not_in:0', 'exists:barcodes,id'],
            'buying_price'               => ['required', new IniAmount()],
            'selling_price'              => ['required', new IniAmount()],
            'tax_id'                     => ['nullable', 'array'],
            'tax_id.*'                   => ['required', 'integer', 'max_digits:10', 'exists:taxes,id'],
            'product_brand_id'           => ['required', 'numeric', 'max_digits:10', 'exists:product_brands,id'],
            'status'                     => ['required', 'numeric', 'max:24'],
            'can_purchasable'            => ['required', 'numeric', 'max:24'],
            // POS only. Optional: anything that does not send it keeps the
            // product public, which is what every existing product is.
            'pos_only'                   => ['nullable', 'numeric', 'in:' . Ask::YES . ',' . Ask::NO],
            'show_stock_out'             => ['required', 'numeric', 'max:24'],
            'refundable'                 => ['required', 'numeric', 'max:24'],
            'maximum_purchase_quantity'  => ['required', 'numeric', 'max_digits:10'],
            'low_stock_quantity_warning' => ['required', 'numeric', 'max_digits:10'],
            'unit_id'                    => ['required', 'numeric', 'not_in:0', 'exists:units,id'],
            'weight'                     => ['nullable', 'string', 'max:100'],
            'warranty'                   => ['nullable', 'string', 'max:100'],
            'description'                => ['nullable', 'string', 'max:5000'],
            'tags'                       => ['nullable', 'json'],
            'search_terms'               => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function attributes(): array
    {
        return [
            'product_category_id' => strtolower(trans('all.label.product_category_id')),
            'product_brand_id'    => strtolower(trans('all.label.product_brand_id')),
            'barcode_id'          => strtolower(trans('all.label.barcode_id')),
            'unit_id'             => strtolower(trans('all.label.unit_id')),
            'tax_id'              => strtolower(trans('all.label.tax_id')),
            'tax_id.*'            => strtolower(trans('all.label.tax_id')),
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $sku = ProductVariation::where('sku', $this->sku)->first();
            if ($sku) {
                $validator->getMessageBag()->add('sku', trans('all.message.sku_exist'));
            }
        });
    }
}
