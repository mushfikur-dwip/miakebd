<?php

namespace App\Http\Controllers\Admin;

use App\Services\SoldBeyondStockService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * The "Sold beyond stock" report (2026-10-31): which items were sold past
 * recorded stock, how many units, in how many orders, and those orders.
 * Behind the Stock permission; branch staff see their own branches.
 */
class SoldBeyondStockController extends AdminController implements HasMiddleware
{
    private SoldBeyondStockService $service;

    public function __construct(SoldBeyondStockService $service)
    {
        parent::__construct();
        $this->service = $service;
    }

    public static function middleware(): array
    {
        return [
            new Middleware('permission:stock', only: ['index', 'orders']),
        ];
    }

    public function index(Request $request): \Illuminate\Http\Response
    {
        try {
            return response(['data' => $this->service->items($request->only('from_date', 'to_date', 'outlet_id'))]);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function orders(Request $request): \Illuminate\Http\Response
    {
        try {
            return response(['data' => $this->service->orders(
                $request->only('from_date', 'to_date', 'outlet_id', 'item_type', 'item_id')
            )]);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }
}
