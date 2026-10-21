<?php

namespace App\Http\Controllers\Auth;


use App\Models\User;
use App\Enums\Status;
use Illuminate\Http\Request;
use App\Libraries\AppLibrary;
use App\Services\MenuService;
use Illuminate\Http\JsonResponse;
use App\Services\PermissionService;
use App\Http\Controllers\Controller;
use App\Http\Resources\MenuResource;
use App\Http\Resources\UserResource;
use Illuminate\Support\Facades\Auth;
use App\Services\DefaultAccessService;
use Illuminate\Support\Facades\Validator;
use App\Http\Resources\PermissionResource;
use App\Support\LoginLock;

class LoginController extends Controller
{
    public string $token;
    public DefaultAccessService $defaultAccessService;
    public PermissionService $permissionService;
    public MenuService $menuService;

    public function __construct(
        MenuService          $menuService,
        PermissionService    $permissionService,
        DefaultAccessService $defaultAccessService
    ) {
        $this->menuService          = $menuService;
        $this->permissionService    = $permissionService;
        $this->defaultAccessService = $defaultAccessService;
    }

    /**
     * @throws \Exception
     */
    public function login(Request $request): JsonResponse
    {
        $validator = Validator::make(
            $request->all(),
            [
                'email'        => $request['phone'] ? ['nullable', 'string', 'email', 'max:255'] : ['required', 'string', 'email', 'max:255'],
                'phone'        => $request['email'] ? ['nullable', 'string', 'max:20'] : ['required', 'string', 'max:20'],
                'country_code' => $request['email'] ? ['nullable', 'string', 'max:20'] : ['required', 'string', 'max:20'],
                'password'     => ['required', 'string', 'min:6'],
            ],
        );

        if ($validator->fails()) {
            if (!$request['email'] && !$request['phone']) {
                return new JsonResponse([
                    'errors' => [
                        'email_or_phone' => trans('all.message.email_or_phone_required'),
                    ] + $validator->errors()->toArray()
                ], 422);
            } else {
                return new JsonResponse([
                    'errors' => $validator->errors()
                ], 422);
            }
        }

        // Wrong passwords are counted against the account typed - per address,
        // per account, or per trusted device: see LoginLock. While locked,
        // even the right password is refused.
        $lock = $request['email']
            ? LoginLock::forEmail($request, $request['email'])
            : LoginLock::forPhone($request, $request['country_code'], $request['phone']);

        if ($seconds = $lock->lockedFor()) {
            return new JsonResponse([
                'errors' => ['validation' => trans('all.message.login_too_many_attempts', ['minutes' => (int) ceil($seconds / 60)])]
            ], 429, ['Retry-After' => (string) $seconds]);
        }

        $request->merge(['status' => Status::ACTIVE]);

        // Guest checkout can leave several rows on one phone number, none of
        // which has a usable password, and their ids are lower than the row the
        // customer eventually signs up with — so an unscoped lookup returns a
        // guest first and fails the login of the real account behind it.
        // Auth::attempt() runs a Closure credential against its query builder.
        $notGuest = fn($query) => $query->notGuest();

        if ($request['email']) {
            if (!Auth::guard('web')->attempt($request->only('email', 'password', 'status') + ['is_guest' => $notGuest])) {
                $lock->failed();

                return new JsonResponse([
                    'errors' => ['validation' => trans('all.message.credentials_invalid')]
                ], 400);
            }
            $user = User::notGuest()->where('email', $request['email'])->first();
        } else {
            if (!Auth::guard('web')->attempt($request->only('country_code', 'phone', 'password', 'status') + ['is_guest' => $notGuest])) {
                $lock->failed();

                return new JsonResponse([
                    'errors' => ['validation' => trans('all.message.credentials_invalid')]
                ], 400);
            }
            $user = User::notGuest()->where([
                'phone' => $request['phone'],
                'country_code' => $request->country_code,
            ])->first();
        }

        $lock->succeeded();

        // Checked before minting: a token was being written for role-less
        // accounts too, left behind in personal_access_tokens after the 400.
        if (!isset($user->roles[0])) {
            return new JsonResponse([
                'errors' => ['validation' => trans('all.message.role_exist')]
            ], 400);
        }

        $this->token = $user->createToken('auth_token')->plainTextToken;

        $permission        = PermissionResource::collection($this->permissionService->permission($user->roles[0]));
        $defaultPermission = AppLibrary::defaultPermission($permission);
        $defaultMenu       = (object)AppLibrary::defaultMenu($this->menuService->menu($user->roles[0]), $defaultPermission);

        $response = new JsonResponse([
            'message'           => trans('all.message.login_success'),
            'token'             => $this->token,
            'user'              => new UserResource($user),
            'menu'              => MenuResource::collection(collect($this->menuService->menu($user->roles[0]))),
            'permission'        => $permission,
            'defaultPermission' => $defaultPermission,
            'defaultMenu'       => $defaultMenu,
        ], 201);

        // From now on this browser is one the account signs in from: other
        // people's wrong guesses cannot lock it out.
        LoginLock::trustDevice($request, $response, $user);

        return $response;
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();
        return new JsonResponse([
            'message' => trans('all.message.logout_success')
        ], 200);
    }
}
