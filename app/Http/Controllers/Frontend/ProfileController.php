<?php

namespace App\Http\Controllers\Frontend;


use Illuminate\Http\Request;
use App\Libraries\AppLibrary;
use App\Services\MenuService;
use App\Services\ProfileService;
use App\Services\PermissionService;
use App\Http\Controllers\Controller;
use App\Http\Resources\MenuResource;
use App\Http\Resources\PermissionResource;
use App\Http\Resources\UserResource;
use App\Http\Requests\ProfileRequest;
use App\Http\Requests\ChangeImageRequest;
use App\Http\Requests\ChangePasswordRequest;

class ProfileController extends Controller
{

    private ProfileService $profileService;

    public function __construct(ProfileService $profileService)
    {
        $this->profileService = $profileService;
    }

    public function profile(Request $request) : UserResource | \Illuminate\Http\Response | \Illuminate\Contracts\Foundation\Application | \Illuminate\Contracts\Routing\ResponseFactory
    {
        try {
            return  new UserResource(auth()->user());
        } catch (\Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    /**
     * The signed-in account's admin sidebar and page permissions, as they are
     * NOW.
     *
     * They used to reach the browser only in the sign-in answer and were kept
     * from then on, so a permission the owner gave a role - Stock, say - never
     * reached anyone already signed in with that role, even after a reload,
     * until they signed out and in again. The admin screens fetch this on
     * every page load. Built exactly as LoginController::signedIn() builds it.
     */
    public function access(Request $request, MenuService $menuService, PermissionService $permissionService): \Illuminate\Http\JsonResponse
    {
        $role = $request->user()->roles->first();

        if (!$role) {
            return new \Illuminate\Http\JsonResponse([
                'menu' => [], 'permission' => [], 'defaultPermission' => (object) [], 'defaultMenu' => (object) [],
            ]);
        }

        $menu              = $menuService->menu($role);
        $permission        = PermissionResource::collection($permissionService->permission($role));
        $defaultPermission = AppLibrary::defaultPermission($permission);

        return new \Illuminate\Http\JsonResponse([
            'menu'              => MenuResource::collection(collect($menu)),
            'permission'        => $permission,
            'defaultPermission' => $defaultPermission,
            'defaultMenu'       => (object) AppLibrary::defaultMenu($menu, $defaultPermission),
        ]);
    }

    public function update(ProfileRequest $request) : UserResource | \Illuminate\Http\Response | \Illuminate\Contracts\Foundation\Application | \Illuminate\Contracts\Routing\ResponseFactory
    {
        try {
            return  new UserResource($this->profileService->update($request));
        } catch (\Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function changePassword(ChangePasswordRequest $request) : UserResource | \Illuminate\Http\Response | \Illuminate\Contracts\Foundation\Application | \Illuminate\Contracts\Routing\ResponseFactory
    {
        try {
            return  new UserResource($this->profileService->changePassword($request));
        } catch (\Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function changeImage(ChangeImageRequest $request) : UserResource | \Illuminate\Http\Response | \Illuminate\Contracts\Foundation\Application | \Illuminate\Contracts\Routing\ResponseFactory
    {
        try {
            return new UserResource($this->profileService->changeImage($request));
        } catch (\Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }
}
