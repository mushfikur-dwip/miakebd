<?php

namespace App\Http\Controllers\Admin;


use Exception;
use App\Enums\VideoProvider;
use App\Support\FacebookVideoLink;
use App\Models\Product;
use App\Models\ProductVideo;
use App\Services\ProductVideoService;
use App\Http\Requests\PaginateRequest;
use App\Http\Requests\ProductVideoRequest;
use App\Http\Resources\ProductVideoResource;
use Illuminate\Routing\Controllers\Middleware;
use App\Http\Controllers\Admin\AdminController;
use Illuminate\Routing\Controllers\HasMiddleware;

class ProductVideoController extends AdminController implements HasMiddleware
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */

    private ProductVideoService $productVideoService;

    public function __construct(ProductVideoService $productVideoService)
    {
        parent::__construct();
        $this->productVideoService = $productVideoService;
    }

    public static function middleware(): array
    {
        return [
            new Middleware('permission:products_show', only: ['index']),
            // Writes. These are the same keys the Vue list already gates its
            // Add / Edit / Delete buttons on (ProductVideoListComponent), so
            // the screen and the API now agree.
            new Middleware('permission:products_create', only: ['store']),
            new Middleware('permission:products_edit', only: ['update']),
            new Middleware('permission:products_delete', only: ['destroy']),
        ];
    }

    public function index(PaginateRequest $request, Product $product)
    {
        try {
            return ProductVideoResource::collection($this->productVideoService->list($request, $product));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(ProductVideoRequest $request, Product $product): ProductVideoResource | \Illuminate\Http\Response
    {
        try {
            return $this->withPlayabilityWarning(new ProductVideoResource($this->productVideoService->store($request, $product)));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    /**
     * Facebook only plays a reel on other websites when its audience is
     * Public; otherwise customers see "Video unavailable" in its place. The
     * admin hears it now rather than from a customer. Saved regardless: the
     * answer comes from Facebook's view of this server, which can be wrong.
     */
    private function withPlayabilityWarning(ProductVideoResource $resource): ProductVideoResource
    {
        $video = $resource->resource;
        if ((int) $video->video_provider === VideoProvider::FACEBOOK && FacebookVideoLink::playable($video->link) === false) {
            $resource->additional(['warning' => trans('all.message.facebook_video_not_playable')]);
        }

        return $resource;
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(ProductVideoRequest $request, Product $product, ProductVideo $productVideo): ProductVideoResource | \Illuminate\Http\Response
    {
        try {
            return $this->withPlayabilityWarning(new ProductVideoResource($this->productVideoService->update($request, $product, $productVideo)));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy(Product $product, ProductVideo $productVideo)
    {
        try {
            $this->productVideoService->destroy($product, $productVideo);
            return response('', 202);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }
}
