<?php

namespace App\Support;

use Illuminate\Support\Facades\RateLimiter;

/**
 * How many SMS codes one phone number may be sent: 3 in 15 minutes and 8 in
 * a day (owner's decision, 2026-10-22).
 *
 * The routes are only limited per IP, so anyone could make the shop text any
 * number over and over - signup, guest checkout and forgot-password all send
 * one - bombing that person and running up the SMS bill. These limits follow
 * the number, whatever address the requests come from. A refused request does
 * not touch the code already sent, so it stays usable.
 */
class OtpSendLimit
{
    public const PER_WINDOW     = 3;
    public const WINDOW_SECONDS = 900;
    public const PER_DAY        = 8;
    public const DAY_SECONDS    = 86400;

    /**
     * @throws OtpSendLimitException
     */
    public static function assertAllowed(?string $countryCode, ?string $phone): void
    {
        $number = self::destination($countryCode, $phone);

        $day = self::key('day', $number);
        if (RateLimiter::tooManyAttempts($day, self::PER_DAY)) {
            $hours = max(1, (int) ceil(RateLimiter::availableIn($day) / 3600));

            throw new OtpSendLimitException(trans('all.message.otp_send_daily_limit', ['hours' => $hours]), RateLimiter::availableIn($day));
        }

        $window = self::key('window', $number);
        if (RateLimiter::tooManyAttempts($window, self::PER_WINDOW)) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($window) / 60));

            throw new OtpSendLimitException(trans('all.message.otp_send_limit', ['minutes' => $minutes]), RateLimiter::availableIn($window));
        }
    }

    public static function record(?string $countryCode, ?string $phone): void
    {
        $number = self::destination($countryCode, $phone);

        RateLimiter::hit(self::key('window', $number), self::WINDOW_SECONDS);
        RateLimiter::hit(self::key('day', $number), self::DAY_SECONDS);
    }

    /**
     * The number the SMS actually goes to, the way the BulkSMSBD gateway
     * builds it: "+880" / "880" / "0880" and "01712…" / "1712…" /
     * "8801712…" are all one phone, so writing it differently does not buy
     * a fresh allowance.
     */
    public static function destination(?string $countryCode, ?string $phone): string
    {
        $countryCode = ltrim((string) preg_replace('/\D+/', '', (string) $countryCode), '0');
        $phone       = (string) preg_replace('/\D+/', '', (string) $phone);

        if (str_starts_with($phone, '880')) {
            return $phone;
        }

        return ($countryCode === '' ? '880' : $countryCode) . ltrim($phone, '0');
    }

    private static function key(string $period, string $number): string
    {
        return 'otp-sms|' . $period . '|' . $number;
    }
}
