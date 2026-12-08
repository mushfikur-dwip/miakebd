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
use App\Support\AuthCookie;
use App\Support\LoginLock;
use App\Support\OtpSendLimitException;
use App\Support\StaffLoginOtp;
use App\Support\StaffLoginOtpException;
use App\Support\TokenIdle;
use App\Support\WeakPasswords;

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

        // An employee kept only to be credited with till sales ("Sale By")
        // has no sign-in, whatever password was typed. See EmployeeService.
        if (!$user->can_login) {
            return new JsonResponse([
                'errors' => ['validation' => trans('all.message.login_not_allowed')]
            ], 400);
        }

        // Checked before minting: a token was being written for role-less
        // accounts too, left behind in personal_access_tokens after the 400.
        if (!isset($user->roles[0])) {
            return new JsonResponse([
                'errors' => ['validation' => trans('all.message.role_exist')]
            ], 400);
        }

        // The install's 123456 and friends. Not refused - the owner must not
        // be locked out of their own shop - but said out loud, here and in
        // `security:audit`, until it is changed.
        $weakPassword = StaffLoginOtp::isStaff($user) && WeakPasswords::isWeak($request['password']);

        // Staff on a browser that has not signed in before: the password was
        // right, but a code sent to the account's phone (or email) has to be
        // answered before any token exists. See StaffLoginOtp.
        if (StaffLoginOtp::required($user, $request)) {
            try {
                $sent = StaffLoginOtp::start($user, $weakPassword);
            } catch (OtpSendLimitException $e) {
                return new JsonResponse(['errors' => ['validation' => $e->getMessage()]], 429);
            }

            if ($sent !== null) {
                return new JsonResponse([
                    'status'       => true,
                    'mfa_required' => true,
                    'challenge'    => $sent['challenge'],
                    'via'          => $sent['via'],
                    'destination'  => $sent['destination'],
                    'message'      => trans('all.message.login_code_sent', ['destination' => $sent['destination']]),
                ], 202);
            }

            // No SMS gateway on and no email on the account: nothing can carry
            // a code, so the password stands alone. security:audit says so.
            \Illuminate\Support\Facades\Log::warning('Staff signed in without a second step: no way to deliver a code.', ['user_id' => $user->id]);
        }

        return $this->signedIn($user, $request, $weakPassword);
    }

    /** The second step of a staff sign-in: the code sent by login(). */
    public function loginOtp(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'challenge' => ['required', 'string', 'max:64'],
            'token'     => ['required', 'string', 'max:12'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse(['errors' => $validator->errors()], 422);
        }

        try {
            $answer = StaffLoginOtp::verify((string) $request['challenge'], (string) $request['token']);
        } catch (StaffLoginOtpException $e) {
            return new JsonResponse(['errors' => ['validation' => $e->getMessage()]], $e->getCode() ?: 422);
        }

        $user = $answer['user'];

        if ((int) $user->status === Status::INACTIVE || !isset($user->roles[0])) {
            return new JsonResponse(['errors' => ['validation' => trans('all.message.credentials_invalid')]], 400);
        }

        // Sign-in withdrawn between the password and the code.
        if (!$user->can_login) {
            return new JsonResponse(['errors' => ['validation' => trans('all.message.login_not_allowed')]], 400);
        }

        return $this->signedIn($user, $request, $answer['weak_password']);
    }

    /** The same code again. */
    public function loginOtpResend(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'challenge' => ['required', 'string', 'max:64'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse(['errors' => $validator->errors()], 422);
        }

        try {
            $sent = StaffLoginOtp::resend((string) $request['challenge']);
        } catch (StaffLoginOtpException $e) {
            return new JsonResponse(['errors' => ['validation' => $e->getMessage()]], $e->getCode() ?: 422);
        } catch (OtpSendLimitException $e) {
            return new JsonResponse(['errors' => ['validation' => $e->getMessage()]], 429);
        }

        return new JsonResponse([
            'status'      => true,
            'via'         => $sent['via'],
            'destination' => $sent['destination'],
            'message'     => trans('all.message.login_code_sent', ['destination' => $sent['destination']]),
        ]);
    }

    /**
     * Moves a token the browser still holds in its own storage - issued
     * before the HttpOnly cookie existed - into the cookie, so nobody is
     * signed out by the change. The page forgets the token once this answers.
     */
    public function cookie(Request $request): JsonResponse
    {
        $token = (string) $request->bearerToken();
        if ($token === '' || !$request->user()) {
            return new JsonResponse(['status' => false], 401);
        }

        $response = new JsonResponse(['status' => true]);
        $response->headers->setCookie(AuthCookie::make($request, $token));

        return $response;
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()?->currentAccessToken();
        if ($token instanceof \Laravel\Sanctum\PersonalAccessToken) {
            $token->delete();
        }

        $response = new JsonResponse([
            'message' => trans('all.message.logout_success')
        ], 200);

        AuthCookie::clear($response, $request);

        return $response;
    }

    /** Mints the token and builds the sign-in answer; every way in ends here. */
    private function signedIn(User $user, Request $request, bool $weakPassword = false): JsonResponse
    {
        $this->token = $user->createToken(TokenIdle::nameFor($user))->plainTextToken;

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
            'weak_password'     => $weakPassword,
        ], 201);

        // From now on this browser is one the account signs in from: other
        // people's wrong guesses cannot lock it out, and a staff member is not
        // asked for a code on it again.
        LoginLock::trustDevice($request, $response, $user);

        return AuthCookie::issue($response, $request, $this->token);
    }
}
