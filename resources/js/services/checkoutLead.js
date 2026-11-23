/**
 * Checkout-lead capture for the storefront.
 *
 * Sends what a shopper has typed or chosen, and their basket, to
 * POST frontend/checkout-lead (the server side of "Incomplete Orders"), so
 * staff can call anyone who starts checkout but never finishes it. The
 * endpoint always answers 204 and nothing here reads the response - a
 * capture must never surface an error to the customer or hold up a tap.
 *
 * The token is bound to its owner - String(authInfo.id) once a session
 * exists, or anonOwner() on the guest form before one does - and kept in
 * localStorage as { token, owner } rather than a bare string. A shared
 * device signing out of one account and into (or as a guest into) another
 * must start a new row, never overwrite the first person's with the
 * second's; token(owner) only hands back the stored token when its owner
 * still matches, and mints a fresh one otherwise. A plain old string value,
 * or anything that fails to parse, counts as no token at all.
 *
 * anonOwner() is "anon:" plus an id kept in sessionStorage - per tab, not per
 * device - so two anonymous shoppers on the same shared computer (two tabs,
 * or one after another with the tab closed and reopened) never land on the
 * same row just because they were both "anon". Falls back to an id made once
 * per page load when sessionStorage itself throws.
 *
 * Minted with crypto.randomUUID when it exists; failing that,
 * crypto.getRandomValues as 32 hex characters; failing that too, a string
 * built from several Math.random() calls plus the clock, padded so it is
 * always at least 16 characters. Every shape stays inside the characters
 * the server's token regex accepts (^[A-Za-z0-9_-]{16,64}$).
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
const ANON_KEY = "checkout-lead-attempt";

export const DEBOUNCE_MS = 1500;

let timer = null;
let pending = null;
let pendingOwner = null;

// Used only when sessionStorage itself throws - still one id per page load,
// not a new one on every call, so repeated captures in that tab still agree.
let anonFallbackId = null;

function randomChunk() {
    return Math.random().toString(36).slice(2);
}

function randomHex(bytes) {
    const values = new Uint8Array(bytes);
    window.crypto.getRandomValues(values);
    return Array.from(values, (byte) => byte.toString(16).padStart(2, "0")).join("");
}

/** Always 16-64 characters of [A-Za-z0-9_-] - the only tokens the server keeps. */
function makeToken() {
    try {
        if (typeof window !== "undefined" && window.crypto) {
            if (window.crypto.randomUUID) {
                return window.crypto.randomUUID();
            }
            if (window.crypto.getRandomValues) {
                return randomHex(16);
            }
        }
    } catch (e) {
        // falls through to the manual fallback
    }

    return (randomChunk() + randomChunk() + randomChunk() + Date.now().toString(36)).padEnd(16, "0").slice(0, 40);
}

/**
 * "anon:" plus an id scoped to this tab (sessionStorage, not localStorage),
 * so a second anonymous shopper on the same shared device - a new tab, or
 * this one reopened - gets their own id rather than reusing whoever typed
 * here before.
 */
function anonOwner() {
    try {
        let id = window.sessionStorage.getItem(ANON_KEY);

        if (!id) {
            id = makeToken();
            window.sessionStorage.setItem(ANON_KEY, id);
        }

        return "anon:" + id;
    } catch (e) {
        // No sessionStorage (private window): one id for the rest of this
        // page's life is still better than a new one on every call.
        if (!anonFallbackId) {
            anonFallbackId = makeToken();
        }

        return "anon:" + anonFallbackId;
    }
}

/** The stored { token, owner } record, or null for anything else - missing, a legacy bare string, or corrupt JSON. */
function storedRecord() {
    let raw;

    try {
        raw = window.localStorage.getItem(TOKEN_KEY);
    } catch (e) {
        return null;
    }

    if (!raw) {
        return null;
    }

    try {
        const parsed = JSON.parse(raw);
        return parsed && typeof parsed === "object" && typeof parsed.token === "string" && typeof parsed.owner === "string"
            ? parsed
            : null;
    } catch (e) {
        // A legacy plain-string token, or junk - either way, not a record.
        return null;
    }
}

function token(owner) {
    const who = owner || anonOwner();
    const stored = storedRecord();

    if (stored && stored.owner === who) {
        return stored.token;
    }

    const made = makeToken();

    try {
        window.localStorage.setItem(TOKEN_KEY, JSON.stringify({ token: made, owner: who }));
    } catch (e) {
        // No storage (private window): a token that only lives for this one
        // call is better than throwing out of a checkout step.
    }

    return made;
}

function clearTimer() {
    if (timer) {
        globalThis.clearTimeout(timer);
        timer = null;
    }
}

function send(payload, owner) {
    try {
        axios.post("frontend/checkout-lead", {
            token: token(owner),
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
    anonOwner,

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

    /** options: { now, owner } - owner is who the token is bound to, see above. */
    capture(payload, options) {
        const opts = options || {};
        pending = payload;
        pendingOwner = opts.owner;
        clearTimer();

        if (opts.now) {
            const toSend = pending;
            const owner = pendingOwner;
            pending = null;
            pendingOwner = null;
            send(toSend, owner);
            return;
        }

        timer = globalThis.setTimeout(() => {
            timer = null;
            const toSend = pending;
            const owner = pendingOwner;
            pending = null;
            pendingOwner = null;
            if (toSend) {
                send(toSend, owner);
            }
        }, DEBOUNCE_MS);
    },

    /** A fresh visitor from here on - the next capture must not land on their row. */
    reset() {
        clearTimer();
        pending = null;
        pendingOwner = null;

        try {
            window.localStorage.removeItem(TOKEN_KEY);
        } catch (e) {
            // ignore
        }
    },
};
