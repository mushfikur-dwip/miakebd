<?php

namespace App\Http\Controllers\Frontend;


use App\Support\PublicErrorMessage;
use App\Http\Resources\ProductRelationResource;
use App\Http\Resources\SimpleProductDetailsResource;
use App\Http\Resources\SimpleProductResource;
use App\Enums\Ask;
use App\Models\Product;
use Exception;
use App\Http\Controllers\Controller;
use App\Http\Requests\CategoryWiseProductRequest;
use App\Http\Requests\PaginateRequest;
use App\Services\ProductService;
use Illuminate\Http\Request;

class ProductController extends Controller
{

    public ProductService $productService;

    public function __construct(ProductService $productService)
    {
        $this->productService = $productService;
    }

    public function index(PaginateRequest $request): \Illuminate\Http\Response|\Illuminate\Http\Resources\Json\AnonymousResourceCollection|\Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\Routing\ResponseFactory
    {
        try {
            return SimpleProductResource::collection($this->productService->list($request, true));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => PublicErrorMessage::of($exception)], 422);
        }
    }

    public function show(Product $product, Request $request): SimpleProductDetailsResource|\Illuminate\Foundation\Application|\Illuminate\Http\Response|\Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\Routing\ResponseFactory
    {
        // Outside the try: this controller catches Exception, and abort()
        // throws one - the 404 would otherwise reach the browser as a 422.
        $this->abortIfPosOnly($product);

        try {
            $found = $this->productService->showWithRelation($product, $request);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => PublicErrorMessage::of($exception)], 422);
        }

        // The service serves ACTIVE products only, so a slug the admin has
        // switched off resolves to null here. Outside the try, like the
        // abort above: the resource would otherwise read it at render time.
        abort_if($found === null, 404);

        return new SimpleProductDetailsResource($found);
    }

    public function showWithTrashed(Product $product, Request $request): SimpleProductDetailsResource|\Illuminate\Foundation\Application|\Illuminate\Http\Response|\Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\Routing\ResponseFactory
    {
        // Outside the try: this controller catches Exception, and abort()
        // throws one - the 404 would otherwise reach the browser as a 422.
        $this->abortIfPosOnly($product);

        try {
            $found = $this->productService->showWithTrashed($product, $request);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => PublicErrorMessage::of($exception)], 422);
        }

        abort_if($found === null, 404);

        return new SimpleProductDetailsResource($found);
    }

    public function mostPopularProducts(PaginateRequest $request): \Illuminate\Http\Response|\Illuminate\Http\Resources\Json\AnonymousResourceCollection|\Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\Routing\ResponseFactory
    {
        try {
            return SimpleProductResource::collection($this->productService->mostPopularProducts($request));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => PublicErrorMessage::of($exception)], 422);
        }
    }

    public function categoryWiseProducts(CategoryWiseProductRequest $request): \Illuminate\Foundation\Application|\Illuminate\Http\Response|ProductRelationResource|\Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\Routing\ResponseFactory
    {
        try {
            return new ProductRelationResource($this->productService->categoryWiseProducts($request));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => PublicErrorMessage::of($exception)], 422);
        }
    }

    public function flashSaleProducts(PaginateRequest $request): \Illuminate\Foundation\Application|\Illuminate\Http\Response|\Illuminate\Http\Resources\Json\AnonymousResourceCollection|\Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\Routing\ResponseFactory
    {
        try {
            return SimpleProductResource::collection($this->productService->flashSaleProducts($request));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => PublicErrorMessage::of($exception)], 422);
        }
    }

    public function offerProducts(PaginateRequest $request): \Illuminate\Foundation\Application|\Illuminate\Http\Response|\Illuminate\Http\Resources\Json\AnonymousResourceCollection|\Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\Routing\ResponseFactory
    {
        try {
            return SimpleProductResource::collection($this->productService->offerProducts($request));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => PublicErrorMessage::of($exception)], 422);
        }
    }

    public function wishlistProducts(PaginateRequest $request): \Illuminate\Foundation\Application|\Illuminate\Http\Response|\Illuminate\Http\Resources\Json\AnonymousResourceCollection|\Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\Routing\ResponseFactory
    {
        try {
            return SimpleProductResource::collection($this->productService->wishlistProducts($request));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => PublicErrorMessage::of($exception)], 422);
        }
    }

    /**
     * A POS-only product is stocked for the till, not the website. Every
     * listing already hides it, so this is the direct-link case: someone who
     * kept the URL, or a link shared before the product was switched over.
     */
    private function abortIfPosOnly(Product $product): void
    {
        abort_if($product->pos_only == Ask::YES, 404);
    }

    public function relatedProducts(Product $product, PaginateRequest $request): \Illuminate\Foundation\Application|\Illuminate\Http\Response|\Illuminate\Http\Resources\Json\AnonymousResourceCollection|\Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\Routing\ResponseFactory
    {
        try {
            return SimpleProductResource::collection($this->productService->relatedProducts($product, $request));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => PublicErrorMessage::of($exception)], 422);
        }
    }
}
