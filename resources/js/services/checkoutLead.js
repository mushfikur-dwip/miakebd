/**
 * Checkout-lead capture for the storefront.
 *
 * Sends what a shopper has typed or chosen, and their basket, to
 * POST frontend/checkout-lead (the server side of "Incomplete Orders"), so
 * staff can call anyone who starts checkout but never finishes it. The
 * endpoint always answers 204 and nothing here reads the response - a
 * capture must never surface an error to the customer or hold up a tap.
 *
 * One token per browser - crypto.randomUUID when it exists, otherwise a
 * string built from several Math.random() calls plus the clock, long enough
 * and from the same characters the server's token regex accepts
 * (^[A-Za-z0-9_-]{16,64}$) - kept in localStorage so a visitor who comes
 * back to finish an earlier attempt updates that same row instead of
 * starting a new one.
 *
 * Debounced, with one pending payload and one timer for the whole module
 * rather than per page instance: typing in the guest form fires this on
 * every keystroke, and a row (or a request) per keystroke would be far more
 * than the server needs. capture(payload) replaces whatever was waiting and
 * restarts the wait; capture(payload, { now: true }) sends at once and drops
 * anything still pending - for moments that must not be lost to a tab
 * closing early: an address saved, Confirm Order pressed.
 */
import axios from "axios";
import phoneService from "./phoneService";

const TOKEN_KEY = "checkout-lead-token";

export const DEBOUNCE_MS = 1500;

let timer = null;
let pending = null;

function randomChunk() {
    return Math.random().toString(36).slice(2);
}

/** Always 16-64 characters of [A-Za-z0-9_-] - the only tokens the server keeps. */
function makeToken() {
    try {
        if (typeof window !== "undefined" && window.crypto && window.crypto.randomUUID) {
            return window.crypto.randomUUID();
        }
    } catch (e) {
        // falls through to the manual fallback
    }

    return (randomChunk() + randomChunk() + randomChunk() + Date.now().toString(36)).slice(0, 40);
}

function token() {
    try {
        const stored = window.localStorage.getItem(TOKEN_KEY);
        if (stored) {
            return stored;
        }

        const made = makeToken();
        window.localStorage.setItem(TOKEN_KEY, made);
        return made;
    } catch (e) {
        // No storage (private window): a token that only lives for this one
        // call is better than throwing out of a checkout step.
        return makeToken();
    }
}

function clearTimer() {
    if (timer) {
        globalThis.clearTimeout(timer);
        timer = null;
    }
}

function send(payload) {
    try {
        axios.post("frontend/checkout-lead", {
            token: token(),
            step: payload.step,
            name: payload.name || "",
            phone: phoneService.local(payload.phone || ""),
            state: payload.state || "",
            city: payload.city || "",
            address: payload.address || "",
            items: payload.items || [],
            total: payload.total || 0,
        }).catch(() => {});
    } catch (e) {
        // ignore - a dropped lead is cheaper than a broken checkout
    }
}

export default {
    DEBOUNCE_MS,
    token,

    /** Cart lines as the storefront cart stores them, trimmed to what a lead needs. */
    fromCart(lines, total) {
        return {
            items: (lines || []).map((line) => ({
                product_id: line.product_id,
                variation_id: line.variation_id,
                variation_names: line.variation_names,
                quantity: line.quantity,
                price: line.price,
            })),
            total: total,
        };
    },

    capture(payload, options) {
        pending = payload;
        clearTimer();

        if (options && options.now) {
            const toSend = pending;
            pending = null;
            send(toSend);
            return;
        }

        timer = globalThis.setTimeout(() => {
            timer = null;
            const toSend = pending;
            pending = null;
            if (toSend) {
                send(toSend);
            }
        }, DEBOUNCE_MS);
    },

    /** A fresh visitor from here on - the next capture must not land on their row. */
    reset() {
        clearTimer();
        pending = null;

        try {
            window.localStorage.removeItem(TOKEN_KEY);
        } catch (e) {
            // ignore
        }
    },
};
