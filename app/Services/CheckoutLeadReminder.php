<?php

namespace App\Services;

use App\Enums\SwitchBox;
use App\Models\CheckoutLead;
use App\Models\NotificationAlert;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The one text a shopper gets after leaving checkout unfinished: "your order
 * is waiting", with a link that brings the basket back (the /c/{code} page,
 * App\Services\CheckoutLeadBasket). Run every minute by `checkout-leads:sms`.
 *
 * Who is texted - candidates():
 * - still an open lead nobody on staff has touched (status New), with a
 *   basket, never texted before;
 * - quiet for 5 to 30 minutes. Younger is still typing; older is a text
 *   that arrives out of nowhere, and a backlog (the cron was down, a limit
 *   held the queue) must never be replayed hours later;
 * - when the shopper pressed Confirm Order, quiet for 15 minutes: an online
 *   payment that has not come back yet is not an order to the database, and
 *   someone typing a bKash PIN must not be told their order is unfinished;
 * - the number has had no reminder in the last 7 days and has not told
 *   staff "Not interested" in the last 90. Anyone can type any number into
 *   checkout, so this is also what keeps a stranger from being texted again
 *   and again.
 *
 * `sms_sent_at` is the claim: stamped (with the link's code) in one UPDATE
 * that only succeeds while the column is still empty, before the message is
 * handed over. Cron and the traffic-driven fallback can overlap; only the
 * run that changed the row sends. A lead gets one try: a refused or failed
 * message is recorded in `sms_failure` and never retried, and the run stops
 * there, so an empty SMS balance costs one shopper's reminder a minute, not
 * the whole queue's.
 *
 * At most 20 texts in any hour and 100 in any day, shop-wide, counted from
 * the rows themselves (a cache counter would be wiped by the
 * `optimize:clear` every deploy runs). Leads a limit holds back are left
 * unclaimed and simply age out of the window.
 *
 * Nothing is stamped while the reminder is paused - the Notification Alert
 * row is missing, switched off or blank, or no SMS gateway is on - so nobody
 * uses up their one reminder while there is nothing to send.
 */
class CheckoutLeadReminder
{
    /** The Settings > Notification Alert row: the switch and the text. */
    public const ALERT = 'incomplete_order_reminder_message';

    public const DEFAULT_MESSAGE = 'Suglow: Your order is waiting! Complete it in one tap: {link}';

    public const IDLE_MINUTES = 5;

    /** After Confirm Order: the shopper may still be on the payment page. */
    public const CONFIRM_IDLE_MINUTES = 15;

    public const MAX_IDLE_MINUTES = 30;

    public const PER_PHONE_DAYS = 7;

    public const NOT_INTERESTED_DAYS = 90;

    public const HOURLY_LIMIT = 20;

    public const DAILY_LIMIT = 100;

    /** Leads looked at per run, oldest idle first. */
    public const PER_RUN = 20;

    /** How long the link in the message keeps opening the basket. */
    public const LINK_DAYS = 7;

    public const CODE_LENGTH = 8;

    /**
     * App\Support\PosReceipt's alphabet: no vowels, so a code never spells a
     * word in a customer's message; no 0/O, 1/l/I.
     */
    private const ALPHABET = '23456789BCDFGHJKMNPQRSTVWXYZbcdfghjkmnpqrstvwxyz';

    /** What {name} becomes when the shopper typed none. Plain letters on purpose - see message(). */
    private const NO_NAME = 'Customer';

    public function __construct(private TelegramNotifier $telegram)
    {
    }

    /**
     * $onCandidate (dry runs only) is called with each lead that would be
     * texted. A dry run lists them whatever the switch says, and neither
     * sends nor stamps.
     *
     * @return array{sent: int, failed: int, held: int, paused: ?string}
     *         `paused` is 'switch' (no text to send) or 'gateway' (no SMS
     *         company switched on); `held` is how many a limit left waiting.
     */
    public function run(bool $dryRun = false, ?callable $onCandidate = null): array
    {
        $result = ['sent' => 0, 'failed' => 0, 'held' => 0, 'paused' => null];

        $template = $this->template();
        $sms      = $template === null ? null : $this->gateway();

        if ($template === null) {
            $result['paused'] = 'switch';
        } elseif ($sms === null) {
            $result['paused'] = 'gateway';
        }

        if ($dryRun) {
            foreach ($this->candidates() as $lead) {
                if ($onCandidate) {
                    $onCandidate($lead);
                }
                $result['sent']++;
            }

            return $result;
        }

        if ($result['paused'] !== null) {
            return $result;
        }

        $leads = $this->candidates();

        if ($leads->isEmpty()) {
            return $result;
        }

        [$allowance, $limit] = $this->allowance();

        foreach ($leads as $index => $lead) {
            if ($allowance <= 0) {
                // Stop here, not just skip this one: everyone from here on
                // stays unclaimed.
                $result['held'] = $leads->count() - $index;
                $this->tellOnce('limit', '<b>Incomplete order SMS: limit reached</b>' . "\n"
                    . 'The limit of ' . TelegramNotifier::escape($limit) . ' was reached, so '
                    . $result['held'] . ' shopper(s) waiting now are not being texted.');

                break;
            }

            $code = $this->unusedCode();

            if (!$this->claim($lead, $code)) {
                continue;
            }

            $failure = $this->send($sms, $lead, $template, $code);

            if ($failure !== null) {
                CheckoutLead::query()->whereKey($lead->id)->update(['sms_failure' => mb_substr($failure, 0, 190)]);
                $result['failed']++;
                $this->tellOnce('failure', '<b>Incomplete order SMS not sent</b>' . "\n"
                    . 'The SMS company answered: ' . TelegramNotifier::escape($failure));

                // Whatever refused this one (an empty balance, a dead
                // gateway) would refuse the next: leave them their reminder.
                break;
            }

            $result['sent']++;
            $allowance--;
        }

        return $result;
    }

    /**
     * Who is due a text right now, oldest idle first - see the class
     * docblock. The two per-number rules are SQL, not a filter after the
     * fetch: a number that can never be texted would otherwise sit in the
     * `limit(20)` on every run until it aged out.
     *
     * A number that has since bought (a late cash confirmation, an order
     * staff typed in) is dropped after the fetch, for these rows only.
     */
    public function candidates(): Collection
    {
        $now = now();

        $leads = CheckoutLead::query()
            ->open()
            ->where('checkout_leads.status', CheckoutLead::STATUS_NEW)
            ->whereNull('checkout_leads.sms_sent_at')
            ->whereJsonLength('checkout_leads.items', '>', 0)
            ->whereBetween('checkout_leads.last_seen_at', [
                $now->copy()->subMinutes(self::MAX_IDLE_MINUTES),
                $now->copy()->subMinutes(self::IDLE_MINUTES),
            ])
            ->where(function ($query) use ($now) {
                $query->where('checkout_leads.step', '<', CheckoutLead::STEP_CONFIRM)
                    ->orWhere('checkout_leads.last_seen_at', '<=', $now->copy()->subMinutes(self::CONFIRM_IDLE_MINUTES));
            })
            ->whereNotExists(function ($query) use ($now) {
                $query->selectRaw('1')
                    ->from('checkout_leads as texted')
                    ->whereColumn('texted.phone', 'checkout_leads.phone')
                    ->whereNotNull('texted.sms_sent_at')
                    ->whereNull('texted.sms_failure')
                    ->where('texted.sms_sent_at', '>=', $now->copy()->subDays(self::PER_PHONE_DAYS));
            })
            ->whereNotExists(function ($query) use ($now) {
                $query->selectRaw('1')
                    ->from('checkout_leads as declined')
                    ->whereColumn('declined.phone', 'checkout_leads.phone')
                    ->where('declined.status', CheckoutLead::STATUS_NOT_INTERESTED)
                    ->where('declined.last_seen_at', '>=', $now->copy()->subDays(self::NOT_INTERESTED_DAYS));
            })
            ->orderBy('checkout_leads.last_seen_at')
            ->orderBy('checkout_leads.id')
            ->limit(self::PER_RUN)
            ->get();

        CheckoutLead::refreshOrdered($leads);

        return $leads->filter(fn (CheckoutLead $lead) => blank($lead->ordered_order_id))->values();
    }

    /**
     * Stamps the lead as this run's, with its link code - only while nobody
     * else has. True for the one caller whose UPDATE changed the row.
     */
    public function claim(CheckoutLead $lead, string $code): bool
    {
        return CheckoutLead::query()
            ->whereKey($lead->id)
            ->whereNull('sms_sent_at')
            ->update(['sms_sent_at' => now(), 'sms_code' => $code]) === 1;
    }

    /**
     * The shop's text with the lead filled in. A text without {link} gets
     * the link at its end: a reminder that does not say where to go is only
     * a cost.
     *
     * {name} is the shopper's own name only when that cannot change the
     * price of the message. An SMS is 160 characters in plain letters, but
     * one letter of another script turns all of it into 70-character parts,
     * so a Bangla name in an English text would double or triple every such
     * message. In a text the shop itself wrote in Bangla the name is used
     * as typed.
     */
    public function message(CheckoutLead $lead, string $template, string $link): string
    {
        $template = trim($template);

        if (!str_contains($template, '{link}')) {
            $template .= ' {link}';
        }

        $name = trim((string) $lead->name);

        if ($name === '' || (self::isPlain($template) && !self::isPlain($name))) {
            $name = self::NO_NAME;
        }

        return strtr($template, [
            '{link}'  => $link,
            '{name}'  => $name,
            '{total}' => self::money($lead->total),
        ]);
    }

    /** The address the message carries: <site>/c/<code>. */
    public static function link(string $code): string
    {
        return rtrim((string) config('app.url'), '/') . '/c/' . $code;
    }

    public static function newCode(): string
    {
        $last = strlen(self::ALPHABET) - 1;
        $code = '';

        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, $last)];
        }

        return $code;
    }

    /** Whether a string is a code this class could have made - the basket endpoint's first check. */
    public static function looksLikeCode(string $value): bool
    {
        return preg_match('/^[' . self::ALPHABET . ']{' . self::CODE_LENGTH . '}$/', $value) === 1;
    }

    private function unusedCode(): string
    {
        do {
            $code = self::newCode();
        } while (CheckoutLead::query()->where('sms_code', $code)->exists());

        return $code;
    }

    /** The shop's text, or null when there is none to send (row missing, switched off, blank). */
    private function template(): ?string
    {
        $alert = NotificationAlert::where('language', self::ALERT)->first();

        if (!$alert || (int) $alert->sms !== SwitchBox::ON || trim((string) $alert->sms_message) === '') {
            return null;
        }

        return (string) $alert->sms_message;
    }

    /** The SMS company the shop has switched on, or null when there is none (or it cannot be set up). */
    private function gateway(): ?SmsManagerService
    {
        try {
            $sms = app(SmsManagerService::class)->gateway(app(SmsService::class)->gateway());

            return $sms->status() ? $sms : null;
        } catch (\Throwable $exception) {
            return null;
        }
    }

    /**
     * How many more texts this run may send, and the limit that is the
     * tighter one (for the note to the owner).
     *
     * @return array{0: int, 1: string}
     */
    private function allowance(): array
    {
        $hour = self::HOURLY_LIMIT - CheckoutLead::query()->texted()->where('sms_sent_at', '>=', now()->subHour())->count();
        $day  = self::DAILY_LIMIT - CheckoutLead::query()->texted()->where('sms_sent_at', '>=', now()->subDay())->count();

        return $hour <= $day
            ? [$hour, self::HOURLY_LIMIT . ' texts in one hour']
            : [$day, self::DAILY_LIMIT . ' texts in 24 hours'];
    }

    /**
     * Hands one message to the SMS company. Null when it took it; otherwise
     * why not - its own refusal ("1007: Balance Insufficient"), or the class
     * of what was thrown. Never the exception's message: a failed HTTP call
     * names its address, and an address can carry the API key.
     */
    private function send(SmsManagerService $sms, CheckoutLead $lead, string $template, string $code): ?string
    {
        try {
            $sms->send($lead->country_code ?: '+880', $lead->phone, $this->message($lead, $template, self::link($code)));

            return $sms->lastRefusal();
        } catch (\Throwable $exception) {
            return 'ERROR: ' . class_basename($exception);
        }
    }

    /**
     * One Telegram note an hour per kind, however many runs hit the same
     * wall - this runs every minute.
     */
    private function tellOnce(string $kind, string $html): void
    {
        try {
            if (!Cache::add('checkout-leads:sms:told:' . $kind . ':' . now()->format('YmdH'), true, 7200)) {
                return;
            }

            $this->telegram->send($html, 'incomplete order SMS');
        } catch (\Throwable $exception) {
            // Class only: a thrown HTTP exception's message carries the
            // request URL, which carries the bot token.
            Log::warning('checkout-leads:sms: Telegram note failed (' . $exception::class . ')');
        }
    }

    /** Printable ASCII only - the letters an SMS carries 160 to a part. */
    private static function isPlain(string $text): bool
    {
        return preg_match('/[^\x20-\x7E\r\n]/', $text) !== 1;
    }

    /** "1100" for 1100.00, "950.50" for 950.5, nothing when no total was saved. */
    private static function money($total): string
    {
        if ($total === null || $total === '') {
            return '';
        }

        $text = number_format((float) $total, 2, '.', '');

        return str_ends_with($text, '.00') ? substr($text, 0, -3) : $text;
    }
}
