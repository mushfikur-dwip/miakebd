<?php

namespace App\Services;

use App\Enums\AddressType;
use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Http\Requests\OrderStatusRequest;
use App\Models\SteadfastFraudCheck;
use App\Models\SteadfastParcel;
use Dipokhalder\Settings\Facades\Settings;
use Carbon\Carbon;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Books a confirmed online order's parcel with Steadfast Courier
 * (Admin -> Settings -> Steadfast Courier).
 *
 * Called right after an order is accepted on the Online Orders page and right
 * after staff save one with Add Order. It never throws: a courier that is
 * down or refuses a parcel must not stop the order being confirmed. What
 * happened is kept on the order's steadfast_parcels row and shown on the
 * order page, where a refused parcel can be sent again.
 *
 * An order is booked once. The row's unique order_id and the claim in
 * claim() see to that, however often the buttons are pressed.
 */
class SteadfastCourier
{
    private const BASE_URL = 'https://portal.packzy.com/api/v1';

    /** Steadfast's own tracking page for a parcel. */
    private const TRACKING_URL = 'https://steadfast.com.bd/t/';

    /** Steadfast's word for a parcel delivered and settled; the order follows it. */
    private const DELIVERED = 'delivered';

    /** How long a "sending" row blocks another try, should a request die midway. */
    private const CLAIM_SECONDS = 120;

    private ?array $settings = null;

    /** Switched on and holding both keys. */
    public function enabled(): bool
    {
        $settings = $this->settings();

        return (int) $settings['steadfast_status'] === Ask::YES
            && $settings['steadfast_api_key'] !== ''
            && $settings['steadfast_secret_key'] !== '';
    }

    /** A delivery order placed online (website or Add Order) that still stands. */
    public function eligible(Order $order): bool
    {
        return (int) $order->order_type === OrderType::DELIVERY
            && !$order->isTillOrder()
            && (int) $order->active === Ask::YES
            && in_array((int) $order->status, [OrderStatus::CONFIRMED, OrderStatus::ON_THE_WAY], true);
    }

    /**
     * Sends the order to Steadfast unless it is already there. Returns the
     * order's parcel row, or null when nothing was to be done (switched off,
     * a pick-up order, a till sale, a cancelled order).
     */
    public function book(Order $order): ?SteadfastParcel
    {
        try {
            if (!$this->enabled() || !$this->eligible($order)) {
                return null;
            }

            $parcel = SteadfastParcel::firstOrCreate(['order_id' => $order->id], ['status' => SteadfastParcel::FAILED]);
            // Tries made before this one: a resend first asks Steadfast
            // whether an earlier try got through after all.
            $earlier = (int) $parcel->attempts;
            if (!$this->claim($parcel)) {
                return $parcel->fresh();
            }
            // The claim was written past the model; without this a save that
            // sets the status back to what the model still holds is skipped.
            $parcel->refresh();

            try {
                $this->send($order, $parcel, $earlier);
            } catch (Throwable $exception) {
                Log::warning('Steadfast: order ' . $order->id . ' not sent: ' . $exception->getMessage());
                $this->fail($parcel, trans('all.message.steadfast_unreachable'));
            }

            return $parcel->fresh();
        } catch (Throwable $exception) {
            Log::warning('Steadfast: order ' . $order->id . ': ' . $exception->getMessage());

            return null;
        }
    }

    /**
     * The keys, tried against Steadfast: the account's balance when they are
     * right, Steadfast's answer when they are not.
     *
     * @return array{ok: bool, message: string, balance: ?float}
     */
    public function check(): array
    {
        $settings = $this->settings();
        if ($settings['steadfast_api_key'] === '' || $settings['steadfast_secret_key'] === '') {
            return ['ok' => false, 'message' => trans('all.message.steadfast_keys_missing'), 'balance' => null];
        }

        try {
            $response = $this->http()->get(self::BASE_URL . '/get_balance');
            $body     = (array) ($response->json() ?? []);

            if ($response->successful() && array_key_exists('current_balance', $body)) {
                return ['ok' => true, 'message' => trans('all.message.steadfast_connected'), 'balance' => (float) $body['current_balance']];
            }

            return ['ok' => false, 'message' => $this->reason($response), 'balance' => null];
        } catch (Throwable $exception) {
            Log::warning('Steadfast: balance check failed: ' . $exception->getMessage());

            return ['ok' => false, 'message' => trans('all.message.steadfast_unreachable'), 'balance' => null];
        }
    }

