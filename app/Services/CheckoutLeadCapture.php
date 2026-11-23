<?php

namespace App\Services;

use App\Models\CheckoutLead;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Saves (or folds into an already-open row) one browser's in-progress
 * checkout as a CheckoutLead, so staff can call about it later if it never
 * finishes. Called from the public capture endpoint - see the design doc's
 * "Capture endpoint" section for the resolution rules this follows.
 *
 * Never throws and never writes a field it was not given: a blank name or an
 * empty basket must never erase something an earlier call already saved. A
 * broken capture is also never worth breaking checkout over, so every
 * exception is logged (without the message, which can carry a shopper's own
 * details via SQL bindings) and swallowed - the caller always answers 204.
 *
 * Phone is also how two different browsers fold into one row, and that is
 * an opening for one shopper to touch another's saved row just by knowing
 * (or guessing) their number. A match found by TOKEN, or by phone when that
 * phone is the signed-in shopper's own, trusts the caller fully. A match
 * found ONLY by phone, for a phone nobody signed in to prove they own, is
 * treated as unverified: it may fill in blanks and bump the step, but it
 * never overwrites a saved value, and it never takes the row's token.
 */
class CheckoutLeadCapture
{
    /** One person keeps one open row across this many days of silence. */
    private const REUSE_WINDOW_DAYS = 7;

    private const MAX_ITEMS = 50;
    private const MAX_QUANTITY = 999;

    /** decimal(13,2)'s own ceiling - the highest value the column can hold. */
    private const MAX_TOTAL = 99999999999.99;

    /** A purchase this recent on the number means this capture is the buyer revisiting, not a new lead. */
    private const RECENT_PURCHASE_MINUTES = 60;

    public function capture(array $input, ?User $user, string $ip): ?CheckoutLead
    {
        try {
            return $this->resolve($input, $user, $ip);
        } catch (\Throwable $e) {
            $this->logFailureOnce($e);

            return null;
        }
    }

    /**
     * Once per clock hour, not once per request: LOG_LEVEL=error in
     * production means Log::info never surfaces here, but a bad capture call
     * can repeat often (a retried request, a bot), and logging every one of
     * them at error level would bury every other alert under it.
     */
    private function logFailureOnce(\Throwable $e): void
    {
        $key = 'checkout-lead:capture:logged:' . now()->format('YmdH');

        if (!Cache::add($key, true, 7200)) {
            return;
        }

        Log::error('checkout-lead capture failed', [
            'error' => $e::class,
            'code'  => $e->getCode(),
            'at'    => basename($e->getFile()) . ':' . $e->getLine(),
        ]);
    }

    private function resolve(array $input, ?User $user, string $ip): ?CheckoutLead
    {
        $token = $this->sanitizeToken($input['token'] ?? null);

        if ($token === null) {
            return null;
        }

        $phoneFromUser   = $user ? CheckoutLead::localPhone($user->phone) : null;
        $phoneIsFromUser = $phoneFromUser !== null;
        $phone           = $phoneFromUser ?? CheckoutLead::localPhone($input['phone'] ?? null);

        if ($phone === null) {
            return null;
        }

        $cutoff = now()->subDays(self::REUSE_WINDOW_DAYS);

        ['row' => $row, 'restricted' => $restricted] = $this->findRow($token, $phone, $phoneIsFromUser, $cutoff, $ip);

        if ($row === null) {
            return null;
        }

        // Same value the row was found under (or will be created with), so
        // writing it is never an overwrite of someone else's saved number -
        // safe even on a restricted, phone-only match.
        $row->phone        = $phone;
        $row->country_code = '+880';

        $this->fill($row, $input, $user, $restricted, $phoneIsFromUser);

        $row->last_seen_at = now();
        $row->save();

        return $row;
    }

