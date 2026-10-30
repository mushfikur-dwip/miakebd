<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\SearchLogListRequest;
use App\Http\Resources\SearchLogResource;
use App\Models\SearchLog;
use App\Services\SearchLogService;
use Exception;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class SearchLogController extends AdminController implements HasMiddleware
{
    private SearchLogService $service;

    public function __construct(SearchLogService $service)
    {
        parent::__construct();
        $this->service = $service;
    }

    public static function middleware(): array
    {
        return [
            new Middleware('permission:products'),
        ];
    }

    public function index(SearchLogListRequest $request)
    {
        try {
            return SearchLogResource::collection($this->service->list($request));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function destroy(SearchLog $searchLog)
    {
        try {
            $this->service->destroy($searchLog);

            return response(['status' => true, 'message' => 'Deleted']);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }
}