    /** What the admin order page shows; null for an order Steadfast never carries. */
    public function summary(Order $order): ?array
    {
        if ((int) $order->order_type !== OrderType::DELIVERY || $order->isTillOrder()) {
            return null;
        }

        $parcel  = $order->relationLoaded('steadfastParcel')
            ? $order->getRelation('steadfastParcel')
            : SteadfastParcel::where('order_id', $order->id)->first();
        $enabled = $this->enabled();
        if (!$parcel && !$enabled) {
            return null;
        }

        $booked = (bool) $parcel?->isBooked();

        return [
            'status'         => $parcel?->status ?? 'none',
            'consignment_id' => (string) ($parcel?->consignment_id ?? ''),
            'tracking_code'  => (string) ($parcel?->tracking_code ?? ''),
            'tracking_url'   => filled($parcel?->tracking_code) ? self::TRACKING_URL . rawurlencode($parcel->tracking_code) : '',
            'cod_amount'     => $parcel?->cod_amount,
            'error'          => $booked && $parcel->status !== SteadfastParcel::EXISTS ? '' : (string) ($parcel?->error ?? ''),
            'sent_at'        => $parcel?->sent_at?->format('d-m-Y h:i A') ?? '',
            // Where the parcel is now, as Steadfast last said (in_review,
            // pending, hold, delivered, cancelled ...), and when it was asked.
            'delivery_status'   => $booked ? (string) ($parcel->delivery_status ?? '') : '',
            'status_checked_at' => $booked ? ($parcel->status_checked_at?->format('d-m-Y h:i A') ?? '') : '',
            'status_checked_iso' => $booked ? ($parcel->status_checked_at?->toIso8601String() ?? '') : '',
            // Steadfast's own words from its webhook ("Rider assigned" ...).
            'tracking_message'  => $booked ? (string) ($parcel->tracking_message ?? '') : '',
            // The refresh button beside it, until Steadfast has settled it.
            'can_refresh'    => $booked && $enabled && !$parcel->isSettled(),
            // The Send button: nothing at Steadfast yet and the order still stands.
            'can_send'       => !$booked && $enabled && $this->eligible($order),
            // A parcel is at Steadfast for an order that was cancelled since,
            // and Steadfast has not cancelled it yet.
            'cancel_notice'  => $booked
                && in_array((int) $order->status, [OrderStatus::CANCELED, OrderStatus::REJECTED], true)
                && !in_array((string) $parcel->delivery_status, ['cancelled', 'cancelled_approval_pending'], true),
        ];
    }

    /**
     * One row of the Online Orders list: the parcel and the customer's
     * courier record. Null when Steadfast has nothing to say about the order
     * (switched off and never used, a pick-up order, a till sale).
     *
     * Reads what rows() put on the order; queries for itself otherwise.
     *
     * @return array{parcel: ?array, fraud: ?array, can_check: bool}|null
     */
    public function row(Order $order): ?array
    {
        $parcel   = $this->summary($order);
        $canFraud = $this->enabled() && $this->fraudEligible($order);
        if ($parcel === null && !$canFraud) {
            return null;
        }

        $phone = $canFraud ? $this->phoneOf($order) : null;
        $check = null;
        if ($phone !== null) {
            $check = $order->relationLoaded('steadfastFraud')
                ? $order->getRelation('steadfastFraud')
                : $this->storedFraud($phone);
        }

        return [
            'parcel'    => $parcel,
            'fraud'     => $check?->summary(),
            // The Check link: an order still to be decided or delivered, of a
            // customer with a phone Steadfast can look up.
            'can_check' => $phone !== null
                && in_array((int) $order->status, [OrderStatus::PENDING, OrderStatus::CONFIRMED, OrderStatus::ON_THE_WAY], true),
        ];
    }

