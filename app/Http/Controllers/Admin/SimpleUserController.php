<?php

namespace App\Http\Controllers\Admin;

use Exception;
use App\Enums\Role as EnumRole;
use App\Services\SimpleUserService;
use App\Http\Resources\SimpleUserResource;
use App\Http\Requests\PaginateRequest;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class SimpleUserController extends AdminController implements HasMiddleware
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */

    private SimpleUserService $simpleUserService;

    public function __construct(SimpleUserService $simpleUserService)
    {
        parent::__construct();
        $this->simpleUserService = $simpleUserService;
    }

    /**
     * Listed every account on the site to anyone holding a sanctum token,
     * which every logged-in shopper does - a free customer roster.
     *
     * The till's customer box loads from here too (and the POS orders page's
     * customer filter), so running the till is enough to read it - a manager
     * or cashier without the customers permission got a 403 and an empty box,
     * no customer and so no sale. index() keeps those callers to customers.
     */
    public static function middleware(): array
    {
        return [
            new Middleware('permission:customers|pos|pos-orders', only: ['index']),
        ];
    }

    public function index(PaginateRequest $request)
    {
        try {
            // Without the customers permission the list is the till's
            // customer list and nothing more: never the staff accounts,
            // whatever role_id was asked for.
            if (!$request->user()?->checkPermissionTo('customers')) {
                $request->merge(['role_id' => EnumRole::CUSTOMER]);
            }

            return SimpleUserResource::collection($this->simpleUserService->list($request));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }
}
