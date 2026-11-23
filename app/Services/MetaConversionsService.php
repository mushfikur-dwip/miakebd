<?php

namespace App\Services;

use App\Enums\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Enums\Source;
use App\Libraries\AppLibrary;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Support\AdEventsAlert;
use App\Support\AnonymousEventHold;
use App\Support\ClientIp;
use App\Support\Divisions;
use App\Support\MetaPixel;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Meta's Conversions API - the same events as the browser pixel, sent from the
 * server.
 *
 * Roughly a quarter to a third of browser events never arrive: ad blockers,
 * iOS tracking prevention, a tab closed mid-request. Those are invisible
 * losses - the ad looks worse than it is, and Meta optimises against worse
 * data. This sends the events again from here, where nothing can block them.
 *
 * Nothing is sent during a request. queue() writes one row to `meta_events`
 * and returns; `meta:send-events` posts the pending rows once a minute in a
 * single batch. On this host the queue is synchronous, so an outbound call per
 * page view would hold a PHP process for as long as Facebook took to answer -
 * multiplied by every visitor an ad sends at once.
 *
 * Every event carries an `event_id` that matches the browser's, which is how
 * Meta discards the duplicate and keeps one. Values are always priced from the
 * database, never from whatever the browser said, so a crafted request cannot
 * inflate the numbers ads are optimised on.
 *
 * Failure is always silent: an ad platform being down, slow or misconfigured
 * must never affect a customer placing an order.
 */
class MetaConversionsService
{
    /** Meta rejects events older than this. */
    public const MAX_AGE_DAYS = 7;

    /** Meta accepts up to 1,000 per request; smaller keeps one request quick. */
    public const BATCH_SIZE = 500;

    /** Refused over the event itself: drop it. */
    private const REFUSED_EVENT = 'event';

    /** Refused over the token or its access to the dataset: keep everything and tell the shop. */
    private const REFUSED_ACCESS = 'access';

    /** Meta's rate limits: keep everything, quietly. */
    private const REFUSED_BUSY = 'busy';

    /** The places an event can come from that this shop reports. */
    private const ACTION_SOURCES = ['website', 'chat', 'phone_call', 'other'];

    public function enabled(): bool
    {
        return !blank($this->pixelId()) && !blank(config('services.meta_pixel.token'));
    }

    public function pixelId(): ?string
    {
        return MetaPixel::resolve()['id'];
    }

    /**
     * Everything Meta needs to recognise the person behind the event.
     *
     * Personal details are normalised the way Meta specifies and SHA-256
     * hashed here, before they leave the server - Meta matches on the hash, so
     * "Dhaka " and "dhaka" must hash alike. `_fbp`/`_fbc` are the pixel's own
     * cookies and are sent as-is by design; they carry the ad click id, which
     * is what ties a purchase back to the ad that produced it.
     *
     * `$address` is an address's `state` (the district), `zip_code` and
     * `country`. Its `city` column is never read: it holds the thana
     * (App\Support\Thanas) - "Kotwali", "Mirpur", "Rangpur Sadar" - which is
     * not a city Meta knows anyone by, so until 2026-11-21 the city key could
     * match nobody. Meta's city is the district town and its state the
     * division.
     */
    public function userData(?User $user, ?Request $request = null, array $address = []): array
    {
        $request = $request ?: request();

        $data = $this->customerData($user, $address);

        // Unhashed by design - these are Meta's own identifiers, not personal data.
        $data['client_ip_address'] = ClientIp::of($request);
        $data['client_user_agent'] = $request?->userAgent();

        if ($fbp = $this->metaCookie($request, '_fbp')) {
            $data['fbp'] = $fbp;
        }
        if ($fbc = $this->metaCookie($request, '_fbc')) {
            $data['fbc'] = $fbc;
        }

        return array_filter($data);
    }

