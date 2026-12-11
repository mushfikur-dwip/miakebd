<?php

namespace App\Support;

use App\Services\TelegramNotifier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Tells the shop when Meta or TikTok stops accepting the website's ad events,
 * and again when it takes them back.
 *
 * From 18 Nov 2026 Meta refused every server event: the Conversions API token
 * had lost its access to the dataset. The sender dropped each refused event,
 * the refusals were logged as warnings, and the live server only writes
 * errors (LOG_LEVEL=error) - so for a day and a half nothing anywhere said
 * that the ads had lost their server-side signal. The senders now keep those
 * events, and this puts one error line an hour in the log and one Telegram
 * message a day in the shop's chat until the platform accepts them again.
 */
class AdEventsAlert
{
    /** One Telegram message a day while it lasts, not one a minute. */
    public const REMIND_EVERY = 86400;

    /** One error line an hour in laravel.log. */
    public const LOG_EVERY = 3600;

    /** What usually fixes it, in the words of each platform's own screens. */
    private const FIX = [
        'Meta'   => 'Usually the access token: Events Manager -> the Suglow dataset -> Settings -> Conversions API -> Generate access token, then put it in META_CAPI_TOKEN in the server .env.',
        'TikTok' => 'Usually the access token: TikTok Events Manager -> the pixel -> Settings -> Generate Access Token, then put it in TIKTOK_EVENTS_TOKEN in the server .env.',
    ];

    /**
     * The platform refused events for a reason that is not the events' fault
     * (token, permissions). They are being kept; say so, without flooding.
     */
    public static function refused(string $platform, string $reason): void
    {
        try {
            $key = self::key($platform);

            Cache::add("{$key}:since", now()->timestamp);

            if (Cache::add("{$key}:logged", 1, self::LOG_EVERY)) {
                Log::error("{$platform} is refusing the website's ad events; they are kept and retried every minute. {$platform} says: {$reason}");
            }

            if (Cache::add("{$key}:alerted", 1, self::REMIND_EVERY)) {
                $since = now()->setTimestamp((int) Cache::get("{$key}:since", now()->timestamp));

                app(TelegramNotifier::class)->send(implode("\n", [
                    '<b>' . TelegramNotifier::escape($platform) . " stopped accepting the website's ad events</b>",
                    'Since ' . $since->format('j M H:i') . ". They are kept and sent as soon as {$platform} accepts them again (up to 7 days old).",
                    TelegramNotifier::escape($platform) . ' says: <i>' . TelegramNotifier::escape(mb_substr($reason, 0, 300)) . '</i>',
                    TelegramNotifier::escape(self::FIX[$platform] ?? ''),
                ]), "{$platform} events refused");
            }
        } catch (\Throwable $e) {
            // An alert must never stop the sender.
        }
    }

    /** The platform accepted events. Says so once, if it had been refusing them. */
    public static function working(string $platform): void
    {
        try {
            $key   = self::key($platform);
            $since = Cache::get("{$key}:since");

            if ($since === null) {
                return;
            }

            Cache::forget("{$key}:since");
            Cache::forget("{$key}:logged");
            Cache::forget("{$key}:alerted");

            app(TelegramNotifier::class)->send(implode("\n", [
                '<b>' . TelegramNotifier::escape($platform) . " is accepting the website's ad events again</b>",
                'They had been refused since ' . now()->setTimestamp((int) $since)->format('j M H:i') . '. The ones that waited are being sent now.',
            ]), "{$platform} events working");
        } catch (\Throwable $e) {
            // An alert must never stop the sender.
        }
    }

    private static function key(string $platform): string
    {
        return 'ad-events-refused:' . strtolower($platform);
    }
}
