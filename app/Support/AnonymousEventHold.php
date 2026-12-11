<?php

namespace App\Support;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Checkout and basket events from a visitor the shop does not know yet, held
 * back for a few minutes in case they are about to say who they are.
 *
 * A guest's InitiateCheckout fires as the checkout page opens - before the
 * guest form has asked for a name and a phone number - and their AddToCart
 * earlier still. Sent at once, the server's copies of those events carried
 * only an IP address, a browser and the pixel's cookies, and Meta rated their
 * matching 4.4 (InitiateCheckout) and 6.1 (AddToCart) out of 10 on
 * 2026-11-21: there was no person in them to match.
 *
 * So TrackingController stores them held (`ready = false`). Once the guest
 * form has started the guest session and saved the address, or the visitor
 * signs in, the browser names the events it reported
 * (TrackingController::identify) and each is filled in with that customer's
 * hashed phone, name, id and district and let go - under the event_id it
 * already had, so the browser's copy and this one still count as one event.
 * Whatever nobody claims goes out after MINUTES just as it was: someone who
 * leaves at the guest form is exactly who "reached checkout but did not buy"
 * is for.
 */
final class AnonymousEventHold
{
    /**
     * The events that come before the guest form. Never Purchase: that has a
     * hold of its own, for the payment, and nothing here may release it.
     */
    public const EVENTS = ['InitiateCheckout', 'AddToCart'];

    /** Time enough to fill the guest form in; still recent to Meta and TikTok. */
    public const MINUTES = 15;

    public static function applies(string $event, ?Authenticatable $user): bool
    {
        return $user === null && in_array($event, self::EVENTS, true);
    }
}
