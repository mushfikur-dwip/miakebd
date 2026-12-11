<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\SteadfastRequest;
use App\Http\Resources\SteadfastResource;
use App\Services\SteadfastCourier;
use App\Services\SteadfastSettingService;
use Exception;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\Response;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class SteadfastController extends AdminController implements HasMiddleware
{
    public function __construct(private SteadfastSettingService $settings)
    {
        parent::__construct();
    }

    public static function middleware(): array
    {
        return [
            new Middleware('permission:settings', only: ['index', 'update', 'check']),
        ];
    }

    public function index(): SteadfastResource|Response|Application|ResponseFactory
    {
        try {
            return new SteadfastResource($this->settings->list());
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function update(SteadfastRequest $request): SteadfastResource|Response|Application|ResponseFactory
    {
        try {
            return new SteadfastResource($this->settings->update($request));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    /** Tries the saved keys against Steadfast and reports the account balance. */
    public function check(SteadfastCourier $courier): Response|Application|ResponseFactory
    {
        return response(['data' => $courier->check()]);
    }
}
