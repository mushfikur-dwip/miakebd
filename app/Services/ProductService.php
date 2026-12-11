<?php

namespace App\Services;


use Exception;
use App\Enums\Ask;
use Carbon\Carbon;
use App\Enums\Status;
use App\Models\Order;
use App\Models\Product;
use App\Enums\BarcodeType;
use App\Models\ProductTag;
use App\Models\ProductTax;
use App\Models\SlugRedirect;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use App\Libraries\AppLibrary;
use App\Models\ProductCategory;
use App\Models\ProductVariation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use App\Http\Requests\ProductRequest;
use App\Http\Requests\PaginateRequest;
use App\Http\Requests\CategoryWiseProductRequest;
use App\Support\BranchAccess;
use App\Support\Search\ProductSearch;
use App\Support\SpecialPrice;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use App\Models\ProductAttributeOption;
use Picqer\Barcode\BarcodeGeneratorJPG;
use App\Http\Requests\ChangeImageRequest;
use App\Http\Requests\ProductOfferRequest;
use App\Http\Requests\ShippingAndReturnRequest;
use App\Libraries\QueryExceptionLibrary;

class ProductService
{
    public object $product;
    protected array $productFilter = [
        'name',
        'sku',
        'slug',
        'buying_price',
        'selling_price',
        'product_category_id',
        'product_brand_id',
        'barcode_id',
        'tax_id',
        'unit_id',
        'show_stock_out',
        'status',
        'can_purchasable',
        'refundable',
        'weight',
        'order',
        'except'
    ];

