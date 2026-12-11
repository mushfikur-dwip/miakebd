<?php

namespace App\Services;


use Exception;
use App\Models\Product;
use App\Enums\BarcodeType;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use App\Libraries\AppLibrary;
use App\Models\ProductVariation;
use App\Models\ProductAttributeOption;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Http\Requests\PaginateRequest;
use Picqer\Barcode\BarcodeGeneratorJPG;
use Picqer\Barcode\Exceptions\InvalidCheckDigitException;
use App\Libraries\QueryExceptionLibrary;
use App\Http\Requests\ProductVariationRequest;

class ProductVariationService
{
    public object $productVariation;
    protected array $productVariationFilter = [
        'product_attribute_id',
        'product_attribute_option_id',
        'price',
        'sku',
        'parent_id',
        'order'
    ];

    private function variationChild($arrays, $filters): void
    {
        if (count($arrays)) {
            foreach ($arrays as $array) {
                $array->selected = in_array($array->id, $filters);
                $this->variationChild($array->children, $filters);
            }
        }
    }

    private function filterChild(&$arrays, $variations): void
    {
        if (count($variations)) {
            foreach ($variations as $variation) {
                $arrays[] = $variation->id;
                if (count($variation->children) > 0) {
                    $this->filterChild($arrays, $variation->children);
                }
            }
        }
    }

    public function treeWithSelected(Request $request, Product $product)
    {
        $filters = [];
        $this->filterChild($filters, ProductVariation::find($request->id)->bloodline()->get()->toTree());

        $variations = ProductVariation::with(['productAttribute', 'productAttributeOption'])->where([
            'product_id' => $product->id
        ])->tree()->get()->toTree();

        if ($variations) {
            $this->variationChild($variations, $filters);
        }

        return $variations;
    }

    public function tree(Request $request, Product $product)
    {
        if ($request->id) {
            return ProductVariation::find($request->id)->bloodline()->get()->toTree();
        } else {
            return ProductVariation::with(['productAttribute', 'productAttributeOption'])->where(
                ['product_id' => $product->id]
            )->tree()->get()->toTree();
        }
    }

    public function singleTree(Product $product)
    {
        $productVariations = ProductVariation::with('media')->where('product_id', $product->id)->where('sku', '!=', null)->orderBy('parent_id', 'asc')->get();
        if (count($productVariations)) {
            foreach ($productVariations as $productVariation) {
                $productVariation->options = $this->nested(ProductVariation::find($productVariation->id)->ancestorsAndSelf->load('productAttribute', 'productAttributeOption')->reverse());
            }
        }

        return $productVariations;
    }

    private function nested($variations): array
    {
        $array = [];
        if (count($variations)) {
            foreach ($variations as $variation) {
                $array[$variation->productAttribute?->name] = $variation->productAttributeOption?->name;
            }
        }
        return $array;
    }


