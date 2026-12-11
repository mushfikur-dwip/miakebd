<?php

namespace App\Http\Controllers\Auth;

use Exception;
use App\Enums\Ask;
use Carbon\Carbon;
use App\Models\User;
use App\Enums\Activity;
use App\Libraries\AppLibrary;
use App\Services\MenuService;
use App\Enums\Role as EnumRole;
use Illuminate\Http\JsonResponse;
use App\Services\OtpManagerService;
use App\Services\PermissionService;
use App\Services\GuestMergeService;
use App\Services\MetaConversionsService;
use App\Services\TikTokEventsService;
use App\Http\Controllers\Controller;
use App\Http\Requests\SignupRequest;
use App\Http\Resources\MenuResource;
use App\Http\Resources\UserResource;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Dipokhalder\Settings\Facades\Settings;
use App\Http\Requests\SignupEmailRequest;
use App\Http\Requests\SignupPhoneRequest;
use App\Http\Requests\VerifyEmailRequest;
use App\Http\Requests\VerifyPhoneRequest;
use App\Http\Resources\PermissionResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\OtpProof;
use App\Support\OtpSendLimitException;

class SignupController extends Controller
{

    private OtpManagerService $otpManagerService;
    public string $token;
    public PermissionService $permissionService;
    public MenuService $menuService;
    public GuestMergeService $guestMergeService;

    public function __construct(OtpManagerService $otpManagerService, PermissionService $permissionService, MenuService $menuService, GuestMergeService $guestMergeService)
    {
        $this->otpManagerService = $otpManagerService;
        $this->permissionService = $permissionService;
        $this->menuService = $menuService;
        $this->guestMergeService = $guestMergeService;
    }