    /**
     * The row this capture should write to, and whether that match is fully
     * trusted ("restricted" => false) or only an unverified phone match
     * ("restricted" => true, see the class docblock).
     *
     * Priority: the browser's own token row when it is still open and
     * recent (fully trusted - the token is this browser's own secret); else
     * the newest open row on this phone, seen within the reuse window - fully
     * trusted only when this capture's phone came from the signed-in user,
     * otherwise restricted; else a brand new row (fully trusted: nothing of
     * anyone else's to protect), guarded by the per-IP rate limit. A token
     * row that loses out gives its token up (the column is unique) so a
     * fresh row can claim it.
     *
     * @return array{row: ?CheckoutLead, restricted: bool}
     */
    private function findRow(string $token, string $phone, bool $phoneIsFromUser, Carbon $cutoff, string $ip): array
    {
        $tokenRow = CheckoutLead::query()->where('token', $token)->first();

        if ($this->reusable($tokenRow, $cutoff)) {
            return ['row' => $tokenRow, 'restricted' => false];
        }

        if ($tokenRow !== null) {
            $tokenRow->forceFill(['token' => null])->save();
        }

        $phoneRow = CheckoutLead::query()
            ->where('phone', $phone)
            ->open()
            ->where('last_seen_at', '>=', $cutoff)
            ->latest('id')
            ->first();

        if ($this->reusable($phoneRow, $cutoff)) {
            if ($phoneIsFromUser) {
                $phoneRow->token = $token;

                return ['row' => $phoneRow, 'restricted' => false];
            }

            // This capture's own phone number was never verified (no
            // sign-in) - it only matched someone else's already-saved row by
            // coincidence or by a guessed number. Keep that row's own token
            // and let fill() only patch its blanks, never its saved values.
            return ['row' => $phoneRow, 'restricted' => true];
        }

        // The newest phone match existed but was not reusable (closed,
        // stale, or - just stamped by refreshOrdered() above - ordered).
        // Falling through here creates a new row on purpose; the next
        // capture on this browser or phone will find and reuse that new row.

        // Unless a purchase on this number landed within the hour: a new
        // row here would start life with created_at AFTER that purchase, so
        // refreshOrdered() can never match it to the order it is actually
        // about - a false "never ordered" alert 30 minutes later for
        // someone who just bought. This is the shopper coming Back to the
        // payment page, revisiting checkout, or a step-4 capture racing a
        // wallet-paid order that turns active right as this request lands.
        // Drop the capture outright; nothing here is worth saving.
        if (CheckoutLead::earliestPurchaseSince($phone, now()->subMinutes(self::RECENT_PURCHASE_MINUTES)) !== null) {
            return ['row' => null, 'restricted' => false];
        }

        if (!RateLimiter::attempt('checkout-lead-new:' . $ip, 30, fn () => true, 3600)) {
            return ['row' => null, 'restricted' => false];
        }

        return ['row' => new CheckoutLead(['phone' => $phone, 'token' => $token]), 'restricted' => false];
    }

    /**
     * Whether a candidate row can still be written to: not closed by staff,
     * not since ordered (refreshed here first, in case a purchase landed on
     * its number after it was last touched and nothing has stamped it yet),
     * and seen within the reuse window.
     */
    private function reusable(?CheckoutLead $row, Carbon $cutoff): bool
    {
        if ($row === null || !$row->isOpen()) {
            return false;
        }

        CheckoutLead::refreshOrdered([$row]);
        $row->refresh();

        return $row->isOpen()
            && $row->last_seen_at !== null
            && $row->last_seen_at->gte($cutoff);
    }

    /**
     * Writes what this call carries - freely on a fully trusted match, or
     * (when $restricted) only into fields the row does not already have a
     * saved value for. Step still only ever goes up and last_seen_at always
     * moves on, in both cases - neither reveals anything the row did not
     * already have.
     */
    private function fill(CheckoutLead $row, array $input, ?User $user, bool $restricted, bool $phoneIsFromUser): void
    {
        $name = $this->text($input['name'] ?? null, 120);

        if ($name === null && $user !== null) {
            $name = $this->text($user->name, 120);
        }

        $this->assignText($row, 'name', $name, $restricted);

        foreach (['state' => 100, 'city' => 100, 'address' => 500] as $field => $max) {
            $this->assignText($row, $field, $this->text($input[$field] ?? null, $max), $restricted);
        }

        // Read before fill() touches items below: "no basket yet" has to
        // mean the row's own state walking in, not what this call just set
        // it to.
        $hadNoBasketYet = $row->items === null;

        $items         = $this->buildItems(is_array($input['items'] ?? null) ? $input['items'] : []);
        $canWriteItems = !$restricted || blank($row->items);
        $wroteBasket   = false;

        if ($items !== [] && $canWriteItems) {
            $row->items  = $items;
            $wroteBasket = true;
        } elseif ($items === [] && $row->items === null && $canWriteItems) {
            $row->items = [];
        }

        // The client always sends a total, even 0 when its own basket is
        // empty - and an empty basket never replaces a saved one (above).
        // Writing that total anyway would zero out the figure that still
        // matches the kept basket. Safe whenever this call actually wrote
        // the basket it goes with, or the row never had one to clobber.
        if (isset($input['total']) && is_numeric($input['total']) && (!$restricted || $row->total === null)
            && ($wroteBasket || $hadNoBasketYet)) {
            $row->total = min(self::MAX_TOTAL, max(0, (float) $input['total']));
        }

        $this->fillStep($row, $input);

        // Only ever the shopper this row's phone actually belongs to - never
        // whoever happens to be signed in while typing someone else's number.
        if ($phoneIsFromUser && $user !== null) {
            $row->user_id = $user->id;
        }
    }

