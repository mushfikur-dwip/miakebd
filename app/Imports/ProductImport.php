<?php

namespace App\Imports;

use App\Models\Barcode;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Libraries\AppEnum;
use App\Support\HtmlSanitizer;
use Illuminate\Support\Str;
use App\Libraries\AppLibrary;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Concerns\ToModel;
use Maatwebsite\Excel\Concerns\Importable;
use Maatwebsite\Excel\Concerns\SkipsFailures;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\SkipsOnFailure;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Concerns\WithValidation;

class ProductImport implements ToModel, WithHeadingRow, WithValidation, SkipsOnFailure, SkipsEmptyRows
{
    use Importable, SkipsFailures;

    private ?int $defaultBrandId = null;
    private bool $defaultBrandResolved = false;

    /** Looked up once per import, not once per row. */
    private function defaultBrandId(): ?int
    {
        if (!$this->defaultBrandResolved) {
            $this->defaultBrandId = ProductBrand::defaultId();
            $this->defaultBrandResolved = true;
        }

        return $this->defaultBrandId;
    }

    public function model(array $row)
    {
        // Generate a 20-digit random SKU
        $sku = '';
        for ($i = 0; $i < 20; $i++) {
            $sku .= random_int(0, 9);
        }
        
        return new Product([
            'name'                       => $this->sanitizeInput($row['name']),
            'slug'                       => Str::slug($this->sanitizeInput($row['name'])) . rand(1, 1000),
            'sku'                        => AppLibrary::sku($sku),
            // The storefront prints this column with v-html, so a sheet's
            // description is cleaned exactly as the product form cleans it
            // (ProductRequest -> HtmlSanitizer), not just re-encoded.
            'description'                => HtmlSanitizer::clean($this->sanitizeInput($row['description'] ?? null)),
            'product_category_id'        => AppEnum::getCategoryId($row['category']),
            // The sheet has no brand column and brand is required on the form,
            // so imported rows land on the placeholder rather than becoming the
            // only brand-less products in the catalogue.
            'product_brand_id'           => $this->defaultBrandId(),
            'barcode_id'                 => Barcode::first()->id,
            'buying_price'               => $row['buying_price'] ?? 0,
            'selling_price'              => $row['selling_price'] ?? 0,
            'status'                     => AppEnum::status($row['status']),
            'can_purchasable'            => AppEnum::ask($row['purchasable']),
            'show_stock_out'             => AppEnum::ask($row['show_stock_out']),
            'refundable'                 => AppEnum::ask($row['refundable']),
            'maximum_purchase_quantity'  => $row['maximum_purchase_quantity'] ?? 1,
            'low_stock_quantity_warning' => $row['low_stock_quantity_warning'] ?? 1,
        ]);
    }

    public function rules(): array
    {
        return [
            'name' => [
                'required',
                'string',
                'max:190',
                Rule::unique("products", "name")->whereNull('deleted_at')
            ],
            'description'                => ['nullable', 'string', 'max:5000'],
            'buying_price'               => ['required'],
            'selling_price'              => ['required'],
            'status'                     => ['required', 'string'],
            'purchasable'                => ['required', 'string'],
            'show_stock_out'             => ['required', 'string'],
            'refundable'                 => ['required', 'string'],
            'maximum_purchase_quantity'  => ['required', 'numeric', 'max_digits:10'],
            'low_stock_quantity_warning' => ['required', 'numeric', 'max_digits:10'],
        ];
    }

    private function sanitizeInput($value)
    {
        return mb_convert_encoding(trim($value), 'UTF-8', 'UTF-8');
    }
}