    /**
     * The customer alone, hashed - none of the browser signals userData()
     * adds. For a sale staff typed in from a chat or a call: the request is
     * the staff member's, and its IP address, browser and pixel cookies would
     * credit the shop's own staff with the customer's purchase.
     */
    public function customerData(?User $user, array $address = []): array
    {
        $name  = trim(preg_replace('/\s+/u', ' ', (string) ($user->name ?? '')));
        $space = mb_strpos($name, ' ');

        return array_filter([
            'em'          => $this->hash($this->email($user->email ?? null)),
            'ph'          => $this->hash($this->phone($user->phone ?? null, $user->country_code ?? null)),
            'fn'          => $this->hash($this->letters($space === false ? $name : mb_substr($name, 0, $space))),
            'ln'          => $this->hash($this->letters($space === false ? null : mb_substr($name, $space + 1))),
            'ct'          => $this->hash($this->letters($address['state'] ?? null)),
            'st'          => $this->hash($this->letters(Divisions::of($address['state'] ?? null))),
            'zp'          => $this->hash(preg_replace('/[^0-9a-z]/', '', strtolower((string) ($address['zip_code'] ?? '')))),
            'country'     => $this->hash($this->country($address['country'] ?? null)),
            'external_id' => $this->hash($user->id ?? null),
        ]);
    }

    /**
     * Where a sale staff typed in was made, in Meta's words. A chat app's
     * sale is `chat`, a call's `phone_call`; the rest `other`. Never
     * `business_messaging`: Meta wants the chat's own page-scoped ids for
     * that, which an order typed in by hand does not have.
     */
    public function actionSourceFor(Order $order): string
    {
        return match ((int) $order->source) {
            Source::FACEBOOK, Source::MESSENGER, Source::WHATSAPP, Source::INSTAGRAM => 'chat',
            Source::PHONE => 'phone_call',
            default       => 'other',
        };
    }