    /**
     * Every list row's row(), with the parcels and stored courier records of
     * the page read in one query each, not one per order.
     *
     * @param  iterable<Order>  $orders
     * @return array<int, ?array> order id => row()
     */
    public function rows(iterable $orders): array
    {
        // The order list must open whatever happens here (a migration not
        // run yet, a database hiccup): the rows then say nothing of Steadfast.
        try {
            return $this->readRows($orders);
        } catch (Throwable $exception) {
            Log::warning('Steadfast: list rows not read: ' . $exception->getMessage());

            return [];
        }
    }

    /** @return array<int, ?array> */
    private function readRows(iterable $orders): array
    {
        $orders = collect($orders)->filter(fn($order) => $order instanceof Order)->values();
        if ($orders->isEmpty()) {
            return [];
        }

        (new \Illuminate\Database\Eloquent\Collection($orders->all()))->load('steadfastParcel')->loadMissing(['address', 'user']);

        $checks = collect();
        if ($this->enabled()) {
            $phones = $orders->filter(fn(Order $order) => $this->fraudEligible($order))
                ->map(fn(Order $order) => $this->phoneOf($order))->filter()->unique()->values();
            if ($phones->isNotEmpty()) {
                $checks = SteadfastFraudCheck::whereIn('phone', $phones->all())->get()->keyBy('phone');
            }
        }

        $rows = [];
        foreach ($orders as $order) {
            $phone = $this->phoneOf($order);
            $order->setRelation('steadfastFraud', $phone !== null ? $checks->get($phone) : null);
            $rows[$order->id] = $this->row($order);
        }

        return $rows;
    }

    /**
     * Asks Steadfast where a booked parcel is now and keeps the answer.
     * Never throws. A parcel Steadfast cannot be asked about keeps its last
     * status, with the time of this try, so the sync moves on to others.
     *
     * The moment Steadfast first says "delivered", the order becomes
     * Delivered too (see markDelivered).
     */
    public function refreshParcel(SteadfastParcel $parcel): SteadfastParcel
    {
        try {
            if (!$this->enabled() || !$parcel->isBooked()) {
                return $parcel;
            }

            if (filled($parcel->consignment_id)) {
                $url = self::BASE_URL . '/status_by_cid/' . rawurlencode((string) $parcel->consignment_id);
            } else {
                $invoice = (string) ($parcel->order?->order_serial_no ?: $parcel->order_id);
                $url     = self::BASE_URL . '/status_by_invoice/' . rawurlencode($invoice);
            }

            $word = null;
            try {
                $response = $this->http()->get($url);
                $body     = $this->lowerKeys((array) ($response->json() ?? []));
                if ($response->successful() && (int) ($body['status'] ?? 200) === 200) {
                    $word = $this->statusWord($body['delivery_status'] ?? null);
                } else {
                    Log::info('Steadfast: status of parcel ' . $parcel->id . ' refused: HTTP ' . $response->status() . ' ' . mb_substr($response->body(), 0, 200));
                }
            } catch (Throwable $exception) {
                Log::info('Steadfast: status of parcel ' . $parcel->id . ' not read: ' . $exception->getMessage());
            }

            $this->applyStatus($parcel, $word);

            return $parcel;
        } catch (Throwable $exception) {
            Log::warning('Steadfast: parcel ' . $parcel->id . ': ' . $exception->getMessage());

            return $parcel;
        }
    }