    /** Writes a text field freely, or (when $restricted) only when the row does not already have a saved value there. */
    private function assignText(CheckoutLead $row, string $field, ?string $value, bool $restricted): void
    {
        if ($value === null) {
            return;
        }

        if ($restricted && !blank($row->{$field})) {
            return;
        }

        $row->{$field} = $value;
    }

    /** Step only ever goes up for an existing row; a fresh row defaults to 1 on anything odd. */
    private function fillStep(CheckoutLead $row, array $input): void
    {
        $raw   = $input['step'] ?? null;
        $valid = is_numeric($raw) && in_array((int) $raw, [1, 2, 3, 4], true) ? (int) $raw : null;

        if (!$row->exists) {
            $row->step = $valid ?? CheckoutLead::STEP_TYPING;

            return;
        }

        if ($valid !== null) {
            $row->step = max($row->step, $valid);
        }
    }

    /**
     * The basket in its stored shape: product name read from the database
     * (never the payload's, which the browser could have faked), unknown or
     * soft-deleted product ids dropped, quantity clamped 1-999, at most 50
     * lines kept.
     */
    private function buildItems(array $itemsInput): array
    {
        $lines = array_slice(array_values($itemsInput), 0, self::MAX_ITEMS);

        $productIds = array_values(array_unique(array_filter(array_map(
            fn ($line) => is_array($line) && isset($line['product_id']) && is_numeric($line['product_id'])
                ? (int) $line['product_id']
                : null,
            $lines
        ), fn ($id) => $id !== null)));

        $names = Product::query()->whereIn('id', $productIds)->pluck('name', 'id');

        $result = [];

        foreach ($lines as $line) {
            if (!is_array($line)) {
                continue;
            }

            $productId = isset($line['product_id']) && is_numeric($line['product_id']) ? (int) $line['product_id'] : null;

            if ($productId === null || !$names->has($productId)) {
                continue;
            }

            $quantity = isset($line['quantity']) && is_numeric($line['quantity']) ? (int) $line['quantity'] : 1;
            $quantity = max(1, min(self::MAX_QUANTITY, $quantity));

            $price = isset($line['price']) && is_numeric($line['price']) ? max(0.0, (float) $line['price']) : 0.0;

            $variationId = isset($line['variation_id']) && is_numeric($line['variation_id'])
                ? (int) $line['variation_id']
                : null;

            $result[] = [
                'product_id'   => $productId,
                'variation_id' => $variationId,
                'name'         => $names->get($productId),
                'variation'    => $this->text($line['variation_names'] ?? null, 100),
                'quantity'     => $quantity,
                'price'        => $price,
            ];
        }

        return $result;
    }

    /** A browser-generated id (a UUID in practice): letters, digits, `_`/`-`, 16-64 chars - anything else is ignored. */
    private function sanitizeToken($value): ?string
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{16,64}$/', $value) === 1 ? $value : null;
    }

    /** Trimmed and length-capped; blank after trim means "not carried", not "clear it". */
    private function text($value, int $max): ?string
    {
        if (!is_string($value) && !is_numeric($value)) {
            return null;
        }

        $trimmed = trim((string) $value);

        if ($trimmed === '') {
            return null;
        }

        return mb_substr($trimmed, 0, $max);
    }
}