    /**
     * @throws Exception
     */
    public function initialVariation(Product $product, $outletId = null)
    {
        try {
            $variations = $product->variations;
            if (count($variations)) {
                $variations = $product->variations()
                    ->with(['productAttribute:id,name', 'productAttributeOption:id,name', 'product:id,offer_start_date,offer_end_date,discount,show_stock_out,can_purchasable,maximum_purchase_quantity'])
                    ->get();

                $variations->each(function ($variation) use ($outletId) {
                    $variation->stock_items_sum_quantity = $variation->stockItems()
                        ->when(!blank($outletId), fn($query) => $query->where('outlet_id', $outletId))
                        ->selectRaw('SUM(quantity) as stock_items_sum_quantity')
                        ->value('stock_items_sum_quantity');
                });

                return $variations->groupBy('product_attribute_id')->first();
            }
            return $variations;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function childrenVariation(ProductVariation $productVariation, $outletId = null): \Illuminate\Database\Eloquent\Collection
    {
        try {
            return $productVariation->children()->with(['productAttribute:id,name', 'productAttributeOption:id,name', 'product:id,offer_start_date,offer_end_date,discount,show_stock_out,can_purchasable,maximum_purchase_quantity'])->withStockQuantity($outletId)->get();
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function allVariation(Product $product)
    {
        return ProductVariation::tree()->depthFirst()->where('product_id', $product->id)->withSum('stockItems', 'quantity')->get()->toTree();
    }

    /**
     * @throws Exception
     */
    public function ancestorsAndSelf(ProductVariation $productVariation)
    {
        try {
            return $productVariation->ancestorsAndSelf->load('productAttribute', 'productAttributeOption')->reverse();
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    public function ancestorsAndSelfId(ProductVariation $productVariation)
    {
        try {
            $productVariations = $productVariation->ancestorsAndSelf->reverse();
            if (count($productVariations)) {
                return $productVariation->ancestorsAndSelf->reverse()->pluck('id')->toArray();
            }
            return [];
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function ancestorsToString(ProductVariation $productVariation): string
    {
        try {
            $string = '';
            $arrays = $this->ancestorsAndSelf($productVariation);
            if (count($arrays)) {
                $i = 1;
                foreach ($arrays as $array) {
                    if (isset($array['productAttributeOption']['name'])) {
                        $string .= Str::ucfirst($array['productAttributeOption']['name']) . ($i != count($arrays) ? ' | ' : '');
                    }
                    $i++;
                }
            }
            return $string;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }


    /**
     * @throws Exception
     */
    public function list(PaginateRequest $request, Product $product)
    {
        try {
            $requests    = $request->all();
            $method      = $request->get('paginate', 0) == 1 ? 'paginate' : 'get';
            $methodValue = $request->get('paginate', 0) == 1 ? $request->get('per_page', 10) : '*';
            $orderColumn = $request->get('order_column') ?? 'id';
            $orderType   = $request->get('order_type') ?? 'desc';

            return ProductVariation::with(['product', 'productAttribute', 'productAttributeOption'])->where([
                'product_id' => $product->id
            ])->where(function ($query) use ($requests) {
                foreach ($requests as $key => $request) {
                    if (in_array($key, $this->productVariationFilter)) {
                        $query->where($key, 'like', '%' . $request . '%');
                    }
                }
            })->orderBy($orderColumn, $orderType)->$method(
                $methodValue
            );
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function store(ProductVariationRequest $request, Product $product): object
    {
        try {
            DB::transaction(function () use ($request, $product) {
                $variations = json_decode($request->attribute);

                if (is_array($variations)) {
                    $this->productVariation = collect($this->saveCombination($product, $variations));
                    $this->syncLowestPrice($product);
                }
            });
            return $this->productVariation;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            DB::rollBack();
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * Every combination ticked on the Add Product form (owner, 2026-12-11),
     * written inside the product's own transaction by ProductService::store().
     *
     * $rows is what ProductRequest has already checked:
     * [['options' => [option ids], 'price' => .., 'sku' => .. or empty]].
     * Each row goes through saveCombination(), the step the Variations pop-up
     * uses, so the till, the website and the stock pages read these rows the
     * way they read every older variant. The types are laid out by attribute
     * id - the order the pop-up has always sent them in - so a variant added
     * later from the Variations tab joins the same tree.
     */
    public function storeMany(Product $product, array $rows): void
    {
        if (!count($rows)) {
            return;
        }

        $typeOf = ProductAttributeOption::whereIn('id', collect($rows)->pluck('options')->flatten()->unique()->values())
            ->pluck('product_attribute_id', 'id');

        foreach ($rows as $row) {
            $sku    = filled($row['sku'] ?? null) ? (string) $row['sku'] : $this->freshSku();
            $levels = collect($row['options'])
                ->map(fn ($id) => (int) $id)
                ->sortBy(fn ($id) => $typeOf[$id])
                ->map(fn ($id) => (object) [
                    'product_attribute_id'        => $typeOf[$id],
                    'product_attribute_option_id' => $id,
                    'price'                       => $row['price'],
                    'sku'                         => $sku,
                ])->values()->all();

            $this->saveCombination($product, $levels);
        }

        $this->syncLowestPrice($product);
    }

    /**
     * Writes one sellable combination and returns the rows on its path.
     *
     * $variations is the pop-up's own list, one entry per type from the first
     * choice to the last (Size, then Color), each carrying the combination's
     * price and SKU. Only the last row is sellable and keeps the SKU; the
     * rows above it are the steps a shopper takes to reach it.
     */
    private function saveCombination(Product $product, array $variations): array
    {
        $order           = 1;
        $parentId        = null;
        $collection      = [];
        $variationsCount = (count($variations) - 1);

        foreach ($variations as $key => $variation) {
            $productVariationExistCheck = ProductVariation::where([
                'product_id'                  => $product->id,
                'product_attribute_id'        => $variation->product_attribute_id,
                'product_attribute_option_id' => $variation->product_attribute_option_id,
                'parent_id'                   => $parentId
            ])->orderBy('id', 'desc')->first();

            $productVariationOrderCheck = ProductVariation::where([
                'product_id'           => $product->id,
                'product_attribute_id' => $variation->product_attribute_id,
            ])->orderBy('id', 'desc')->first();

            if ($productVariationOrderCheck) {
                $order = $productVariationOrderCheck->order + 1;
            }

            if ($productVariationExistCheck) {
                $productVariationExistCheck->update(['price' => $variation->price]);
                if ($key != $variationsCount) {
                    $productVariationExistCheck->update(['sku' => null]);
                }

                $parentId     = $productVariationExistCheck->id;
                $collection[] = $productVariationExistCheck;
                continue;
            }

            $productVariationArray = [
                'product_id'                  => $product->id,
                'product_attribute_id'        => $variation->product_attribute_id,
                'product_attribute_option_id' => $variation->product_attribute_option_id,
                'price'                       => $variation->price,
                'sku'                         => ($key == $variationsCount ? $variation->sku : null),
                'parent_id'                   => $parentId,
                'order'                       => $order
            ];
            $productVariation      = ProductVariation::create($productVariationArray);
            $parentId              = $productVariation->id;
            $collection[]          = $productVariation;

            if ($key == $variationsCount) {
                $barcode = $this->barcodeImage($product, (string) $variation->sku);

                if ($barcode) {
                    $tempFilePath = storage_path('app/public/barcode.jpg');
                    file_put_contents($tempFilePath, $barcode);
                    $productVariation->addMedia($tempFilePath)->toMediaCollection('product-variation-barcode');
                }
            }
        }

        return $collection;
    }

    /** The website lists a product with variants from its cheapest one. */
    private function syncLowestPrice(Product $product): void
    {
        $checkMinPrice = ProductVariation::where('product_id', $product->id)->min('price');
        if ($checkMinPrice) {
            $productData                  = Product::find($product->id);
            $productData->variation_price = $checkMinPrice;
            $productData->save();
        }
    }

    /** A 20-digit SKU no product or variation holds, as the form's shuffle button gives. */
    private function freshSku(): string
    {
        $sku = '';
        for ($i = 0; $i < 20; $i++) {
            $sku .= random_int(0, 9);
        }

        return (string) AppLibrary::sku($sku);
    }

    /**
     * The barcode picture for a variant's SKU, or null when the product's
     * barcode type has no picture.
     *
     * A number that carries its own check digit (a real 13-digit EAN, a
     * 12-digit UPC) is drawn as it is. Any other length is drawn from its last
     * 12 / 11 digits, the way ProductService draws the product's own barcode.
     * The whole SKU used to be handed over: with the 20-digit automatic SKU
     * the drawer read digit 13 as a check digit and refused nine numbers in
     * ten, so the Variations pop-up could not save at all (found 2026-12-11).
     */
    private function barcodeImage(Product $product, string $sku): ?string
    {
        $types = [
            BarcodeType::EAN_13 => [BarcodeGeneratorJPG::TYPE_EAN_13, 12],
            BarcodeType::UPC_A  => [BarcodeGeneratorJPG::TYPE_UPC_A, 11],
        ];
        if (!isset($types[(int) $product->barcode_id])) {
            return null;
        }

        [$type, $digits] = $types[(int) $product->barcode_id];
        $generator       = new BarcodeGeneratorJPG();

        if (strlen($sku) === $digits + 1) {
            try {
                return $generator->getBarcode($sku, $type);
            } catch (InvalidCheckDigitException $exception) {
                // Not a real EAN / UPC number: drawn like any other SKU below.
            }
        }

        return $generator->getBarcode(str_pad(substr($sku, -$digits), $digits, '0', STR_PAD_LEFT), $type);
    }


    private function recursiveDelete($variation): void
    {
        if ($variation->sku == null && count($variation->children) == 0) {
            $productId = $variation->product_id;
            $variation->delete();

            $treeVariations = ProductVariation::where(['product_id' => $productId])->tree()->get()->toTree();
            foreach ($treeVariations as $treeVariation) {
                $this->recursiveDelete($treeVariation);
            }
        }
    }


    /**
     * @throws Exception
     */
    public function update(ProductVariationRequest $request, Product $product, ProductVariation $productVariation): object
    {
        try {
            DB::transaction(function () use ($request, $product, $productVariation) {
                $order           = 1;
                $parentId        = null;
                $collection      = [];
                $variations      = json_decode($request->attribute);
                $variationsCount = (count($variations) - 1);

                if (is_array($variations)) {
                    $oldProductVariationsCount = ProductVariation::find($productVariation->id)->bloodline()->get()->count();

                    foreach ($variations as $key => $variation) {
                        $productVariationExistCheck = ProductVariation::where([
                            'product_id'                  => $product->id,
                            'product_attribute_id'        => $variation->product_attribute_id,
                            'product_attribute_option_id' => $variation->product_attribute_option_id,
                            'parent_id'                   => $parentId
                        ])->orderBy('id', 'desc')->first();

                        $productVariationOrderCheck = ProductVariation::where([
                            'product_id'           => $product->id,
                            'product_attribute_id' => $variation->product_attribute_id,
                        ])->orderBy('id', 'desc')->first();

                        if ($productVariationOrderCheck) {
                            $order = $productVariationOrderCheck->order + 1;
                        }

                        if ($productVariationExistCheck) {
                            $productVariationExistCheck->update(['price' => $variation->price]);

                            if ($key != $variationsCount) {
                                $productVariationExistCheck->update(['sku' => null]);
                            } else {
                                $productVariationExistCheck->update(['sku' => $variation->sku]);

                                $barcode = $this->barcodeImage($product, (string) $variation->sku);

                                if ($barcode) {
                                    $tempFilePath = storage_path('app/public/barcode.jpg');
                                    file_put_contents($tempFilePath, $barcode);
                                    $productVariation->clearMediaCollection('product-variation-barcode');
                                    $productVariationExistCheck->addMedia($tempFilePath)->toMediaCollection('product-variation-barcode');
                                }
                            }

                            $parentId     = $productVariationExistCheck->id;
                            $collection[] = $productVariationExistCheck;
                            continue;
                        } else {
                            if ($key == $variationsCount && ($variationsCount + 1) == $oldProductVariationsCount) {
                                $productVariation->update([
                                    'product_attribute_id'        => $variation->product_attribute_id,
                                    'product_attribute_option_id' => $variation->product_attribute_option_id,
                                    'price'                       => $variation->price,
                                    'parent_id'                   => $parentId,
                                    'order'                       => $order,
                                    'sku'                         => $variation->sku
                                ]);
                                $collection[] = $productVariation;
                                continue;
                            }
                        }

                        // Generate a 20-digit random SKU
                        $sku = '';
                        for ($i = 0; $i < 20; $i++) {
                            $sku .= random_int(0, 9);
                        }
                        $sku = AppLibrary::sku($sku);
                        $createProductVariation = ProductVariation::create([
                            'product_id'                  => $product->id,
                            'product_attribute_id'        => $variation->product_attribute_id,
                            'product_attribute_option_id' => $variation->product_attribute_option_id,
                            'price'                       => $variation->price,
                            'sku'                         => ($key == $variationsCount ? $sku : null),
                            'parent_id'                   => $parentId,
                            'order'                       => $order
                        ]);
                        $parentId               = $createProductVariation->id;
                        $collection[]           = $createProductVariation;

                        if ($key == $variationsCount) {
                            $barcode = $this->barcodeImage($product, (string) $sku);

                            if ($barcode) {
                                $tempFilePath = storage_path('app/public/barcode.jpg');
                                file_put_contents($tempFilePath, $barcode);
                                $productVariation->clearMediaCollection('product-variation-barcode');
                                $createProductVariation->addMedia($tempFilePath)->toMediaCollection('product-variation-barcode');
                            }
                        }
                    }

                    $treeVariations = ProductVariation::where(['product_id' => $product->id])->tree()->get()->toTree();
                    foreach ($treeVariations as $treeVariation) {
                        $this->recursiveDelete($treeVariation);
                    }

                    $this->productVariation = collect($collection);
                    $productData            = Product::find($product->id);
                    $checkMinPrice          = $product->variations->min('price');
                    if ($checkMinPrice) {
                        $productData->variation_price = $checkMinPrice;
                        $productData->save();
                    }
                }
            });
            return $this->productVariation;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            DB::rollBack();
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function destroy(Product $product, ProductVariation $productVariation): void
    {
        try {
            DB::transaction(function () use ($product, $productVariation) {
                if ($productVariation->product_id == $product->id && $productVariation->sku != null) {

                    $productVariation->delete();
                    $this->parentDelete($productVariation->parent_id);

                    $productData   = Product::find($product->id);
                    $checkMinPrice = $product->variations->min('price');
                    if ($checkMinPrice) {
                        $productData->variation_price = $checkMinPrice;
                        $productData->save();
                    }
                }
            });
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            DB::rollBack();
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    private function parentDelete($id): void
    {
        $parentVariation = ProductVariation::where(['id' => $id])->orderBy('id', 'desc')->first();
        if ($parentVariation && blank($parentVariation->children()->get())) {
            $parentVariation->delete();
            $this->parentDelete($parentVariation->parent_id);
        }
    }

    /**
     * @throws Exception
     */
    public function show(Product $product, ProductVariation $productVariation)
    {
        try {
            return ProductVariation::where(['product_id' => $product->id, 'id' => $productVariation->id])->first();
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    public function barcodeVariationProduct(ProductVariation $productVariation, $outletId = null)
    {
        try {
            return ProductVariation::where('id', $productVariation->id)->with(['productAttribute:id,name', 'productAttributeOption:id,name', 'product:id,offer_start_date,offer_end_date,discount,show_stock_out,can_purchasable'])->withStockQuantity($outletId)->first();
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    public function downloadBarcode(ProductVariation $productVariation)
    {
        return $productVariation->getMedia('product-variation-barcode')->first();
    }
}
