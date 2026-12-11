<?php

namespace App\Http\Requests;

use App\Enums\Ask;
use App\Models\Product;
use App\Models\ProductAttributeOption;
use App\Models\ProductVariation;
use App\Rules\IniAmount;
use App\Http\Requests\Concerns\SanitizesHtml;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProductRequest extends FormRequest
{
    use SanitizesHtml;

    /**
     * The most variants one Add Product save may carry. Every sellable one
     * gets a barcode picture written in the same request.
     */
    public const MAX_VARIATIONS = 100;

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
        ] + $this->variationRules();
    }

    /**
     * The variants ticked on the Add Product form (owner, 2026-12-11): one
     * row per combination, [options => [option ids], price, sku or empty].
     * Create only - an edit has no variant builder, so a list sent with one
     * is not validated, not returned by validated() and changes nothing.
     * What the rows mean together is checked in checkVariations().
     */
    private function variationRules(): array
    {
        if (!$this->creating()) {
            return [];
        }

        return [
            'variations'             => ['nullable', 'array', 'max:' . self::MAX_VARIATIONS],
            'variations.*.options'   => ['required', 'array', 'max:10'],
            'variations.*.options.*' => ['required', 'integer'],
            'variations.*.price'     => ['required', new IniAmount()],
            'variations.*.sku'       => ['nullable', 'numeric', 'max_digits:20'],
        ];
    }

    private function creating(): bool
    {
        return $this->route('product') === null;
    }

    public function messages(): array
    {
        return [
            'variations.max' => trans('all.message.variant_too_many', ['max' => self::MAX_VARIATIONS]),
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
            // ":position" is filled in by the validator (row 0 is variant 1),
            // so a refused row says which variant it is.
            'variations.*.options'   => trans('all.message.variant_options_field'),
            'variations.*.options.*' => trans('all.message.variant_options_field'),
            'variations.*.price'     => trans('all.message.variant_price_field'),
            'variations.*.sku'       => trans('all.message.variant_sku_field'),
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $sku = ProductVariation::where('sku', $this->sku)->first();
            if ($sku) {
                $validator->getMessageBag()->add('sku', trans('all.message.sku_exist'));
            }

            if ($this->creating()) {
                $this->checkVariations($validator);
            }
        });
    }

    /**
     * What the variant rows must be together, which no per-field rule can say:
     * real options, one per type in a row, the same types in every row (all
     * sizes, or all size + colour - a mix would leave a size that is sellable
     * by itself and also a step towards a colour), no combination twice, and
     * no SKU that is already somebody's.
     */
    private function checkVariations($validator): void
    {
        $rows = $this->input('variations');
        if (!is_array($rows) || !count($rows) || count($rows) > self::MAX_VARIATIONS) {
            return;
        }

        $isId    = fn ($value) => is_scalar($value) && ctype_digit((string) $value);
        $options = fn ($row) => is_array($row) && is_array($row['options'] ?? null) ? array_values($row['options']) : [];
        $skuOf   = fn ($row) => is_array($row) && is_scalar($row['sku'] ?? null) ? trim((string) $row['sku']) : '';

        $ids = [];
        foreach ($rows as $row) {
            foreach ($options($row) as $id) {
                if ($isId($id)) {
                    $ids[] = (int) $id;
                }
            }
        }
        $typeOf = ProductAttributeOption::whereIn('id', array_unique($ids))->pluck('product_attribute_id', 'id');

        $typed = array_values(array_unique(array_filter(array_map($skuOf, $rows), fn ($sku) => $sku !== '')));
        $taken = !count($typed) ? [] : array_flip(array_map('strval', array_merge(
            Product::whereIn('sku', $typed)->pluck('sku')->all(),
            ProductVariation::whereIn('sku', $typed)->pluck('sku')->all()
        )));

        $position = 0;
        $types    = null;
        $seen     = [];
        $skus     = [];
        foreach ($rows as $index => $row) {
            $position++;
            $fail = fn (string $field, string $message) => $validator->errors()
                ->add('variations.' . $index . '.' . $field, trans('all.message.' . $message, ['position' => $position]));

            $chosen = $options($row);
            if (count($chosen)) {
                $rowTypes = [];
                foreach ($chosen as $id) {
                    if (!$isId($id) || !isset($typeOf[(int) $id])) {
                        $rowTypes = null;
                        break;
                    }
                    $rowTypes[] = (int) $typeOf[(int) $id];
                }

                if ($rowTypes === null) {
                    $fail('options', 'variant_option_missing');
                } elseif (count(array_unique($rowTypes)) !== count($rowTypes)) {
                    $fail('options', 'variant_option_same_type');
                } else {
                    sort($rowTypes);
                    $types ??= $rowTypes;
                    $combination = array_map('intval', $chosen);
                    sort($combination);
                    $combination = implode('-', $combination);

                    if ($rowTypes !== $types) {
                        $fail('options', 'variant_types_differ');
                    } elseif (isset($seen[$combination])) {
                        $fail('options', 'variant_repeated');
                    }
                    $seen[$combination] = true;
                }
            }

            $sku = $skuOf($row);
            if ($sku !== '') {
                if ($sku === trim((string) $this->input('sku'))) {
                    $fail('sku', 'variant_sku_is_product');
                } elseif (isset($skus[$sku])) {
                    $fail('sku', 'variant_sku_repeated');
                } elseif (isset($taken[$sku])) {
                    $fail('sku', 'variant_sku_taken');
                }
                $skus[$sku] = true;
            }
        }
    }
}