    /**
     * Stores one event for the next batch.
     *
     * `$ready = false` holds it back until release() - an online-payment
     * order's Purchase waits for the payment, while the details it carries are
     * the customer's own, captured now - or, for an anonymous visitor's
     * checkout and basket events, until identify() or releaseUnclaimed()
     * (AnonymousEventHold). The event_id is unique, so queueing the same event
     * twice is a no-op.
     *
     * `$actionSource` is where it happened: `website` for everything the shop
     * reports from its pages, chat/phone_call/other for a sale staff typed in
     * (actionSourceFor()).
     *
     * @return bool whether a new event was stored
     */
    public function queue(string $eventName, string $eventId, array $userData, array $customData, ?string $sourceUrl = null, bool $ready = true, string $actionSource = 'website'): bool
    {
        if (!$this->enabled() || !in_array($actionSource, self::ACTION_SOURCES, true)) {
            return false;
        }

        try {
            $stored = DB::table('meta_events')->insertOrIgnore([
                'event_id'   => $eventId,
                'event_name' => $eventName,
                'payload'    => json_encode([
                    'event_name'       => $eventName,
                    'event_id'         => $eventId,
                    // When it happened, not when the batch leaves.
                    'event_time'       => time(),
                    'event_source_url' => $this->cleanUrl($sourceUrl),
                    'action_source'    => $actionSource,
                    'user_data'        => $userData,
                    'custom_data'      => $customData,
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'ready'      => $ready,
                'created_at' => now(),
            ]) > 0;

            // The scheduler prunes too; this keeps the table bounded even on a
            // server where the cron job has stopped running.
            if (random_int(1, 100) === 1) {
                $this->prune();
            }

            return $stored;
        } catch (\Throwable $e) {
            Log::warning('Could not store a Meta event: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * A shopper became a customer with an account - signed up, or claimed
     * their guest orders. Server-side only: the account exists here, and the
     * event_id is fixed per user, so a retried request still counts once.
     */
    public function completeRegistration(User $user, ?Request $request = null): bool
    {
        return $this->queue(
            'CompleteRegistration',
            'registration-' . $user->id,
            $this->userData($user, $request),
            ['status' => 'completed', 'currency' => MetaPixel::resolve()['currency'], 'value' => 0],
            $request ? rtrim((string) config('app.url'), '/') . '/register' : null
        );
    }

    /**
     * Lets a held event go out with the next batch - the payment went through.
     * Its time becomes now: that is when the sale actually happened.
     */
    public function release(string $eventId): bool
    {
        try {
            $row = DB::table('meta_events')->where('event_id', $eventId)->where('ready', false)->first();

            if (!$row) {
                return false;
            }

            $payload = json_decode($row->payload, true) ?: [];
            $payload['event_time'] = time();

            return DB::table('meta_events')->where('id', $row->id)->where('ready', false)->update([
                'ready'   => true,
                'payload' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]) > 0;
        } catch (\Throwable $e) {
            Log::warning('Could not release a held Meta event: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * The visitor behind held anonymous events has just said who they are
     * (AnonymousEventHold): their details go into those events, which then
     * leave with the next batch.
     *
     * Only the customer is added. The IP address, browser and pixel cookies
     * stay those of the moment the event happened, and so do its time and its
     * event_id - the browser's copy carries the same id, so Meta still keeps
     * one. Only events held under AnonymousEventHold can be claimed: a
     * Purchase waiting for its payment never matches, whatever id is named.
     *
     * @param array<int,string> $eventIds the ids the browser reported them under
     * @return int how many events were filled in
     */
    public function identify(array $eventIds, User $user, ?Request $request = null, array $address = []): int
    {
        if (!$this->enabled() || $eventIds === []) {
            return 0;
        }

        try {
            $rows = DB::table('meta_events')
                ->whereIn('event_id', $eventIds)
                ->whereIn('event_name', AnonymousEventHold::EVENTS)
                ->where('ready', false)
                ->whereNull('sent_at')
                ->get(['id', 'payload']);

            if ($rows->isEmpty()) {
                return 0;
            }

            $customer = $this->userData($user, $request, $address);
            $filled   = 0;

            foreach ($rows as $row) {
                $payload = json_decode($row->payload, true) ?: [];
                $own     = array_intersect_key(array_filter($payload['user_data'] ?? []), array_flip(['client_ip_address', 'client_user_agent', 'fbp', 'fbc']));

                $payload['user_data'] = array_merge($customer, $own);

                $filled += DB::table('meta_events')->where('id', $row->id)->where('ready', false)->update([
                    'ready'   => true,
                    'payload' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ]);
            }

            return $filled;
        } catch (\Throwable $e) {
            Log::warning('Could not fill in held Meta events: ' . $e->getMessage());

            return 0;
        }
    }

    /**
     * Anonymous events nobody claimed in AnonymousEventHold::MINUTES go out
     * as they are: the visitor left before saying who they were.
     *
     * @return int how many were let go
     */
    public function releaseUnclaimed(): int
    {
        try {
            return DB::table('meta_events')
                ->where('ready', false)
                ->whereNull('sent_at')
                ->whereIn('event_name', AnonymousEventHold::EVENTS)
                ->where('created_at', '<=', now()->subMinutes(AnonymousEventHold::MINUTES))
                ->update(['ready' => true]);
        } catch (\Throwable $e) {
            Log::warning('Could not release unclaimed Meta events: ' . $e->getMessage());

            return 0;
        }
    }

    /**
     * Posts everything pending, one batch per call. Run by `meta:send-events`.
     *
     * Meta rejects a whole batch when a single event in it is malformed, which
     * would leave the queue stuck behind that event for a week. So a batch
     * refused over its contents is retried one event at a time: the good ones
     * go through, the bad one is logged and dropped. Everything else keeps the
     * rows pending for the next run: a timeout or a server error on Meta's
     * side, Meta's rate limits, and a refused token or lost access to the
     * dataset - the last also tells the shop (AdEventsAlert), because only a
     * person can fix it.
     *
     * @return int the number of events Meta accepted
     */
    public function sendPending(): int
    {
        if (!$this->enabled()) {
            return 0;
        }

        $this->releaseUnclaimed();

        $rows = DB::table('meta_events')
            ->where('ready', true)
            ->whereNull('sent_at')
            ->where('created_at', '>=', now()->subDays(self::MAX_AGE_DAYS))
            ->orderBy('id')
            ->limit(self::BATCH_SIZE)
            ->get(['id', 'payload']);

        if ($rows->isEmpty()) {
            return 0;
        }

        $response = $this->post($rows->map(fn($row) => $this->decode($row->payload))->all());

        if ($response?->successful()) {
            $this->markSent($rows->pluck('id')->all());
            AdEventsAlert::working('Meta');

            return $rows->count();
        }

        if (!$response?->clientError()) {
            // Meta unreachable or failing: everything waits for the next run.
            return 0;
        }

        if ($this->refusal($response) !== self::REFUSED_EVENT) {
            // The token or Meta's limits, not the events: all of them wait.
            $this->keepFor($response);

            return 0;
        }

        return $this->sendOneByOne($rows);
    }

    /**
     * A batch Meta refused over its contents: each event alone, so the good
     * ones go through and only the one Meta will never take is dropped.
     */
    private function sendOneByOne(Collection $rows): int
    {
        $accepted = 0;
        $dropped  = 0;
        $reason   = '';
        $kept     = false;

        foreach ($rows as $row) {
            $single = $this->post([$this->decode($row->payload)]);

            if ($single?->successful()) {
                $this->markSent([$row->id]);
                $accepted++;

                continue;
            }

            if (!$single?->clientError()) {
                // Meta went down part-way: the rest waits for the next run.
                break;
            }

            if ($this->refusal($single) !== self::REFUSED_EVENT) {
                $this->keepFor($single);
                $kept = true;

                break;
            }

            // Meta will never accept this one. Dropped so it cannot block the queue.
            $this->markSent([$row->id]);
            $dropped++;
            $reason = $this->reason($single);
        }

        if ($dropped > 0) {
            // An error, not a warning: the live server writes nothing below error.
            Log::error("Meta refused {$dropped} event(s) it will never accept; dropped. Meta says: {$reason}");
        }

        if ($accepted > 0 && !$kept) {
            AdEventsAlert::working('Meta');
        }

        return $accepted;
    }

    /**
     * Why Meta refused, from its error code. Only an event-shaped refusal may
     * drop events: on 18 Nov 2026 the token lost access to the dataset (code
     * 100, subcode 33) and every event was dropped one by one as if each were
     * malformed.
     */
    private function refusal(Response $response): string
    {
        $code    = (int) $response->json('error.code');
        $subcode = (int) $response->json('error.error_subcode');

        if ($response->status() === 429 || in_array($code, [4, 17, 32, 613, 80004], true)) {
            return self::REFUSED_BUSY;
        }

        if (in_array($response->status(), [401, 403], true)
            || in_array($code, [10, 102, 190], true)
            || ($code >= 200 && $code <= 299)
            || ($code === 100 && $subcode === 33)) {
            return self::REFUSED_ACCESS;
        }

        return self::REFUSED_EVENT;
    }

    private function keepFor(Response $response): void
    {
        if ($this->refusal($response) === self::REFUSED_ACCESS) {
            AdEventsAlert::refused('Meta', $this->reason($response));
        }
    }

    /** Meta's own words, for the log and the shop's Telegram. */
    private function reason(Response $response): string
    {
        $message = $response->json('error.message');

        if (is_string($message) && $message !== '') {
            return $message;
        }

        $body = trim($response->body());

        return 'HTTP ' . $response->status() . (in_array($body, ['', '[]', '{}'], true) ? '' : ': ' . mb_substr($body, 0, 300));
    }

    /** Sent rows after a day; anything older than Meta accepts. */
    public function prune(): void
    {
        DB::table('meta_events')->whereNotNull('sent_at')->where('sent_at', '<', now()->subDay())->delete();
        DB::table('meta_events')->whereNull('sent_at')->where('created_at', '<', now()->subDays(self::MAX_AGE_DAYS))->delete();
    }

    /**
     * What a product is worth right now, priced here rather than taken from
     * the browser - the figure ads optimise on must not be forgeable.
     */
    public function productValue(Product $product): float
    {
        $base = $product->variations()->exists() ? (float) $product->variation_price : (float) $product->selling_price;

        if (AppLibrary::isBetweenDate($product->offer_start_date, $product->offer_end_date)) {
            $base -= ($base / 100) * (float) $product->discount;
        }

        return round($base, 2);
    }

    /**
     * One product's event data - ViewContent, AddToCart, AddToWishlist.
     *
     * No content_name: product names here read "acne", "salicylic",
     * "eczema", and Meta restricts pixels it judges to be sending health
     * information. The catalogue feed carries the names instead, matched on
     * the id - so the ads lose nothing.
     */
    public function productData(Product $product, int $quantity = 1): array
    {
        $price = $this->productValue($product);
        $id    = $this->contentId($product);

        return [
            'content_ids'  => [$id],
            'content_type' => 'product',
            'contents'     => [['id' => $id, 'quantity' => $quantity, 'item_price' => $price]],
            'value'        => round($price * $quantity, 2),
            'currency'     => MetaPixel::resolve()['currency'],
        ];
    }

    /** The catalogue's id for a product - see services.meta_pixel.content_id. */
    public function contentId(Product $product): string
    {
        return config('services.meta_pixel.content_id') === 'sku' && !blank($product->sku)
            ? (string) $product->sku
            : (string) $product->id;
    }

    /**
     * Whether an order is a sale yet: cash on delivery the moment it is
     * placed, an online payment only once the money has arrived. An abandoned
     * or failed bKash payment is not a conversion, and counting it would teach
     * Meta to find more people who do not pay.
     */
    public function orderIsSale(Order $order): bool
    {
        return (int) $order->payment_method === PaymentGateway::CASH_ON_DELIVERY
            || (int) $order->payment_status === PaymentStatus::PAID;
    }

    /** Purchase, from the order itself. */
    public function orderCustomData(Order $order): array
    {
        $contents = [];

        foreach ($order->orderProducts as $line) {
            $product = Product::withTrashed()->find($line->product_id);

            if (!$product) {
                continue;
            }

            $contents[] = [
                'id'         => $this->contentId($product),
                'quantity'   => (int) abs($line->quantity),
                'item_price' => round((float) $line->price, 2),
            ];
        }

        return [
            'content_ids'  => array_values(array_unique(array_column($contents, 'id'))),
            'content_type' => 'product',
            'contents'     => $contents,
            'num_items'    => array_sum(array_column($contents, 'quantity')),
            'value'        => round((float) $order->total, 2),
            'currency'     => MetaPixel::resolve()['currency'],
            'order_id'     => (string) $order->id,
        ];
    }

    private function post(array $events): ?Response
    {
        $payload = [
            'data'         => $events,
            // In the body rather than the URL, so the token never ends up in a
            // proxy or access log.
            'access_token' => (string) config('services.meta_pixel.token'),
        ];

        if ($code = config('services.meta_pixel.test_code')) {
            $payload['test_event_code'] = $code;
        }

        try {
            $response = Http::timeout(10)->connectTimeout(5)->asJson()->post(
                sprintf('https://graph.facebook.com/%s/%s/events', config('services.meta_pixel.api_version', 'v21.0'), $this->pixelId()),
                $payload
            );

            if ($response->failed()) {
                // Body, not just the status: Meta explains what it rejected,
                // and a silently dropped event is impossible to diagnose later.
                Log::warning('Meta Conversions API rejected events.', [
                    'count'  => count($events),
                    'status' => $response->status(),
                    'body'   => mb_substr($response->body(), 0, 500),
                ]);
            }

            return $response;
        } catch (\Throwable $e) {
            Log::warning('Meta Conversions API unreachable: ' . $e->getMessage());

            return null;
        }
    }

    private function markSent(array $ids): void
    {
        DB::table('meta_events')->whereIn('id', $ids)->update(['sent_at' => now()]);
    }

    private function decode(string $payload): array
    {
        $event = json_decode($payload, true) ?: [];

        return array_filter($event, fn($value) => $value !== null && $value !== []);
    }

    /**
     * The page the event happened on, without its query string: a search term
     * or a click id has no business in Meta's copy of the URL, and Meta flags
     * pixels that send personal or sensitive details in URL parameters.
     */
    private function cleanUrl(?string $url): ?string
    {
        if (blank($url)) {
            return null;
        }

        return strtok((string) $url, '?#') ?: null;
    }

    /**
     * The pixel's cookie, when it looks like one. The cookie is set outside
     * Laravel's encryption on purpose (the pixel has to read it), so it is
     * taken from the raw header value and shape-checked before use.
     */
    private function metaCookie(?Request $request, string $name): ?string
    {
        $value = (string) ($request?->cookies->get($name) ?? '');

        return preg_match('/^fb\.\d\.\d{10,13}\.[A-Za-z0-9_.\-]{1,500}$/', $value) ? $value : null;
    }

    private function hash($value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : hash('sha256', $value);
    }

    private function email($email): ?string
    {
        $email = mb_strtolower(trim((string) $email));

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    /** Lowercase letters only - Meta's rule for names, city and district. */
    private function letters($value): ?string
    {
        $value = preg_replace('/[^\p{L}]/u', '', mb_strtolower(trim((string) $value)));

        return $value === '' ? null : $value;
    }

    /** Digits with the country code, the form Meta normalises to. */
    private function phone($phone, $callingCode): ?string
    {
        $digits = preg_replace('/[^0-9]/', '', (string) $phone);

        if ($digits === '') {
            return null;
        }

        $code = preg_replace('/[^0-9]/', '', (string) ($callingCode ?: '880')) ?: '880';

        return str_starts_with($digits, $code) ? $digits : $code . ltrim($digits, '0');
    }

    /** Meta wants a two-letter country code. */
    private function country($country): ?string
    {
        $value = mb_strtolower(trim((string) $country));

        if ($value === '') {
            return null;
        }

        if (mb_strlen($value) === 2) {
            return $value;
        }

        return $value === 'bangladesh' ? 'bd' : null;
    }
}
