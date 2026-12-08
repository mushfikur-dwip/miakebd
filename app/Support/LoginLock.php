<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Wrong-password limits for one login attempt (owner's decisions of
 * 2026-10-22).
 *
 * The login route is limited per IP only, so a staff account could be
 * guessed at from as many addresses as an attacker has. A plain per-account
 * lock fixed that but let anyone who knew an email or number lock its owner
 * out. So the limits are layered:
 *
 * - per account AND address: 10 wrong in 15 minutes locks that address out of
 *   that account. Someone guessing locks out themselves, not the owner.
 * - per account, all addresses together: 50 wrong in 15 minutes locks the
 *   account. That takes a real attack from many addresses.
 * - a trusted device - a browser that has signed into the account before
 *   (signed cookie, 90 days) - skips both and has its own 10 in 15 minutes.
 *   The owner on their usual phone or computer cannot be locked out by
 *   anyone, even during an attack or behind the same carrier IP.
 *
 * While locked, even the right password is refused, or the lock would still
 * let guesses through one by one.
 */
class LoginLock
{
    public const PER_ADDRESS = 10;
    public const PER_ACCOUNT = 50;
    public const PER_DEVICE  = 10;
    public const SECONDS     = 900;

    public const COOKIE      = 'suglow_known_device';
    public const COOKIE_PATH = '/api/auth';
    public const DEVICE_DAYS = 90;
    // Accounts one browser remembers - a shared shop PC signs into several.
    private const MAX_ACCOUNTS = 10;

    private function __construct(private readonly Request $request, private readonly string $account)
    {
    }

    public static function forEmail(Request $request, ?string $email): self
    {
        return new self($request, self::emailAccount($email));
    }

    public static function forPhone(Request $request, ?string $countryCode, ?string $phone): self
    {
        return new self($request, self::phoneAccount($countryCode, $phone));
    }

    /** Seconds until this login may try a password again; 0 when it may. */
    public function lockedFor(): int
    {
        $wait = 0;

        foreach ($this->buckets() as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $wait = max($wait, RateLimiter::availableIn($key), 1);
            }
        }

        return $wait;
    }

    public function failed(): void
    {
        foreach ($this->buckets() as [$key]) {
            RateLimiter::hit($key, self::SECONDS);
        }
    }

    /**
     * The right password. Clears this address's (or device's) own count; the
     * account-wide count is left to run out, so signing in does not hand an
     * attacker on other addresses a fresh 50.
     */
    public function succeeded(): void
    {
        RateLimiter::clear($this->buckets()[0][0]);
    }

    /**
     * After a password reset: the owner proved the number or address. Their
     * account-wide count and their own address's count are cleared; the
     * addresses that were guessing stay locked.
     */
    public static function clearUser(Request $request, User $user): void
    {
        foreach (self::accountsOf($user) as $account) {
            RateLimiter::clear(self::accountKey($account));
            RateLimiter::clear(self::addressKey($account, (string) $request->ip()));
        }
    }

    /**
     * Marks the browser as one this user signs in from, on both ways the
     * account can be typed (email and phone).
     */
    public static function trustDevice(Request $request, Response $response, User $user): void
    {
        $device = self::readCookie($request) ?? ['d' => Str::random(24), 'a' => []];
        $expires = now()->addDays(self::DEVICE_DAYS)->getTimestamp();

        foreach (self::accountsOf($user) as $account) {
            unset($device['a'][self::accountHash($account)]);
            $device['a'][self::accountHash($account)] = $expires;
        }

        // Newest last; keep the most recent few.
        $device['a'] = array_slice($device['a'], -self::MAX_ACCOUNTS, null, true);

        $response->headers->setCookie(Cookie::create(
            self::COOKIE,
            self::sign($device),
            $expires,
            self::COOKIE_PATH,
            null,
            $request->secure() || (bool) config('session.secure'),
            true,
            true,
            Cookie::SAMESITE_LAX
        ));
    }

    /**
     * Has this browser completed a sign-in to this account before? Staff
     * sign-ins skip the one-time code on such a device (StaffLoginOtp).
     */
    public static function deviceTrusted(Request $request, User $user): bool
    {
        $device = self::readCookie($request);
        if (!$device) {
            return false;
        }

        foreach (self::accountsOf($user) as $account) {
            if (isset($device['a'][self::accountHash($account)])) {
                return true;
            }
        }

        return false;
    }

    /** [key, limit] pairs that apply; the first is this login's own bucket. */
    private function buckets(): array
    {
        $device = self::readCookie($this->request);

        if ($device && isset($device['a'][self::accountHash($this->account)])) {
            return [[self::deviceKey($this->account, $device['d']), self::PER_DEVICE]];
        }

        return [
            [self::addressKey($this->account, (string) $this->request->ip()), self::PER_ADDRESS],
            [self::accountKey($this->account), self::PER_ACCOUNT],
        ];
    }

    /** The cookie's contents when its signature holds; expired accounts dropped. */
    private static function readCookie(Request $request): ?array
    {
        $raw = $request->cookies->get(self::COOKIE);
        if (!is_string($raw) || !str_contains($raw, '.')) {
            return null;
        }

        [$payload, $signature] = explode('.', $raw, 2);
        if (!hash_equals(self::mac($payload), $signature)) {
            return null;
        }

        $device = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);
        if (!is_array($device) || !is_string($device['d'] ?? null) || !is_array($device['a'] ?? null)) {
            return null;
        }

        $now = now()->getTimestamp();
        $device['a'] = array_filter($device['a'], fn($expires) => is_int($expires) && $expires > $now);

        return $device;
    }

    private static function sign(array $device): string
    {
        $payload = rtrim(strtr(base64_encode(json_encode($device)), '+/', '-_'), '=');

        return $payload . '.' . self::mac($payload);
    }

    private static function mac(string $payload): string
    {
        return hash_hmac('sha256', $payload, 'login-device|' . config('app.key'));
    }

    private static function accountsOf(User $user): array
    {
        return array_values(array_filter([
            blank($user->email) ? null : self::emailAccount($user->email),
            blank($user->phone) ? null : self::phoneAccount($user->country_code, $user->phone),
        ]));
    }

    private static function emailAccount(?string $email): string
    {
        return 'email|' . mb_strtolower(trim((string) $email));
    }

    // The same number however it is typed: 01712…, 1712…, 8801712….
    private static function phoneAccount(?string $countryCode, ?string $phone): string
    {
        return 'phone|' . OtpSendLimit::destination($countryCode, $phone);
    }

    private static function accountHash(string $account): string
    {
        return substr(hash('sha256', $account), 0, 32);
    }

    private static function addressKey(string $account, string $ip): string
    {
        return 'login-wrong|address|' . sha1($account . '|' . $ip);
    }

    private static function accountKey(string $account): string
    {
        return 'login-wrong|account|' . sha1($account);
    }

    private static function deviceKey(string $account, string $device): string
    {
        return 'login-wrong|device|' . sha1($account . '|' . $device);
    }
}