    /**
     * The parcels of these orders that can still move and were not asked
     * about for $minutes, asked now (at most $limit, the oldest first). The
     * Online Orders list calls this for the rows on screen, so what it shows
     * is never more than a few minutes old.
     *
     * @param  array<int>  $orderIds
     */
    public function refreshOrders(array $orderIds, int $limit = 15, int $minutes = 3): void
    {
        if (!$this->enabled() || $orderIds === []) {
            return;
        }

        $parcels = SteadfastParcel::with('order:id,order_serial_no')
            ->whereIn('order_id', $orderIds)
            ->stillMoving()
            ->notCheckedFor($minutes)
            ->orderByRaw('CASE WHEN status_checked_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('status_checked_at')
            ->limit($limit)
            ->get();

        foreach ($parcels as $parcel) {
            $this->refreshParcel($parcel);
        }
    }

    /**
     * Steadfast's webhook: it calls the shop the moment a parcel's status
     * changes (Settings -> Steadfast Courier shows the address and token to
     * paste in the Steadfast panel). Answers [HTTP code, body]. A 4xx is
     * never sent again by Steadfast, so only a wrong token gets one.
     *
     * @return array{0: int, 1: array}
     */
    public function webhook(array $payload, ?string $bearer): array
    {
        $token = $this->settings()['steadfast_webhook_token'];
        if ($token === '' || $bearer === null || !hash_equals($token, $bearer)) {
            return [401, ['status' => 'error', 'message' => 'Unauthorized']];
        }

        try {
            $data    = $this->lowerKeys($payload);
            $type    = strtolower(trim((string) ($data['notification_type'] ?? 'delivery_status')));
            $cid     = trim((string) ($data['consignment_id'] ?? ''));
            $invoice = trim((string) ($data['invoice'] ?? ''));

            $parcel = $cid !== '' ? SteadfastParcel::where('consignment_id', $cid)->first() : null;
            if (!$parcel && $invoice !== '') {
                $orderId = Order::where('order_serial_no', $invoice)->value('id');
                $parcel  = $orderId ? SteadfastParcel::where('order_id', $orderId)->first() : null;
            }
            if (!$parcel || !$parcel->isBooked()) {
                return [200, ['status' => 'success', 'message' => 'Not a parcel of this shop; ignored.']];
            }

            // A parcel known only by invoice learns its consignment id.
            if ($cid !== '' && blank($parcel->consignment_id)) {
                $parcel->forceFill(['consignment_id' => mb_substr($cid, 0, 60)])->save();
            }

            $word    = $type === 'tracking_update' ? null : $this->statusWord($data['status'] ?? $data['delivery_status'] ?? null);
            $message = is_string($data['tracking_message'] ?? null) ? trim(strip_tags($data['tracking_message'])) : null;
            $at      = null;
            if (is_string($data['updated_at'] ?? null) && trim($data['updated_at']) !== '') {
                try {
                    $at = Carbon::parse($data['updated_at']);
                } catch (Throwable) {
                    $at = null;
                }
            }

            $this->applyStatus($parcel, $word, $message, $at);

            return [200, ['status' => 'success', 'message' => 'Webhook received successfully.']];
        } catch (Throwable $exception) {
            Log::warning('Steadfast: webhook not applied: ' . $exception->getMessage());

            // A 5xx makes Steadfast send it again in 30 seconds.
            return [500, ['status' => 'error', 'message' => 'Not saved; send again.']];
        }
    }

    /**
     * Keeps what Steadfast said about a parcel. An update older than the one
     * kept is ignored (webhooks can arrive out of order), and a parcel that
     * Steadfast settled (delivered, partly delivered, cancelled) does not go
     * back to a moving status. The first time it says "delivered", the order
     * becomes Delivered too - once: staff who move the order back afterwards
     * are not overruled at the next look.
     */
    private function applyStatus(SteadfastParcel $parcel, ?string $word, ?string $message = null, ?Carbon $at = null): void
    {
        $before = (string) $parcel->delivery_status;

        if ($at !== null && $parcel->steadfast_updated_at !== null && $at->lt($parcel->steadfast_updated_at)) {
            $word    = null;
            $message = null;
        }
        if ($word !== null && $parcel->isSettled() && !in_array($word, SteadfastParcel::FINAL_DELIVERY_STATUSES, true)) {
            $word = null;
        }

        $values = ['status_checked_at' => now()];
        if ($word !== null) {
            $values['delivery_status'] = $word;
        }
        if ($message !== null && $message !== '') {
            $values['tracking_message'] = mb_substr($message, 0, 255);
        }
        if ($at !== null && ($word !== null || ($message ?? '') !== '')) {
            $values['steadfast_updated_at'] = $at;
        }
        $parcel->forceFill($values)->save();

        if ($word === self::DELIVERED && $before !== self::DELIVERED) {
            $this->markDelivered($parcel);
        }
    }

    /**
     * One GET to Steadfast with the saved keys, for `steadfast:check`: the
     * HTTP code and the first 2,000 characters of the answer. Never the keys.
     *
     * @return array{code: int, body: string}
     */
    public function ask(string $path): array
    {
        try {
            $response = $this->http()->get(self::BASE_URL . '/' . ltrim($path, '/'));

            return ['code' => $response->status(), 'body' => mb_substr($response->body(), 0, 2000)];
        } catch (Throwable $exception) {
            return ['code' => 0, 'body' => 'Not reached: ' . $exception->getMessage()];
        }
    }

    /** The webhook token Steadfast must send (blank until Settings made one). */
    public function webhookTokenSet(): bool
    {
        return $this->settings()['steadfast_webhook_token'] !== '';
    }

    /**
     * Steadfast delivered the parcel and settled its money: the order becomes
     * Delivered, the same way as choosing Delivered on the order page - the
     * delivered time, the wallet cashback, the review reminder and the
     * customer's "delivered" message all follow. The payment status is left
     * as it is.
     *
     * Only an order still on its way (Confirmed or On the way); a pending,
     * cancelled, rejected or already delivered order is never touched.
     * "Delivered, awaiting approval" and "partly delivered" are left to staff.
     */
    private function markDelivered(SteadfastParcel $parcel): void
    {
        try {
            $order = Order::find($parcel->order_id);
            if (!$order
                || (int) $order->active !== Ask::YES
                || $order->isTillOrder()
                || !in_array((int) $order->status, [OrderStatus::CONFIRMED, OrderStatus::ON_THE_WAY], true)) {
                return;
            }

            app(OrderService::class)->changeStatus(
                $order,
                OrderStatusRequest::create('/', 'POST', ['status' => OrderStatus::DELIVERED]),
                false
            );
            Log::info('Steadfast: order ' . $order->id . ' marked Delivered (parcel ' . $parcel->consignment_id . ' delivered).');
        } catch (Throwable $exception) {
            Log::warning('Steadfast: order ' . $parcel->order_id . ' not marked Delivered: ' . $exception->getMessage());
        }
    }

    /**
     * The customer's courier record at Steadfast (parcels delivered and
     * cancelled across every merchant), by the order's phone. An answer from
     * the last day is reused unless $fresh.
     *
     * @return array{ok: bool, message: string, fraud: ?array}
     */
    public function fraudCheck(Order $order, bool $fresh = false): array
    {
        if (!$this->enabled()) {
            return ['ok' => false, 'message' => trans('all.message.steadfast_off'), 'fraud' => null];
        }
        if (!$this->fraudEligible($order)) {
            return ['ok' => false, 'message' => trans('all.message.steadfast_fraud_not_for_this_order'), 'fraud' => null];
        }

        $phone = $this->phoneOf($order);
        if ($phone === null) {
            return ['ok' => false, 'message' => trans('all.message.steadfast_bad_phone'), 'fraud' => null];
        }

        $stored = $this->storedFraud($phone);
        if ($stored && !$fresh && $stored->isFresh()) {
            return ['ok' => true, 'message' => '', 'fraud' => $stored->summary()];
        }

        try {
            // Steadfast's current fraud API: the customer's record across all
            // merchants. The older /fraud_check/{phone} answered "no parcels"
            // for every customer on the live shop (2026-11-17), so it is not
            // asked any more.
            $response = $this->http()->get(self::BASE_URL . '/fraud_check/score/' . $phone);
            $record   = $response->successful() ? $this->readFraud((array) ($response->json() ?? [])) : null;

            if ($record === null) {
                Log::info('Steadfast: fraud check for order ' . $order->id . ' not read: HTTP ' . $response->status() . ' ' . mb_substr($response->body(), 0, 300));

                return ['ok' => false, 'message' => $this->fraudRefusal($response), 'fraud' => $stored?->summary()];
            }

            $check = SteadfastFraudCheck::updateOrCreate(['phone' => $phone], $record + ['checked_at' => now()]);

            return ['ok' => true, 'message' => '', 'fraud' => $check->summary()];
        } catch (Throwable $exception) {
            Log::warning('Steadfast: fraud check for order ' . $order->id . ' failed: ' . $exception->getMessage());

            return ['ok' => false, 'message' => trans('all.message.steadfast_unreachable'), 'fraud' => $stored?->summary()];
        }
    }

    /** A delivery order placed online: the kind whose customer the rider meets. */
    public function fraudEligible(Order $order): bool
    {
        return (int) $order->order_type === OrderType::DELIVERY && !$order->isTillOrder();
    }

    /** The 11-digit mobile Steadfast knows the customer by: the delivery address's, else the account's. */
    public function phoneOf(Order $order): ?string
    {
        $shipping = $this->shippingAddress($order);

        return $this->localPhone($shipping?->phone ?: $order->user?->phone);
    }

    private function shippingAddress(Order $order): ?\App\Models\OrderAddress
    {
        $addresses = $order->address;

        return $addresses->firstWhere('address_type', AddressType::SHIPPING) ?? $addresses->first();
    }

    private function storedFraud(?string $phone): ?SteadfastFraudCheck
    {
        return $phone === null ? null : SteadfastFraudCheck::where('phone', $phone)->first();
    }

    /**
     * Steadfast's fraud score answer: any of delivered_count / total_delivered,
     * cancelled_count / total_cancelled, total_parcels, delivery_ratio (whole
     * percent of FINISHED parcels, null when none finished), volume_band
     * (none, low, medium, high, very_high), total_reports / fraud_reports /
     * frauds; keys in any case, perhaps inside `data`. Null when it is none
     * of these, or says a status other than 200.
     *
     * A null ratio is never a clean record: with a volume band other than
     * "none" the customer has parcels that have not finished yet.
     */
    private function readFraud(array $body): ?array
    {
        $data = $this->lowerKeys($body);
        if (is_array($data['data'] ?? null)) {
            $data = $this->lowerKeys($data['data']) + $data;
        }
        if (isset($data['status']) && is_numeric($data['status']) && (int) $data['status'] !== 200) {
            return null;
        }

        $known = ['delivered_count', 'total_delivered', 'cancelled_count', 'total_cancelled', 'total_parcels', 'delivery_ratio', 'volume_band', 'volume_range'];
        if (array_intersect($known, array_keys($data)) === []) {
            return null;
        }

        $count     = fn($value) => is_numeric($value) ? max(0, (int) $value) : null;
        $delivered = $count($data['delivered_count'] ?? $data['total_delivered'] ?? null);
        $cancelled = $count($data['cancelled_count'] ?? $data['total_cancelled'] ?? null);
        $finished  = ($delivered ?? 0) + ($cancelled ?? 0);
        $total     = $count($data['total_parcels'] ?? null);
        if ($delivered !== null || $cancelled !== null) {
            $total = max($total ?? 0, $finished);
        }

        $ratio = null;
        if ($finished > 0) {
            // Of the parcels that ended, the share the customer took.
            $ratio = round(($delivered ?? 0) / $finished * 100, 2);
        } elseif (is_numeric($data['delivery_ratio'] ?? null)) {
            $ratio = max(0.0, min(100.0, round((float) $data['delivery_ratio'], 2)));
        }

        $reports = $data['total_reports'] ?? $data['fraud_reports'] ?? $data['total_fraud_reports'] ?? $data['frauds'] ?? 0;
        $reports = is_array($reports) ? count($reports) : (is_numeric($reports) ? max(0, (int) $reports) : 0);

        $band = strtolower(trim((string) ($data['volume_band'] ?? $data['volume_range'] ?? '')));
        if ($band === '' && $total === 0) {
            $band = 'none';
        }

        return [
            'total'         => $total,
            'delivered'     => $delivered,
            'cancelled'     => $cancelled,
            'success_ratio' => $ratio,
            'reports'       => $reports,
            'volume_band'   => $band === '' ? null : mb_substr($band, 0, 20),
        ];
    }

    /** Why Steadfast did not give a customer's record, in words staff can act on. */
    private function fraudRefusal(Response $response): string
    {
        return match (true) {
            $response->status() === 429 => trans('all.message.steadfast_fraud_throttled'),
            in_array($response->status(), [401, 403], true) => trans('all.message.steadfast_fraud_denied', ['code' => $response->status()]),
            $response->successful() => trans('all.message.steadfast_fraud_unreadable'),
            default => $this->reason($response),
        };
    }

    /** Steadfast's status word, tidied: lower case, a-z and _ only, at most 40 characters. */
    private function statusWord(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $word = trim((string) preg_replace('/[^a-z_]+/', '_', strtolower(trim($value))), '_');

        return $word === '' ? null : substr($word, 0, 40);
    }

    private function lowerKeys(array $values): array
    {
        $lowered = [];
        foreach ($values as $key => $value) {
            $lowered[is_string($key) ? strtolower($key) : $key] = $value;
        }

        return $lowered;
    }

    /**
     * Takes the row for this request alone. A booked parcel is never claimed;
     * one being sent by another request is left to it for CLAIM_SECONDS.
     */
    private function claim(SteadfastParcel $parcel): bool
    {
        return SteadfastParcel::where('id', $parcel->id)
            ->whereNull('consignment_id')
            ->where('status', '!=', SteadfastParcel::EXISTS)
            ->where(fn($free) => $free
                ->where('status', '!=', SteadfastParcel::SENDING)
                ->orWhere('updated_at', '<', now()->subSeconds(self::CLAIM_SECONDS)))
            ->update(['status' => SteadfastParcel::SENDING, 'attempts' => $parcel->attempts + 1, 'updated_at' => now()]) === 1;
    }

    private function send(Order $order, SteadfastParcel $parcel, int $earlier): void
    {
        $order->loadMissing(['user', 'address', 'orderProducts.product']);

        $shipping = $this->shippingAddress($order);
        $phone    = $this->phoneOf($order);
        $address  = implode(', ', array_filter(
            [$shipping?->address, $shipping?->city, $shipping?->state],
            fn($part) => filled($part)
        ));

        if ($phone === null) {
            $this->fail($parcel, trans('all.message.steadfast_bad_phone'));

            return;
        }
        if ($address === '') {
            $this->fail($parcel, trans('all.message.steadfast_no_address'));

            return;
        }

        $invoice = (string) ($order->order_serial_no ?: $order->id);

        // An earlier try may have reached Steadfast although its answer never
        // came back (a timeout). Sending again would make a second parcel, so
        // Steadfast is asked first whether it knows this invoice.
        if ($earlier > 0 && $this->knownAtSteadfast($invoice)) {
            $parcel->forceFill([
                'status'  => SteadfastParcel::EXISTS,
                'error'   => trans('all.message.steadfast_already_there'),
                'sent_at' => $parcel->sent_at ?? now(),
            ])->save();

            return;
        }

        $cod      = $this->cashToCollect($order);
        $response = $this->http()->post(self::BASE_URL . '/create_order', [
            'invoice'           => $invoice,
            'recipient_name'    => mb_substr((string) ($shipping?->full_name ?: $order->user?->name ?: 'Customer'), 0, 100),
            'recipient_phone'   => $phone,
            'recipient_address' => mb_substr($address, 0, 250),
            'cod_amount'        => $cod,
            'item_description'  => $this->items($order),
        ]);

        $body        = (array) ($response->json() ?? []);
        $consignment = (array) ($body['consignment'] ?? []);

        if ($response->successful() && filled($consignment['consignment_id'] ?? null)) {
            $parcel->forceFill([
                'status'         => SteadfastParcel::BOOKED,
                'consignment_id' => (string) $consignment['consignment_id'],
                'tracking_code'  => (string) ($consignment['tracking_code'] ?? ''),
                // Steadfast's own first word on it, usually in_review.
                'delivery_status'   => $this->statusWord($consignment['status'] ?? null),
                'status_checked_at' => now(),
                'cod_amount'     => $cod,
                'error'          => null,
                'sent_at'        => now(),
            ])->save();

            return;
        }

        $this->fail($parcel, $this->reason($response));
    }

    private function fail(SteadfastParcel $parcel, string $reason): void
    {
        $parcel->forceFill(['status' => SteadfastParcel::FAILED, 'error' => mb_substr($reason, 0, 500)])->save();
    }

    /** Whole taka the rider collects: nothing for an order already paid. */
    private function cashToCollect(Order $order): int
    {
        $total = (float) $order->total;
        $paid  = (int) $order->payment_status === PaymentStatus::PAID
            || ((float) $order->wallet_discount > 0 && (float) $order->wallet_discount >= $total);

        return $paid ? 0 : (int) round($total);
    }

    /** 01XXXXXXXXX, as Steadfast wants it; null when the number is not a Bangladeshi mobile. */
    private function localPhone(?string $phone): ?string
    {
        $digits = preg_replace('/[^0-9]/', '', (string) $phone);
        if (str_starts_with($digits, '880')) {
            $digits = substr($digits, 3);
        }
        $digits = '0' . ltrim($digits, '0');

        return preg_match('/^01[3-9][0-9]{8}$/', $digits) ? $digits : null;
    }

    private function items(Order $order): string
    {
        $lines = $order->orderProducts->map(function ($item) {
            $variant = filled($item->variation_names) ? ' (' . $item->variation_names . ')' : '';

            return ($item->product?->name ?? 'Product') . $variant . ' x ' . abs((int) $item->quantity);
        })->implode(', ');

        return mb_substr($lines, 0, 250);
    }

    private function knownAtSteadfast(string $invoice): bool
    {
        try {
            $response = $this->http()->get(self::BASE_URL . '/status_by_invoice/' . rawurlencode($invoice));
            $body     = (array) ($response->json() ?? []);

            return $response->successful() && (int) ($body['status'] ?? 0) === 200 && filled($body['delivery_status'] ?? null);
        } catch (Throwable) {
            // Not known either way: the send below answers for itself.
            return false;
        }
    }

    /** Steadfast's own words for a refusal, as plain text. */
    private function reason(Response $response): string
    {
        $body  = (array) ($response->json() ?? []);
        $parts = [];

        if (is_string($body['message'] ?? null)) {
            $parts[] = $body['message'];
        }
        foreach ((array) ($body['errors'] ?? []) as $messages) {
            foreach ((array) $messages as $message) {
                if (is_string($message)) {
                    $parts[] = $message;
                }
            }
        }

        $text = trim(strip_tags(implode(' ', array_unique($parts))));

        return $text !== ''
            ? $text
            : trans('all.message.steadfast_refused', ['code' => $response->status()]);
    }

    private function http(): \Illuminate\Http\Client\PendingRequest
    {
        $settings = $this->settings();

        return Http::timeout(15)->connectTimeout(8)->acceptJson()->asJson()->withHeaders([
            'Api-Key'    => $settings['steadfast_api_key'],
            'Secret-Key' => $settings['steadfast_secret_key'],
        ]);
    }

    /** @return array{steadfast_status: mixed, steadfast_api_key: string, steadfast_secret_key: string, steadfast_webhook_token: string} */
    private function settings(): array
    {
        if ($this->settings === null) {
            $stored = array_merge([
                'steadfast_status'        => Ask::NO,
                'steadfast_api_key'       => '',
                'steadfast_secret_key'    => '',
                'steadfast_webhook_token' => '',
            ], Settings::group('steadfast')->all());

            $this->settings = [
                'steadfast_status'        => $stored['steadfast_status'],
                'steadfast_api_key'       => self::open($stored['steadfast_api_key']),
                'steadfast_secret_key'    => self::open($stored['steadfast_secret_key']),
                'steadfast_webhook_token' => self::open($stored['steadfast_webhook_token']),
            ];
        }

        return $this->settings;
    }

    /** A key as it is kept in the settings table: encrypted with the app key. */
    public static function seal(string $value): string
    {
        return $value === '' ? '' : Crypt::encryptString($value);
    }

    public static function open(mixed $value): string
    {
        if (blank($value)) {
            return '';
        }

        try {
            return Crypt::decryptString((string) $value);
        } catch (Throwable) {
            return '';
        }
    }
}
