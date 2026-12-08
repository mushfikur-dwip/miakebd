<?php

namespace App\Support;

use App\Enums\Activity;
use App\Enums\Role;
use App\Events\SendSmsCode;
use App\Mail\StaffLoginCode;
use App\Models\User;
use App\Services\SmsManagerService;
use App\Services\SmsService;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * A second step for staff sign-ins: the password, then a code sent to the
 * account's phone (or email, when no SMS gateway is switched on).
 *
 * Customers are not asked - a shopper who has to wait for an SMS to see
 * their orders is a shopper who gives up - and a browser that has completed
 * a full sign-in before (LoginLock's signed device cookie, 90 days) is not
 * asked again, so the owner's own phone and the shop's till PC sign in as
 * they always did. Only a new device, or a stolen password used from
 * somewhere else, meets the code.
 *
 * Switched on by default; Settings > Site has the switch, and
 * `php artisan security:mfa off` is the way back in from the server when a
 * code cannot be delivered and no trusted device is at hand.
 *
 * The code never touches the database: the challenge lives in the cache for
 * ten minutes, with the code, the account, and how many guesses are left.
 */
class StaffLoginOtp
{
    public const SETTING      = 'site_staff_login_otp';
    public const TTL_MINUTES  = 10;
    public const MAX_ATTEMPTS = 5;
    public const MAX_SENDS    = 3;
    public const DIGITS       = 6;

    public static function enabled(): bool
    {
        if (self::demo()) {
            return false;
        }

        $value = Settings::group('site')->get(self::SETTING);

        // Absent until Settings > Site is saved once after this release: on.
        return $value === null || $value === '' ? true : (int) $value === Activity::ENABLE;
    }

    public static function isStaff(User $user): bool
    {
        return $user->roles->contains(fn($role) => (int) $role->id !== Role::CUSTOMER);
    }

    public static function required(User $user, Request $request): bool
    {
        return self::enabled() && self::isStaff($user) && !LoginLock::deviceTrusted($request, $user);
    }

    /**
     * Which way the code can reach this account: sms, email, or null when
     * neither is possible (no SMS gateway switched on and no email on the
     * account).
     */
    public static function channel(User $user): ?string
    {
        if (!blank($user->phone) && self::smsReady()) {
            return 'sms';
        }

        if (!blank($user->email)) {
            return 'email';
        }

        return null;
    }

    /**
     * Sends a code and opens the challenge the code must be answered to.
     * Null when no channel can carry it - the caller decides what that means.
     *
     * @return array{challenge: string, via: string, destination: string}|null
     * @throws OtpSendLimitException when the number has had too many codes
     */
    public static function start(User $user, bool $weakPassword = false): ?array
    {
        $via = self::channel($user);
        if ($via === null) {
            return null;
        }

        $code      = (string) random_int(10 ** (self::DIGITS - 1), (10 ** self::DIGITS) - 1);
        $challenge = Str::random(48);

        self::send($user, $code, $via);

        Cache::put(self::key($challenge), [
            'user_id'       => $user->id,
            'code'          => $code,
            'via'           => $via,
            'attempts'      => 0,
            'sends'         => 1,
            'weak_password' => $weakPassword,
            'expires_at'    => now()->addMinutes(self::TTL_MINUTES)->getTimestamp(),
        ], now()->addMinutes(self::TTL_MINUTES));

        return ['challenge' => $challenge, 'via' => $via, 'destination' => self::masked($user, $via)];
    }

    /**
     * The same code again, to the same place. Limited, and the SMS allowance
     * per number (OtpSendLimit) applies as it does everywhere else.
     *
     * @return array{via: string, destination: string}
     * @throws StaffLoginOtpException|OtpSendLimitException
     */
    public static function resend(string $challenge): array
    {
        $data = self::load($challenge);

        if ($data['sends'] >= self::MAX_SENDS) {
            throw new StaffLoginOtpException(trans('all.message.login_code_resend_limit'), 429);
        }

        $user = User::find($data['user_id']);
        if (!$user) {
            Cache::forget(self::key($challenge));
            throw new StaffLoginOtpException(trans('all.message.code_is_expired'), 422);
        }

        self::send($user, $data['code'], $data['via']);

        $data['sends']++;
        self::store($challenge, $data);

        return ['via' => $data['via'], 'destination' => self::masked($user, $data['via'])];
    }

    /**
     * Answers the challenge. The account behind it on success; the challenge
     * is spent either way once the guesses run out.
     *
     * @return array{user: User, weak_password: bool}
     * @throws StaffLoginOtpException
     */
    public static function verify(string $challenge, ?string $code): array
    {
        $data = self::load($challenge);
        $code = preg_replace('/\D+/', '', (string) $code);

        if ($code === '' || !hash_equals($data['code'], $code)) {
            $data['attempts']++;

            if ($data['attempts'] >= self::MAX_ATTEMPTS) {
                Cache::forget(self::key($challenge));
                throw new StaffLoginOtpException(trans('all.message.otp_too_many_attempts'), 429);
            }

            self::store($challenge, $data);
            throw new StaffLoginOtpException(trans('all.message.code_is_invalid'), 422);
        }

        Cache::forget(self::key($challenge));

        $user = User::find($data['user_id']);
        if (!$user) {
            throw new StaffLoginOtpException(trans('all.message.code_is_expired'), 422);
        }

        return ['user' => $user, 'weak_password' => (bool) ($data['weak_password'] ?? false)];
    }

    /** The phone or address the code went to, mostly hidden: "•••• 1234", "r•••@example.com". */
    public static function masked(User $user, string $via): string
    {
        if ($via === 'sms') {
            $digits = preg_replace('/\D+/', '', (string) $user->phone);

            return '•••• ' . substr($digits, -4);
        }

        [$name, $domain] = array_pad(explode('@', (string) $user->email, 2), 2, '');

        return mb_substr($name, 0, 1) . '•••@' . $domain;
    }

    private static function smsReady(): bool
    {
        try {
            $slug = app(SmsService::class)->gateway();

            return (bool) app(SmsManagerService::class)->gateway($slug)->status();
        } catch (Throwable) {
            return false;
        }
    }

    /** @throws OtpSendLimitException */
    private static function send(User $user, string $code, string $via): void
    {
        if ($via === 'sms') {
            OtpSendLimit::assertAllowed($user->country_code, $user->phone);
            OtpSendLimit::record($user->country_code, $user->phone);
            SendSmsCode::dispatch(['phone' => $user->phone, 'code' => $user->country_code, 'token' => $code]);

            return;
        }

        try {
            Mail::to($user->email)->send(new StaffLoginCode($code));
        } catch (Throwable $e) {
            Log::warning('Staff login code could not be emailed.', ['user_id' => $user->id, 'error' => $e->getMessage()]);
        }
    }

    /** @throws StaffLoginOtpException when the challenge is unknown or over. */
    private static function load(string $challenge): array
    {
        $data = preg_match('/^[A-Za-z0-9]{48}$/', $challenge) ? Cache::get(self::key($challenge)) : null;

        if (!is_array($data) || ($data['expires_at'] ?? 0) < now()->getTimestamp()) {
            throw new StaffLoginOtpException(trans('all.message.code_is_expired'), 422);
        }

        return $data;
    }

    private static function store(string $challenge, array $data): void
    {
        Cache::put(self::key($challenge), $data, max(1, $data['expires_at'] - now()->getTimestamp()));
    }

    private static function key(string $challenge): string
    {
        return 'staff-login-otp:' . $challenge;
    }

    private static function demo(): bool
    {
        return in_array(strtolower((string) env('DEMO')), ['true', '1'], true);
    }
}
