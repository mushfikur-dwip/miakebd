<?php

namespace App\Services;

use App\Models\CheckoutLead;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Carbon;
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
 * exception is logged and swallowed - the caller always answers 204.
 */
class CheckoutLeadCapture
{
    /** One person keeps one open row across this many days of silence. */
    private const REUSE_WINDOW_DAYS = 7;

    private const MAX_ITEMS = 50;
    private const MAX_QUANTITY = 999;

    public function capture(array $input, ?User $user, string $ip): ?CheckoutLead
    {
        try {
            return $this->resolve($input, $user, $ip);
        } catch (\Throwable $e) {
            Log::info('checkout-lead capture failed', ['error' => $e->getMessage()]);

            return null;
        }
    }

    private function resolve(array $input, ?User $user, string $ip): ?CheckoutLead
    {
        $token = $this->sanitizeToken($input['token'] ?? null);

        if ($token === null) {
            return null;
        }

        $phone = $user ? CheckoutLead::localPhone($user->phone) : null;
        $phone ??= CheckoutLead::localPhone($input['phone'] ?? null);

        if ($phone === null) {
            return null;
        }

        $cutoff = now()->subDays(self::REUSE_WINDOW_DAYS);

        $row = $this->findRow($token, $phone, $cutoff, $ip);

        if ($row === null) {
            return null;
        }

        $row->phone        = $phone;
        $row->country_code = '+880';

        $this->fill($row, $input, $user);

        $row->last_seen_at = now();
        $row->save();

        return $row;
    }

    /**
     * The row this capture should write to: the browser's own token row when
     * it is still open and recent; else the newest open row on this phone
     * (seen within the reuse window); else a brand new row, guarded by the
     * per-IP rate limit. A token row that loses out gives its token up (the
     * column is unique) so a fresh row can claim it.
     */
    private function findRow(string $token, string $phone, Carbon $cutoff, string $ip): ?CheckoutLead
    {
        $tokenRow = CheckoutLead::query()->where('token', $token)->first();

        if ($this->reusable($tokenRow, $cutoff)) {
            return $tokenRow;
        }

        if ($tokenRow !== null) {
            $tokenRow->forceFill(['token' => null])->save();
        }

        $phoneRow = CheckoutLead::query()
            ->where('phone', $phone)
            ->where('status', '!=', CheckoutLead::STATUS_NOT_INTERESTED)
            ->whereNull('ordered_order_id')
            ->where('last_seen_at', '>=', $cutoff)
            ->latest('id')
            ->first();

        if ($this->reusable($phoneRow, $cutoff)) {
            $phoneRow->token = $token;

            return $phoneRow;
        }

        if (!RateLimiter::attempt('checkout-lead-new:' . $ip, 30, fn () => true, 3600)) {
            return null;
        }

        return new CheckoutLead(['phone' => $phone, 'token' => $token]);
    }

    /**
     * Whether a candidate row can still be written to: not closed by staff,
     * not since ordered (refreshed here first, in case a purchase landed on
     * its number after it was last touched and nothing has stamped it yet),
     * and seen within the reuse window.
     */
    private function reusable(?CheckoutLead $row, Carbon $cutoff): bool
    {
        if ($row === null) {
            return false;
        }

        if ((int) $row->status === CheckoutLead::STATUS_NOT_INTERESTED) {
            return false;
        }

        CheckoutLead::refreshOrdered([$row]);
        $row->refresh();

        return $row->ordered_order_id === null
            && $row->last_seen_at !== null
            && $row->last_seen_at->gte($cutoff);
    }

    /**
     * Writes only what this call actually carries: a blank name/state/city/
     * address never erases a saved one, an empty basket never replaces a
     * non-empty one, and step only ever goes up.
     */
    private function fill(CheckoutLead $row, array $input, ?User $user): void
    {
        $name = $this->text($input['name'] ?? null, 120);

        if ($name === null && $user !== null) {
            $name = $this->text($user->name, 120);
        }

        if ($name !== null) {
            $row->name = $name;
        }

        foreach (['state' => 100, 'city' => 100, 'address' => 500] as $field => $max) {
            $value = $this->text($input[$field] ?? null, $max);

            if ($value !== null) {
                $row->{$field} = $value;
            }
        }

        $items = $this->buildItems(is_array($input['items'] ?? null) ? $input['items'] : []);

        if ($items !== []) {
            $row->items = $items;
        } elseif ($row->items === null) {
            $row->items = [];
        }

        if (isset($input['total']) && is_numeric($input['total'])) {
            $row->total = max(0, (float) $input['total']);
        }

        $this->fillStep($row, $input);

        if ($user !== null) {
            $row->user_id = $user->id;
        }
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

    /** Required, non-blank, at most 64 chars after trim - otherwise the whole request is ignored. */
    private function sanitizeToken($value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        if ($trimmed === '' || mb_strlen($trimmed) > 64) {
            return null;
        }

        return $trimmed;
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