    public function otpPhone(
        SignupPhoneRequest $request
    ): \Illuminate\Http\Response|\Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\Routing\ResponseFactory {
        try {
            $this->otpManagerService->otpPhone($request);
            return response(['status' => true, 'message' => trans("all.message.check_your_phone_for_code")]);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], $exception instanceof OtpSendLimitException ? 429 : 422);
        }
    }

    public function otpEmail(
        SignupEmailRequest $request
    ): \Illuminate\Http\Response|\Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\Routing\ResponseFactory {
        try {
            $this->otpManagerService->otpEmail($request);
            return response(['status' => true, 'message' => trans("all.message.check_your_email_for_code")]);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function verifyPhone(
        VerifyPhoneRequest $request
    ): JsonResponse {
        try {
            $proof = $this->otpManagerService->verifyPhone($request);
            return new JsonResponse([
                'status' => true,
                'message' => trans('all.message.otp_verify_success'),
                // Carried by this browser to register and login-verify, which
                // refuse without it (OtpProof).
                'proof' => is_string($proof) ? $proof : null,
            ]);
        } catch (Exception $exception) {
            return new JsonResponse(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function verifyEmail(
        VerifyEmailRequest $request
    ): JsonResponse {
        try {
            $proof = $this->otpManagerService->verifyEmail($request);
            return new JsonResponse([
                'status' => true,
                'message' => trans('all.message.otp_verify_success'),
                'proof' => is_string($proof) ? $proof : null,
            ]);
        } catch (Exception $exception) {
            return new JsonResponse(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function validateRegister(SignupRequest $request)
    {
        return response(['status' => true, 'message' => trans('all.message.the_form_is_valid')]);
    }
    public function register(SignupRequest $request)
    {

        // (int) cast: the settings store returns this value as a string, and a
        // strict === against the integer constant silently skipped the whole
        // OTP gate — which now also guards the guest-account merge below.
        if (
            !blank($request->phone) && (int) Settings::group('site')->get('site_phone_verification') === Ask::YES &&
            (env('DEMO') !== "true" && env('DEMO') !== "TRUE" && env('DEMO') !== "True" &&
                env('DEMO') !== true && env('DEMO') !== TRUE && env('DEMO') !== True && env('DEMO') !== '1' && env('DEMO') !== 1)
        ) {

            // Scoped by country code as well as phone. The merge below hands
            // over every guest order on (phone, country_code), so a gate that
            // matched on the local digits alone let a code verified under one
            // country code unlock another country code's order history.
            $otp = DB::table('otps')->where([
                ['phone', $request->post('phone')],
                ['code', $request->post('country_code')],
            ]);
            $otpCheck = $otp->first();
            // The row is deliberately left in place. signupLoginVerify() runs
            // straight after this call and needs the verified code to prove the
            // number belongs to the caller before it issues a token; it deletes
            // the row itself once consumed.
            //
            // And the proof verify-phone handed THIS browser: without it, a
            // second session that knew the number could register the account
            // under its own email and password between verify and login.
            if (!$otp->exists() || $otpCheck->is_verified != Ask::YES || !OtpProof::matches($otpCheck->proof ?? null, $request->post('proof'))) {
                return response([
                    'status'  => false,
                    'message' => trans('all.message.phone_not_verified'),
                    'errors'  => ['phone' => [trans('all.message.phone_not_verified')]],
                ], 422);
            }
        } else if (
            !blank($request->email) && (int) Settings::group('site')->get('site_email_verification') === Ask::YES &&
            (env('DEMO') !== "true" && env('DEMO') !== "TRUE" && env('DEMO') !== "True" &&
                env('DEMO') !== true && env('DEMO') !== TRUE && env('DEMO') !== True && env('DEMO') !== '1' && env('DEMO') !== 1)
        ) {

            $otp = DB::table('password_reset_tokens')->where([
                ['email', $request->post('email')],
            ]);
            $otpCheck = $otp->first();
            // Left in place for signupLoginVerify(), same reason as the phone branch.
            if (!$otp->exists() || $otpCheck->is_verified != Ask::YES || !OtpProof::matches($otpCheck->proof ?? null, $request->post('proof'))) {
                return response([
                    'status'  => false,
                    'message' => trans('all.message.email_not_verified'),
                    'errors'  => ['email' => [trans('all.message.email_not_verified')]],
                ], 422);
            }
        }


        // Stamped only when an email code was actually verified. Every signup
        // used to be marked verified - with email verification switched off,
        // that meant any address typed in, including someone else's.
        $emailVerifiedAt = !blank($request->post('email')) && DB::table('password_reset_tokens')->where([
            ['email', $request->post('email')],
            ['is_verified', Ask::YES],
        ])->exists() ? Carbon::now()->getTimestamp() : null;

        // Upgrade an existing guest record rather than creating a second user,
        // so the customer keeps the orders they placed before signing up.
        // SignupRequest scopes its uniqueness checks to is_guest = NO, so a
        // number that only has guest records is not treated as taken.
        //
        // Only for a number proven by code in THIS browser. The merge hands
        // over every order on the number, so with phone verification switched
        // off anyone who knew a customer's number could sign up with it and
        // take their guest account and order history. Without proof the
        // signup simply gets an account of its own.
        $phoneProven = false;
        if (!blank($request->post('phone')) && !blank($request->post('country_code'))) {
            $proven = DB::table('otps')->where([
                ['phone', $request->post('phone')],
                ['code', $request->post('country_code')],
                ['is_verified', Ask::YES],
            ])->first();
            $phoneProven = $proven !== null && OtpProof::matches($proven->proof ?? null, $request->post('proof'));
        }

        if ($phoneProven) {
            $guestUsers = User::where([
                'phone' => $request->post('phone'),
                'country_code' => $request->post('country_code'),
            ])->where('is_guest', Ask::YES)->orderByDesc('id')->get();

            if ($guestUsers->isNotEmpty()) {
                $primary = $guestUsers->first();

                DB::transaction(function () use ($guestUsers, $primary, $request, $emailVerifiedAt) {
                    $this->guestMergeService->merge($primary, $guestUsers);

                    $primary->name = $request->post('name');
                    $primary->email = $request->post('email');
                    $primary->password = Hash::make($request->post('password'));
                    $primary->is_guest = Ask::NO;
                    $primary->email_verified_at = $emailVerifiedAt;
                    $primary->save();
                });

                if (!$primary->hasRole(EnumRole::CUSTOMER)) {
                    $primary->assignRole(EnumRole::CUSTOMER);
                }

                // Guest tokens were issued with no verification. The row now
                // has a password and a full customer account behind it, so none
                // of them may survive the upgrade.
                $primary->tokens()->delete();

                app(MetaConversionsService::class)->completeRegistration($primary, $request);
                app(TikTokEventsService::class)->completeRegistration($primary, $request);

                return response(['status' => true, 'message' => trans('all.message.register_successfully')]);
            }
        }

        $user = User::create([
            'name' => $request->post('name'),
            'username' => AppLibrary::username($request->post('name')),
            'email' => $request->post('email'),
            'phone' => $request->post('phone'),
            'country_code' => $request->post('country_code'),
            'email_verified_at' => $emailVerifiedAt,
            'is_guest' => Ask::NO,
            'password' => Hash::make($request->post('password'))
        ]);
        $user->assignRole(EnumRole::CUSTOMER);
        if ($user) {
            // The sign-up conversion for Meta and TikTok. Queued only; never delays this reply.
            app(MetaConversionsService::class)->completeRegistration($user, $request);
            app(TikTokEventsService::class)->completeRegistration($user, $request);

            return response(['status' => true, 'message' => trans('all.message.register_successfully')]);
        } else {
            return response(['status' => false, 'message' => trans('all.message.register_not_completed')], 422);
        }
    }

    public function signupLoginVerify(Request $request)
    {
        try {
            $user = null;

            if (isset($request->phone) && !blank($request->phone)) {

                // A token is only issued when the otps table holds a verified,
                // unexpired code for this number — the code the customer just
                // entered on the verify-phone step. Without this the endpoint
                // hands out an auth token to anyone who knows a phone number.
                // The otps table has no id column, so rows are addressed by
                // phone + code (code holds the country code). otpPhone() clears
                // any earlier row for the pair before inserting, so this is
                // always at most one row.
                $otpQuery = DB::table('otps')->where([
                    ['phone', $request->post('phone')],
                    ['code', $request->post('country_code')],
                ]);

                $otp = (clone $otpQuery)->where('is_verified', Ask::YES)->first();

                // ...and only to the browser that verified it: the proof
                // verify-phone handed out. Without it any session that knew
                // the number could take the token between verify and consume.
                if (blank($otp) || !OtpProof::matches($otp->proof ?? null, $request->post('proof'))) {
                    return new JsonResponse([
                        'status' => false,
                        'message' => trans('all.message.phone_not_verified'),
                    ], 422);
                }

                $expireMinutes = (int) Settings::group('otp')->get('otp_expire_time');
                $age = (int) Carbon::now()->diffInSeconds($otp->created_at, true);

                if ($expireMinutes > 0 && $age > $expireMinutes * 60) {
                    (clone $otpQuery)->delete();

                    return new JsonResponse([
                        'status' => false,
                        'message' => trans('all.message.code_is_expired'),
                    ], 422);
                }

                // notGuest: leftover guest rows share this number and carry
                // lower ids, so an unscoped lookup would issue the token for a
                // guest account instead of the one just registered.
                $user = User::notGuest()->where([
                    'phone' => $request->phone,
                    'country_code' => $request->country_code,
                ])->first();

                // One code, one login. Consumed BY HASH: of two requests racing
                // with the same proof only the delete that finds the row wins.
                if ((clone $otpQuery)->where(OtpProof::FIELD, OtpProof::hash((string) $request->post('proof')))->delete() === 0) {
                    return new JsonResponse([
                        'status' => false,
                        'message' => trans('all.message.phone_not_verified'),
                    ], 422);
                }

            } else {

                $verified = DB::table('password_reset_tokens')->where([
                    ['email', $request->post('email')],
                    ['is_verified', Ask::YES],
                ])->first();

                // Same rule as the phone branch: the verifying browser's proof.
                if (blank($verified) || !OtpProof::matches($verified->proof ?? null, $request->post('proof'))) {
                    return new JsonResponse([
                        'status' => false,
                        'message' => trans('all.message.email_not_verified'),
                    ], 422);
                }

                // Same expiry rule as the phone branch. Without it a row
                // verified weeks ago still issues a full auth token: these rows
                // are keyed on the email address and survive until consumed, so
                // every abandoned signup left a permanent login credential.
                $emailExpireMinutes = (int) Settings::group('otp')->get('otp_expire_time');
                $emailAge = (int) Carbon::now()->diffInSeconds($verified->created_at, true);

                if ($emailExpireMinutes > 0 && $emailAge > $emailExpireMinutes * 60) {
                    DB::table('password_reset_tokens')->where('email', $request->post('email'))->delete();

                    return new JsonResponse([
                        'status' => false,
                        'message' => trans('all.message.code_is_expired'),
                    ], 422);
                }

                $user = User::notGuest()->where(['email' => $request->email])->first();

                // Consumed by hash, as in the phone branch.
                if (DB::table('password_reset_tokens')->where('email', $request->post('email'))
                        ->where(OtpProof::FIELD, OtpProof::hash((string) $request->post('proof')))->delete() === 0) {
                    return new JsonResponse([
                        'status' => false,
                        'message' => trans('all.message.email_not_verified'),
                    ], 422);
                }
            }

            if ($user) {
                Auth::guard('web')->loginUsingId($user->id);
                $this->token = $user->createToken(\App\Support\TokenIdle::nameFor($user))->plainTextToken;
                $permission = PermissionResource::collection($this->permissionService->permission($user->roles[0]));
                $defaultPermission = AppLibrary::defaultPermission($permission);
                $response = new JsonResponse([
                    'status' => true,
                    'message' => trans('all.message.register_successfully'),
                    'token' => $this->token,
                    'user' => new UserResource($user),
                    'menu' => MenuResource::collection(collect($this->menuService->menu($user->roles[0]))),
                    'permission' => $permission,
                    'defaultPermission' => $defaultPermission,
                ], 201);

                // A browser that just proved the number is one the account
                // signs in from (LoginLock), and the shop's own JavaScript
                // gets the token as an HttpOnly cookie (AuthCookie).
                // Shoppers only: a code alone must not switch the staff second
                // step off for this browser for the next ninety days.
                if (!\App\Support\StaffLoginOtp::isStaff($user)) {
                    \App\Support\LoginLock::trustDevice($request, $response, $user);
                }

                return \App\Support\AuthCookie::issue($response, $request, $this->token);
            } else {
                return response(['status' => false, 'message' => trans('all.message.register_not_completed')], 422);
            }
        } catch (Exception $exception) {
            return new JsonResponse(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }
}