    /**
     * @throws Exception
     */
    public function list(PaginateRequest $request, bool $storefrontOnly = false)
    {
        try {
            $requests    = $request->all();
            $method      = $request->get('paginate', 0) == 1 ? 'paginate' : 'get';
            $methodValue = $request->get('paginate', 0) == 1 ? $request->get('per_page', 10) : '*';
            $orderColumn = $request->get('order_column') ?? 'id';
            $orderType   = $request->get('order_type') ?? 'desc';

            // The storefront's live suggestions and search page: the Bangla/
            // Banglish engine over today's catalogue. It returns null for a
            // term that is only filler words or empty, and then the caller
            // keeps today's LIKE. Admin and POS callers never set this.
            $search = $storefrontOnly && filled($requests['name'] ?? null)
                ? ProductSearch::forCatalogue()->search((string) $requests['name'])
                : null;

            // The results page breaks its own tie the same way, after rank
            // and photo: by name, not by the newest id - so suggestions and
            // the results page agree on order whenever neither caller asks
            // for a specific one.
            if ($search && !$request->filled('order_column')) {
                $orderColumn = 'products.name';
                $orderType   = 'asc';
            }

            if ($search) {
                unset($requests['name']);
            }

            // outlet_id narrows stock to one branch. Admin screens send
            // nothing and get the total across all branches.
            // $storefrontOnly is the website asking for its own view: POS-only
            // products are stocked in the shop but must never be listed publicly.
            return Product::when($storefrontOnly, fn($query) => $query->storefront())
                // The admin rows' units sold and variation check, as part of
                // this one query: lazy-loaded, they cost two queries a product,
                // which an "All" list of the catalogue cannot afford.
                ->when(!$storefrontOnly, fn($query) => $query->withSum('productOrders', 'quantity')->withCount('variations'))
                ->with('media', 'category', 'brand', 'taxes', 'tags', 'reviews')->with(['wishlist' => fn($query) => $query->where('user_id', Auth::check() ? Auth::user()->id : 0)])->withReviewRating()->withStockQuantity($request->get('outlet_id'))->where(function ($query) use ($requests) {
                $this->applyFilters($query, $requests);
            })->when($search, fn ($q) => $q->searchMatched($search)->searchRanked($search)->photosFirst())
                ->orderBy($orderColumn, $orderType)
                ->when($search && $method === 'get' && (int) $request->get('limit') > 0, fn ($q) => $q->limit((int) $request->get('limit')))
                ->$method(
                $methodValue
            );
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * The POS product grid.
     *
     * The till used to share list() with the admin product screens and the
     * storefront, so it paid for all of them: category, brand, taxes, tags,
     * every review row and a wishlist lookup, none of which a tile shows. Then
     * ProductAdminResource lazy-loaded each product's variations (with their
     * attributes) and every order line it had ever sold, just to count one and
     * sum the other - two to three extra queries per product, for the whole
     * catalogue, because the till asks for paginate=0.
     *
     * This loads what a tile renders and nothing else. Stock and rating stay
     * sub-selects and the variation check is a count, so the grid costs the
     * same two queries - products, then their media - however large the
     * catalogue grows. Pair it with PosProductResource.
     *
     * @throws Exception
     */
    public function posList(PaginateRequest $request)
    {
        try {
            $requests    = $request->all();
            $method      = $request->get('paginate', 0) == 1 ? 'paginate' : 'get';
            $methodValue = $request->get('paginate', 0) == 1 ? $request->get('per_page', 10) : '*';
            $orderColumn = $request->get('order_column') ?? 'id';
            $orderType   = $request->get('order_type') ?? 'desc';

            // The till's tiles show the selected branch's stock. A cashier
            // limited to particular branches never gets the company-wide
            // figure: with no branch asked for, their first (BranchAccess).
            return Product::with('media')
                ->withCount('variations')
                ->withReviewRating()
                ->withStockQuantity(BranchAccess::current()->outletIdFor($request->get('outlet_id')))
                ->where(function ($query) use ($requests) {
                    $this->applyFilters($query, $requests);
                })->orderBy($orderColumn, $orderType)->$method(
                    $methodValue
                );
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    private function applyFilters($query, array $requests): void
    {
        foreach ($requests as $key => $request) {
            if (in_array($key, $this->productFilter)) {
                if ($key == "except") {
                    $explodes = explode('|', $request);
                    if (count($explodes)) {
                        foreach ($explodes as $explode) {
                            $query->where('id', '!=', $explode);
                        }
                    }
                } else {
                    // Exact, not LIKE: brand 1 would otherwise match 10, 11,
                    // 21 and every other id containing a 1.
                    if ($key == "product_category_id" || $key == "product_brand_id") {
                        $query->where($key, $request);
                    } elseif ($key == "tax_id") {
                        $query->whereHas('taxes', function ($q) use ($key, $request) {
                            $q->where($key, $request);
                        });
                    } else {
                        $query->where($key, 'like', '%' . $request . '%');
                    }
                }
            }
        }
    }

    /**
     * @throws Exception
     */
    public function store(ProductRequest $request): object
    {
        try {
            DB::transaction(function () use ($request) {
                // Only set for the two barcode types below, but read further
                // down without that guard. A product on any other type left it
                // undefined at the point of use.
                $barcode_value = null;

                if ($request->barcode_id == BarcodeType::EAN_13) {
                    $barcode_value = str_pad(substr($request->sku, -12), 12, '0', STR_PAD_LEFT);
                }
                if ($request->barcode_id == BarcodeType::UPC_A) {
                    $barcode_value = str_pad(substr($request->sku, -11), 11, '0', STR_PAD_LEFT);
                }
                $this->releaseSkuFromDeleted((string) $request->sku);
                $baseSlug = Str::slug($request->name);
                $slug     = $baseSlug;
                $counter  = 1;
                while (Product::withTrashed()->where('slug', $slug)->exists()) {
                    $slug = $baseSlug . '-' . $counter;
                    $counter++;
                }
                // "variations" is the list of variants ticked on the form: it
                // is not a column, it is written further down.
                $this->product = Product::create(Arr::except($request->validated(), ['variations']) + ['slug' => $slug, 'variation_price' => $request->selling_price]);
                if ($request->tags) {
                    $tagItems = json_decode($request->tags, true);
                    foreach ($tagItems as $tagItem) {
                        ProductTag::create([
                            'product_id' => $this->product->id,
                            'name'       => $tagItem['text']
                        ]);
                    }
                }

                if ($request->tax_id) {
                    foreach ($request->tax_id as $tax) {
                        ProductTax::create([
                            'product_id' => $this->product->id,
                            'tax_id'     => $tax
                        ]);
                    }
                }

                $generator = new BarcodeGeneratorJPG();
                $barcode   = null;
                if ($this->product->barcode_id == BarcodeType::EAN_13) {
                    $barcode = $generator->getBarcode($barcode_value, $generator::TYPE_EAN_13);
                }
                if ($this->product->barcode_id == BarcodeType::UPC_A) {
                    $barcode = $generator->getBarcode($barcode_value, $generator::TYPE_UPC_A);
                }
                if ($barcode) {
                    $tempFilePath = storage_path('app/public/barcode.jpg');
                    file_put_contents($tempFilePath, $barcode);
                    $this->product->addMedia($tempFilePath)->toMediaCollection('product-barcode');
                }

                // The variants ticked on the Add Product form, in this same
                // transaction: a product is never saved without them.
                app(ProductVariationService::class)->storeMany($this->product, $request->validated()['variations'] ?? []);
            });
            return $this->product;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            DB::rollBack();
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function update(ProductRequest $request, Product $product): object
    {
        try {
            DB::transaction(function () use ($request, $product) {
                if ($request->barcode_id != $product->barcode_id || $request->sku != $product->sku) {
                    if ($request->sku != $product->sku) {
                        $this->releaseSkuFromDeleted((string) $request->sku);
                    }
                    // Same reason as in store(): read below without a guard.
                    $barcode_value = null;

                    if ($request->barcode_id == BarcodeType::EAN_13) {
                        $barcode_value = str_pad(substr($request->sku, -12), 12, '0', STR_PAD_LEFT);
                    }
                    if ($request->barcode_id == BarcodeType::UPC_A) {
                        $barcode_value = str_pad(substr($request->sku, -11), 11, '0', STR_PAD_LEFT);
                    }
                    $baseSlug = Str::slug($request->name);
                    $slug     = $baseSlug;
                    $counter  = 1;
                    while (Product::withTrashed()->where('slug', $slug)->where('id', '!=', $product->id)->exists()) {
                        $slug = $baseSlug . '-' . $counter;
                        $counter++;
                    }
                    $oldSlug = (string) $product->slug;
                    $product->update($request->validated() + ['slug' => $slug]);
                    // A renamed product moves to a new address; the old one
                    // answers with a 301 (App\Support\MovedProduct) instead of a 404.
                    rescue(fn () => SlugRedirect::remember(SlugRedirect::PRODUCT, $oldSlug, $slug), null, false);

                    $generator = new BarcodeGeneratorJPG();
                    $barcode   = null;
                    if ($product->barcode_id == BarcodeType::EAN_13) {
                        $barcode = $generator->getBarcode($barcode_value, $generator::TYPE_EAN_13);
                    }
                    if ($product->barcode_id == BarcodeType::UPC_A) {
                        $barcode = $generator->getBarcode($barcode_value, $generator::TYPE_UPC_A);
                    }
                    if ($barcode) {
                        $tempFilePath = storage_path('app/public/barcode.jpg');
                        file_put_contents($tempFilePath, $barcode);
                        $product->clearMediaCollection('product-barcode');
                        $product->addMedia($tempFilePath)->toMediaCollection('product-barcode');
                    }
                } else {
                    $baseSlug = Str::slug($request->name);
                    $slug     = $baseSlug;
                    $counter  = 1;
                    while (Product::withTrashed()->where('slug', $slug)->where('id', '!=', $product->id)->exists()) {
                        $slug = $baseSlug . '-' . $counter;
                        $counter++;
                    }
                    $oldSlug = (string) $product->slug;
                    $product->update($request->validated() + ['slug' => $slug]);
                    // A renamed product moves to a new address; the old one
                    // answers with a 301 (App\Support\MovedProduct) instead of a 404.
                    rescue(fn () => SlugRedirect::remember(SlugRedirect::PRODUCT, $oldSlug, $slug), null, false);
                }

                if ($request->tags) {
                    $product->tags()->delete();
                    $tagItems = json_decode($request->tags, true);
                    foreach ($tagItems as $tagItem) {
                        ProductTag::create([
                            'product_id' => $product->id,
                            'name'       => $tagItem['text']
                        ]);
                    }
                }

                if ($request->tax_id) {
                    $product->taxes()->delete();
                    foreach ($request->tax_id as $tax) {
                        ProductTax::create([
                            'product_id' => $product->id,
                            'tax_id'     => $tax
                        ]);
                    }
                }

                if (!$request->tax_id) {
                    $product->taxes()->delete();
                }

                if ($product->variations) {
                    $this->product = Product::find($product->id);
                    $checkMinPrice = $product->variations->min('price');
                    if ($checkMinPrice) {
                        $this->product->variation_price = $checkMinPrice;
                        $this->product->save();
                    }
                }
            });
            return $this->product;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            DB::rollBack();
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    public function downloadBarcode(Product $product)
    {
        return $product->getMedia('product-barcode')->first();
    }

    /**
     * @throws Exception
     */
    /**
     * Frees an SKU (the barcode number) still held by deleted products.
     *
     * Deleting a product only hides it, and products.sku is unique across
     * hidden rows too, so a deleted product's barcode could never be used
     * again: re-adding the same item failed with "sku already taken" (owner,
     * 2026-10-24). Called inside the save's transaction, so a save that fails
     * leaves the deleted product untouched. Its SKU becomes
     * "<sku>-deleted-<id>": still readable in old orders and reports, and
     * never a valid SKU (the form only accepts digits).
     */
    private function releaseSkuFromDeleted(string $sku): void
    {
        if ($sku === '') {
            return;
        }

        Product::onlyTrashed()->where('sku', $sku)->get()->each(function (Product $deleted) use ($sku) {
            $deleted->forceFill(['sku' => $sku . '-deleted-' . $deleted->id])->saveQuietly();
        });
    }

    public function destroy(Product $product): void
    {
        try {
            DB::transaction(function () use ($product) {
                if ($product->productTaxes) {
                    $product->productTaxes()->delete();
                }
                if ($product->wishlist) {
                    $product->wishlist()->delete();
                }
                $product->delete();
            });
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            DB::rollBack();
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function show(Product $product): Product
    {
        try {
            return $product;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function barcodeProduct($barcode)
    {
        try {
            $productVariation = ProductVariation::where(['sku' => $barcode])->first();
            $product = Product::where(['sku' => $barcode])->first();

            if ($productVariation || $product) {
                if ($productVariation) {
                    return [
                        'product_id'   => $productVariation->product_id,
                        'variation_id' => $productVariation->id
                    ];
                }
                if ($product) {
                    return [
                        'product_id'   => $product->id,
                        'variation_id' => ''
                    ];
                }
            } else {
                throw new Exception(trans('all.message.product_match'), 422);
            }
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function uploadImage(ChangeImageRequest $request, Product $product): Product
    {
        try {
            $product->addMedia($request->image)->toMediaCollection('product');
            return $product;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * Reorder a product's gallery, which is also how the hero image is chosen.
     *
     * Nothing stores "is primary" — every accessor and the storefront take
     * getMedia('product')->first(), so position 1 IS the hero. Setting a new
     * hero is therefore just moving that media to the front.
     *
     * @throws Exception
     */
    public function reorderImages(Product $product, array $mediaIds): Product
    {
        try {
            // Only ids that actually belong to this product's collection, in the
            // order given. Filtering against the collection stops a crafted
            // request reordering — or stealing — another product's media, since
            // Media::setNewOrder() writes by id with no ownership check.
            $owned = $product->getMedia('product')->pluck('id')->all();
            $order = array_values(array_intersect($mediaIds, $owned));

            // Anything the client left out keeps its relative position at the
            // end, so a stale gallery can never silently drop an image.
            $order = array_merge($order, array_values(array_diff($owned, $order)));

            if (count($order)) {
                Media::setNewOrder($order);
            }

            return Product::find($product->id);
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function deleteImage(Product $product, $index): Product
    {
        try {
            $images = $product->getMedia('product');
            if (isset($images[$index])) {
                $images[$index]->delete();
            }
            return Product::find($product->id);
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }


    /**
     * @throws Exception
     */
    public function mostPopularProducts(PaginateRequest $request)
    {
        try {

            $method      = $request->get('paginate', 0) == 1 ? 'paginate' : 'get';
            $methodValue = $request->get('paginate', 0) == 1 ? $request->get('per_page', 32) : '*';
            $orderColumn = $request->get('order_column') ?? 'id';
            $orderType   = $request->get('order_type') ?? 'desc';
            $rand        = $request->get('rand', 0) > 0 ? $request->get('rand') : 0;

            return Product::storefront()->select('products.id', 'products.name', 'products.sku', 'products.slug', 'products.selling_price', 'products.variation_price', 'products.add_to_flash_sale', 'products.offer_start_date', 'products.offer_end_date', 'products.discount', 'products.status', 'products.show_stock_out', 'products.can_purchasable', 'products.maximum_purchase_quantity')->withStockQuantity()
                ->with(['wishlist' => fn($query) => $query->where('user_id', Auth::check() ? Auth::user()->id : 0)])
                ->with('media', 'variations', 'taxes')
                ->withReviewRating()
                ->withCount('orderCountable')
                ->where(['status' => Status::ACTIVE])
                ->orderBy('order_countable_count', 'desc')
                ->randAndLimitOrOrderBy($rand, $orderColumn, $orderType)
                ->$method($methodValue);
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * The products report's period: a product's sale lines (productOrders)
     * from orders placed between from_date and to_date. Null without both
     * dates, when every sale counts. (The dates once meant "product added".)
     */
    private function soldBetween(array $requests): ?\Closure
    {
        if (empty($requests['from_date']) || empty($requests['to_date'])) {
            return null;
        }
        $orders = Order::select('id')->placedBetween($requests['from_date'], $requests['to_date']);

        return fn($sales) => $sales->whereIn('model_id', $orders);
    }

    /**
     * @throws Exception
     */
    public function productReport(PaginateRequest $request)
    {
        try {
            $requests    = $request->all();
            $method      = $request->get('paginate', 0) == 1 ? 'paginate' : 'get';
            $methodValue = $request->get('paginate', 0) == 1 ? $request->get('per_page', 10) : '*';
            $orderColumn = $request->get('order_column') ?? 'id';
            $orderType   = $request->get('order_type') ?? 'asc';
            $sold        = $this->soldBetween($requests);
            // A Closure passed as when()'s condition gets called, hence the null check.
            return Product::withCount('orders')->when($sold !== null, function ($query) use ($sold) {
                // productOrders is what the report, its Excel and its PDF sum.
                $query->with(['productOrders' => $sold])->whereHas('productOrders', $sold);
            })->where(function ($query) use ($requests) {
                foreach ($requests as $key => $request) {
                    if (in_array($key, $this->productFilter)) {
                        if ($key == "product_category_id") {
                            $query->where($key, $request);
                        } else {
                            $query->where($key, 'like', '%' . $request . '%');
                        }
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
    public function productsReportOverview(Request $request)
    {
        try {
            $requests    = $request->all();
            $sold        = $this->soldBetween($requests);
            $products =  Product::withSum($sold ? ['productOrders' => $sold] : 'productOrders', 'quantity')
                ->when($sold !== null, fn($query) => $query->whereHas('productOrders', $sold))
                ->where(function ($query) use ($requests) {
                    foreach ($requests as $key => $request) {
                        if (in_array($key, $this->productFilter)) {
                            if ($key == "product_category_id") {
                                $query->where($key, $request);
                            } else {
                                $query->where($key, 'like', '%' . $request . '%');
                            }
                        }
                    }
                })->get();

            $productsReportArray = [];

            $productsReportArray['total_products']      = $products->count();
            $productsReportArray['total_categories']    = $products->groupBy('product_category_id')->count();
            $productsReportArray['total_sold_quantity'] = abs($products->sum('product_orders_sum_quantity'));

            return $productsReportArray;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function generateSku()
    {
        try {
            // Generate a 20-digit random number
            $sku = '';
            for ($i = 0; $i < 20; $i++) {
                $sku .= random_int(0, 9);
            }
            return AppLibrary::sku($sku);
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    public function shippingAndReturn(ShippingAndReturnRequest $request, Product $product)
    {
        try {
            DB::transaction(function () use ($request, $product) {
                $product->update($request->validated());
            });
            return Product::find($product->id);
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            DB::rollBack();
        }
    }

    /**
     * @throws Exception
     */
    public function productOffer(ProductOfferRequest $request, Product $product): object
    {
        try {
            DB::transaction(function () use ($request, $product) {
                $this->product              = $product;
                $product->add_to_flash_sale = $request->add_to_flash_sale;
                // A percent typed here replaces a special price typed in the
                // Price Sheet: from now on the percent is what follows the
                // price (App\Support\SpecialPrice).
                SpecialPrice::forgetTyped($product);
                $product->discount          = $request->discount;
                $product->offer_start_date  = date('Y-m-d H:i:s', strtotime($request->offer_start_date));
                $product->offer_end_date    = date('Y-m-d H:i:s', strtotime($request->offer_end_date));
                $product->save();
            });
            return $this->product;
        } catch (Exception $exception) {
            DB::rollBack();
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function categoryWiseProducts(Request $request)
    {
        try {
            // The search results page, through the same Bangla/Banglish
            // engine the live suggestions use. It returns null for a term
            // that holds no word to search on (only fillers, only
            // punctuation), and then today's LIKE below stays in charge.
            $term   = trim((string) $request->name);
            $search = $term !== '' ? ProductSearch::forCatalogue()->search($term) : null;

            $customProductFilter = [
                'name',
                'sku',
                'slug',
                'status'
            ];

            // The engine has already decided which products the typed term
            // means - mid-word hits included, since it unions today's LIKE
            // in - so a second `products.name LIKE '%term%'` on top of it
            // would throw away everything it had to spell-correct.
            if ($search) {
                $customProductFilter = array_diff($customProductFilter, ['name']);
            }

            $customProductFilterMask = [
                'name'   => 'products.name',
                'sku'    => 'products.sku',
                'slug'   => 'products.slug',
                'status' => 'products.status'
            ];

            $categories = [];
            if ($request->has('category')) {
                if (!blank($request->category)) {
                    $categories = ProductCategory::where(['slug' => $request->category])->first();
                    if ($categories) {
                        $categories = $categories->descendantsAndSelf->toArray();
                    } else {
                        $categories = [];
                    }
                }
            }

            // /brand/{slug}: the brand page's own listing. Resolved from the
            // slug here, so a brand page opened straight from Google does not
            // need the brand list loaded first. An unknown slug lists nothing
            // rather than everything.
            $pageBrand = !blank($request->brand_slug)
                ? \App\Models\ProductBrand::where('slug', (string) $request->brand_slug)->storefront()->first()
                : null;
            $brandPageFilter = function ($query) use ($request, $pageBrand) {
                if (!blank($request->brand_slug)) {
                    $query->where('products.product_brand_id', $pageBrand?->id ?? 0);
                }
            };
            // /product-type/{slug} and /concern/{slug}: the columns seo:generate
            // derives from each name (App\Support\ProductTypes). A slug that is
            // not a slug lists nothing rather than everything.
            $collectionFilter = function ($query) use ($request) {
                $slug = fn ($value) => is_string($value) && preg_match('/^[a-z0-9-]{1,60}$/', $value) ? $value : null;
                if (!blank($request->type)) {
                    $query->where('products.seo_type', $slug($request->type) ?? '');
                }
                if (!blank($request->concern)) {
                    $concern = $slug($request->concern);
                    $query->where('products.seo_concerns', 'like', $concern ? '%,' . $concern . ',%' : 'no-such-concern');
                }
                // /korean-skincare: the page slug names a country code
                // (App\Support\BrandOrigins); a slug with no page lists nothing.
                if (!blank($request->origin)) {
                    $page = ($origin = $slug($request->origin)) ? (\App\Support\BrandOrigins::pages()[$origin] ?? null) : null;
                    $query->where('products.seo_origin', $page['code'] ?? '');
                }
            };

            $productCategory = Product::storefront()->select('products.id', 'products.name', 'products.sku', 'products.slug', 'products.status', 'products.product_category_id', 'products.product_brand_id', 'products.variation_price')->with('brand', 'variations')->where(function ($query) use ($request, $categories) {
                if (count($categories)) {
                    $i = 0;
                    foreach ($categories as $category) {
                        if ($i === 0) {
                            $query->where('product_category_id', $category['id']);
                        } else {
                            $query->orWhere('product_category_id', $category['id']);
                        }
                        $i++;
                    }
                }
            })->where(function ($query) use ($request, $customProductFilter, $customProductFilterMask) {
                foreach ($request->all() as $key => $req) {
                    if (in_array($key, $customProductFilter)) {
                        $query->where($customProductFilterMask[$key], 'like', '%' . $req . '%');
                    }
                }
            })->where($brandPageFilter)->where($collectionFilter)
                // The brand, variation and max-price facets describe what
                // the shopper is looking at, so they come from the matched
                // set, not from the whole catalogue.
                ->when($search, fn ($query) => $query->searchMatched($search))->get();

            // One page of a listing, never the whole catalogue (each row
            // carries media, variations and reviews). The request itself is
            // validated; this is the same cap for any other caller.
            $requested   = $request->post('per_page');
            $perPage     = min(max((int) (is_numeric($requested) ? $requested : 30), 1), CategoryWiseProductRequest::MAX_PER_PAGE);
            $orderColumn = 'products.name';
            $orderType   = 'asc';
            if ($request->post('sort_by') == 'newest') {
                $orderColumn = 'id';
                $orderType   = 'desc';
            } else if ($request->post('sort_by') == 'price_low_to_high') {
                $orderColumn = 'products.variation_price';
            } else if ($request->post('sort_by') == 'price_high_to_low') {
                $orderColumn = 'products.variation_price';
                $orderType   = 'desc';
            } else if ($request->post('sort_by') == 'top_rated') {
                $orderColumn = 'rating_star';
                $orderType   = 'desc';
            }

            $products = Product::storefront()->select('products.id', 'products.name', 'products.sku', 'products.slug', 'products.product_category_id', 'products.product_brand_id', 'products.selling_price', 'products.variation_price', 'products.add_to_flash_sale', 'products.offer_start_date', 'products.offer_end_date', 'products.discount', 'products.status', 'products.show_stock_out', 'products.can_purchasable', 'products.maximum_purchase_quantity')->withStockQuantity()
                ->withReviewRating()
                ->with(['wishlist' => fn($query) => $query->where('user_id', Auth::check() ? Auth::user()->id : 0)])
                ->with('media', 'brand', 'variations', 'reviews')
                ->where(function ($query) use ($request, $categories) {
                    if (count($categories)) {
                        $i = 0;
                        foreach ($categories as $category) {
                            if ($i === 0) {
                                $query->where('product_category_id', $category['id']);
                            } else {
                                $query->orWhere('product_category_id', $category['id']);
                            }
                            $i++;
                        }
                    }
                })->where(function ($query) use ($request) {
                    if (!blank($request->brand)) {
                        // The shop sends a JSON list, '[]' included. Anything
                        // else decodes to an int or null, and count() on those
                        // is a TypeError - an Error, so the controller's
                        // catch (Exception) would not see it.
                        $brands = json_decode($request->brand);
                        if (is_array($brands) && count($brands)) {
                            $i = 0;
                            foreach ($brands as $brand) {
                                if ($i === 0) {
                                    $query->where('product_brand_id', $brand);
                                } else {
                                    $query->orWhere('product_brand_id', $brand);
                                }
                                $i++;
                            }
                        }
                    }
                })->where(function ($query) use ($request, $customProductFilter, $customProductFilterMask) {
                    foreach ($request->all() as $key => $req) {
                        if (in_array($key, $customProductFilter)) {
                            $query->where($customProductFilterMask[$key], 'like', '%' . $req . '%');
                        }
                    }
                })->where(function ($query) use ($request) {
                    if (!blank($request->variation)) {
                        // As for brand above: a JSON list of {attribute,
                        // option} pairs, and anything else is ignored rather
                        // than reaching count() or a property read.
                        $variations = json_decode($request->variation);
                        if (is_array($variations) && count($variations)) {
                            $arrays = [];
                            // Both halves of a pair are ids
                            // (product_attribute_id, product_attribute_option_id).
                            // An array or an object there is an illegal array
                            // key below - another TypeError past catch (Exception).
                            $isId   = fn ($value) => is_scalar($value) && preg_match('/^\d+$/', (string) $value) === 1;
                            foreach ($variations as $variation) {
                                if (!is_object($variation) || !isset($variation->attribute, $variation->option)) {
                                    continue;
                                }
                                if (!$isId($variation->attribute) || !$isId($variation->option)) {
                                    continue;
                                }
                                $arrays[$variation->attribute][] = [
                                    'option' => $variation->option
                                ];
                            }

                            foreach ($arrays as $key => $array) {
                                $query->whereHas('variations', function ($q) use ($key, $array) {
                                    $i = 0;
                                    foreach ($array as $a) {
                                        if ($i === 0) {
                                            $q->where('product_attribute_id', $key)->where('product_attribute_option_id', $a['option']);
                                        } else {
                                            $q->orWhere('product_attribute_id', $key)->where('product_attribute_option_id', $a['option']);
                                        }
                                        $i++;
                                    }
                                });
                            }
                        }
                    }
                })->where($brandPageFilter)->where($collectionFilter)
                ->when($search, fn ($query) => $query->searchMatched($search))
                // Closest match first, ahead of the photo order, so a photo
                // only ever breaks a tie between equally close products and
                // never beats a closer one. Default order only, like the
                // photo order below it.
                ->when($search && blank($request->post('sort_by')), fn ($query) => $query->searchRanked($search))
                // Default order only: an explicit sort (price, rating, newest) is
                // exactly what the shopper asked for.
                ->when(blank($request->post('sort_by')), fn ($query) => $query->photosFirst())
                ->orderBy($orderColumn, $orderType)->where(function ($query) use ($request) {
                    if ($request->min_price >= 0 && $request->max_price > 0) {
                        $query->whereBetween('variation_price', [$request->min_price, $request->max_price]);
                    }
                })->paginate($perPage);

            // Task 8: logs the results page's own, unfiltered first-page
            // searches - see unfilteredSearch() - for the admin Customer
            // Searches page. Never allowed to fail the search itself; see
            // SearchLogService::record().
            if ($search && $this->unfilteredSearch($request)) {
                app(SearchLogService::class)->record($search, $products->total());
            }

            $variations = $productCategory->map(function ($query) {
                return $query->variations;
            });

            $variationArray         = [];
            $productAttributeOption = ProductAttributeOption::pluck('name', 'id')->toArray();
            if ($variations) {
                foreach ($variations->toArray() as $variation) {
                    if (count($variation)) {
                        foreach ($variation as $v) {
                            if (isset($variationArray[Str::slug($v['product_attribute']['name'], '_')])) {
                                $status = true;
                                foreach ($variationArray[Str::slug($v['product_attribute']['name'], '_')] as $va) {
                                    if ($v['product_attribute_option_id'] == $va['product_attribute_option_id']) {
                                        $status = false;
                                    }
                                }
                                if ($status) {
                                    $variationArray[Str::slug($v['product_attribute']['name'], '_')][] = [
                                        'attribute_name'              => $v['product_attribute']['name'],
                                        'attribute_option_name'       => isset($productAttributeOption[$v['product_attribute_option_id']]) ? $productAttributeOption[$v['product_attribute_option_id']] : '',
                                        'product_attribute_id'        => (int) $v['product_attribute_id'],
                                        "product_attribute_option_id" => (int) $v['product_attribute_option_id'],
                                    ];
                                }
                            } else {
                                $variationArray[Str::slug($v['product_attribute']['name'], '_')][] = [
                                    'attribute_name'              => $v['product_attribute']['name'],
                                    'attribute_option_name'       => isset($productAttributeOption[$v['product_attribute_option_id']]) ? $productAttributeOption[$v['product_attribute_option_id']] : '',
                                    'product_attribute_id'        => (int) $v['product_attribute_id'],
                                    "product_attribute_option_id" => (int) $v['product_attribute_option_id']
                                ];
                            }
                        }
                    }
                }
            }

            return collect([
                'products'   => $products,
                // reject(), not where('is_default', false): before the
                // migration runs the attribute is null, and null == false is
                // true in a loose comparison - which would empty the shop's
                // whole brand filter.
                'brands'     => $productCategory->map(function ($query) {
                    return $query->brand;
                })->whereNotNull('id')->reject(function ($brand) {
                    return (bool) ($brand->is_default ?? false);
                })->unique('id')->values()->all(),
                'variations' => $variationArray,
                'max_price'  => ceil($productCategory->max('variation_price') + 50),
                // The brand a /brand/{slug} listing is for, for its heading.
                'brand'      => $pageBrand ? [
                    'id'   => $pageBrand->id,
                    'name' => \App\Support\SeoSchema::cleanName($pageBrand->name),
                    'slug' => $pageBrand->slug,
                ] : null,
            ]);
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * A plain search: the shopper typed a term and nothing else.
     *
     * The same endpoint serves the search results page, the category pages,
     * /brand/{slug}, /product-type/{slug} and /concern/{slug}, and every
     * facet the shopper then ticks - so "no results" on a request that also
     * carries a category, a brand page, a type or concern page, a brand or
     * variation facet, the price slider, or a page past the first says
     * nothing about the term itself. Task 8 logs the searches this is true
     * of, which is the only reason it exists.
     *
     * $request->brand and $request->variation arrive as JSON strings, and
     * the shop sends the empty list as the literal '[]', which blank() does
     * not see as empty.
     */
    private function unfilteredSearch(Request $request): bool
    {
        $unused = fn ($value) => blank($value) || $value === '[]';

        return blank($request->category)
            && blank($request->brand_slug)
            && blank($request->type)
            && blank($request->concern)
            && blank($request->origin)
            && $unused($request->brand)
            && $unused($request->variation)
            && !($request->max_price > 0)
            && (int) $request->post('page', 1) <= 1;
    }

    /**
     * @throws Exception
     */
    public function flashSaleProducts(PaginateRequest $request)
    {
        try {
            $now         = Carbon::now();
            $method      = $request->get('paginate', 0) == 1 ? 'paginate' : 'get';
            $methodValue = $request->get('paginate', 0) == 1 ? $request->get('per_page', 32) : '*';
            $orderColumn = $request->get('order_column') ?? 'id';
            $orderType   = $request->get('order_type') ?? 'desc';
            $rand        = $request->get('rand', 0) > 0 ? $request->get('rand') : 0;

            return Product::storefront()->select('products.id', 'products.name', 'products.sku', 'products.slug', 'products.selling_price', 'products.variation_price', 'products.add_to_flash_sale', 'products.offer_start_date', 'products.offer_end_date', 'products.discount', 'products.status', 'products.show_stock_out', 'products.can_purchasable', 'products.maximum_purchase_quantity')->withStockQuantity()
                ->withReviewRating()
                ->with(['wishlist' => fn($query) => $query->where('user_id', Auth::check() ? Auth::user()->id : 0)])
                ->with('media', 'variations', 'taxes')
                ->active('products.status')
                ->where('products.add_to_flash_sale', Ask::YES)
                ->where('products.offer_start_date', '<=', $now)
                ->where('products.offer_end_date', '>=', $now)
                ->photosFirst()
                ->randAndLimitOrOrderBy($rand, $orderColumn, $orderType)
                ->$method($methodValue);
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function offerProducts(PaginateRequest $request)
    {
        try {
            $now         = Carbon::now();
            $method      = $request->get('paginate', 0) == 1 ? 'paginate' : 'get';
            $methodValue = $request->get('paginate', 0) == 1 ? $request->get('per_page', 32) : '*';
            $orderColumn = $request->get('order_column') ?? 'id';
            $orderType   = $request->get('order_type') ?? 'desc';
            $rand        = $request->get('rand', 0) > 0 ? $request->get('rand') : 0;

            return Product::storefront()->select('products.id', 'products.name', 'products.sku', 'products.slug', 'products.selling_price', 'products.variation_price', 'products.add_to_flash_sale', 'products.offer_start_date', 'products.offer_end_date', 'products.discount', 'products.status', 'products.show_stock_out', 'products.can_purchasable', 'products.maximum_purchase_quantity')->withStockQuantity()
                ->withReviewRating()
                ->with(['wishlist' => fn($query) => $query->where('user_id', Auth::check() ? Auth::user()->id : 0)])
                ->with('media', 'variations', 'taxes')
                ->active('products.status')
                ->where('products.offer_start_date', '<=', $now)
                ->where('products.offer_end_date', '>=', $now)
                ->photosFirst()
                ->randAndLimitOrOrderBy($rand, $orderColumn, $orderType)
                ->$method($methodValue);
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    /**
     * $outletId is passed only by the POS, which needs the quantity sitting in
     * the branch the cashier selected. The storefront passes nothing and keeps
     * getting the grand total across every branch.
     */
    public function showWithRelation(Product $product, Request $request, $outletId = null)
    {
        try {
            return Product::with('media', 'videos', 'category', 'unit', 'taxes')
                ->with(['seo' => fn($query) => $query->with('media')])
                ->withStockQuantity(BranchAccess::current()->outletIdFor($outletId))
                ->with(['wishlist' => fn($query) => $query->where('user_id', Auth::check() ? Auth::user()->id : 0)])
                ->with(['reviews' => fn($query) => $query->with('user', 'media')->take($request->get('review_limit', 3))])
                ->withReviewRating()
                ->where(['id' => $product->id, 'status' => Status::ACTIVE])
                ->first();
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    public function showWithTrashed(Product $product, Request $request)
    {
        try {
            return Product::with('media', 'videos', 'category', 'unit', 'taxes')
                ->with(['seo' => fn($query) => $query->with('media')])
                ->withSum('stockItems', 'quantity')
                ->with(['wishlist' => fn($query) => $query->where('user_id', Auth::check() ? Auth::user()->id : 0)])
                ->with(['reviews' => fn($query) => $query->with('user', 'media')->take($request->get('review_limit', 3))])
                ->withReviewRating()
                ->where(['id' => $product->id, 'status' => Status::ACTIVE])
                ->withTrashed()
                ->first();
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function relatedProducts(Product $product, PaginateRequest $request)
    {
        try {
            $productTags = $product->tags;
            $method      = $request->get('paginate', 0) == 1 ? 'paginate' : 'get';
            $methodValue = $request->get('paginate', 0) == 1 ? $request->get('per_page', 32) : '*';
            $orderColumn = $request->get('order_column') ?? 'id';
            $orderType   = $request->get('order_type') ?? 'desc';
            $rand        = $request->get('rand', 0) > 0 ? $request->get('rand') : 0;

            $base = fn () => Product::storefront()->select('products.id', 'products.name', 'products.sku', 'products.slug', 'products.selling_price', 'products.variation_price', 'products.add_to_flash_sale', 'products.offer_start_date', 'products.offer_end_date', 'products.discount', 'products.status', 'products.show_stock_out', 'products.can_purchasable', 'products.maximum_purchase_quantity')->withStockQuantity()
                ->withReviewRating()
                ->with(['wishlist' => fn($query) => $query->where('user_id', Auth::check() ? Auth::user()->id : 0)])
                ->with('media', 'variations', 'taxes', 'tags')
                ->active('products.status')
                ->whereNot('products.id', $product->id)
                // A related row of "No Image Available" tiles sells nothing.
                ->photosFirst();

            if (count($productTags) > 0) {
                $tagged = $base()
                    ->whereHas('tags', function ($query) use ($productTags) {
                        $i = 0;
                        foreach ($productTags as $productTag) {
                            if ($i === 0) {
                                $query->where('name', 'like', '%' . $productTag->name . '%');
                            } else {
                                $query->orWhere('name', 'like', '%' . $productTag->name . '%');
                            }
                            $i++;
                        }
                        return $query;
                    })
                    ->randAndLimitOrOrderBy($rand, $orderColumn, $orderType)
                    ->$method($methodValue);

                if (count($tagged) > 0) {
                    return $tagged;
                }
            }

            // Most products carry no tags, and for them this used to return
            // nothing, so the product page had no "related products" row at all
            // - the one place a shopper who is not sold on this item is shown
            // another. Products from the same category stand in.
            if (!$product->product_category_id) {
                return collect([]);
            }

            return $base()
                ->where('products.product_category_id', $product->product_category_id)
                ->randAndLimitOrOrderBy($rand ?: 8, $orderColumn, $orderType)
                ->$method($methodValue);
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }


    /**
     * @throws Exception
     */
    public function wishlistProducts(PaginateRequest $request)
    {
        try {
            $method      = $request->get('paginate', 0) == 1 ? 'paginate' : 'get';
            $methodValue = $request->get('paginate', 0) == 1 ? $request->get('per_page', 32) : '*';
            $orderColumn = $request->get('order_column') ?? 'id';
            $orderType   = $request->get('order_type') ?? 'desc';
            $rand        = $request->get('rand', 0) > 0 ? $request->get('rand') : 0;

            return Product::storefront()->select('products.id', 'products.name', 'products.sku', 'products.slug', 'products.selling_price', 'products.variation_price', 'products.add_to_flash_sale', 'products.offer_start_date', 'products.offer_end_date', 'products.discount', 'products.status', 'products.show_stock_out', 'products.can_purchasable', 'products.maximum_purchase_quantity')->withStockQuantity()
                ->withReviewRating()
                ->with('media', 'variations', 'taxes', 'wishlist')
                ->whereHas('wishlist', function ($query) {
                    return $query->where('user_id', Auth::user()->id);
                })
                ->active('products.status')
                ->randAndLimitOrOrderBy($rand, $orderColumn, $orderType)
                ->$method($methodValue);
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function purchasableProducts()
    {
        try {
            return Product::select('id', 'name', 'buying_price', 'can_purchasable', 'status', 'sku')
                ->with('productTaxes')
                ->with('variations')
                ->where('can_purchasable', ASK::YES)
                ->where('status', Status::ACTIVE)
                ->orderBy('name', 'asc')
                ->get();
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function simpleProducts()
    {
        try {
            return Product::select('id', 'name', 'buying_price', 'status', 'sku')
                ->with('productTaxes')
                ->with('variations')
                ->orderBy('name', 'asc')
                ->get();
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function topProducts()
    {
        try {
            return Product::withCount('orderCountable')->where(['status' => Status::ACTIVE])->orderBy('order_countable_count', 'desc')->limit(12)->get();
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function ancestorCategoryWiseProducts(ProductCategory $category, $rand = null)
    {

        try {
            $categories = [];
            if (!blank($category)) {
                $categories = ProductCategory::where(['id' => $category->id])->first();
                if ($categories) {
                    $categories = $categories->descendantsAndSelf->toArray();
                } else {
                    $categories = [];
                }
            }

            return Product::select('id', 'name', 'sku', 'slug', 'status', 'product_category_id')
                ->where(function ($query) use ($categories) {
                    if (count($categories)) {
                        $i = 0;
                        foreach ($categories as $category) {
                            if ($i === 0) {
                                $query->where('product_category_id', $category['id']);
                            } else {
                                $query->orWhere('product_category_id', $category['id']);
                            }
                            $i++;
                        }
                    }
                })
                ->randAndLimitOrOrderBy($rand, 'id', 'asc')
                ->get();
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    public function clearOffer(Product $product)
    {
        try {
            DB::transaction(function () use ($product) {
                $this->product              = $product;
                $product->add_to_flash_sale = Ask::NO;
                SpecialPrice::forgetTyped($product);
                $product->discount          = 0;
                $product->offer_start_date  = null;
                $product->offer_end_date    = null;
                $product->save();
            });
            return $this->product;
        } catch (Exception $exception) {
            DB::rollBack();
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }
}
