import axios from "axios";
import { tr } from "./cashCalculationText";
import { unlockHeaders } from "./cashUnlock";

// Long enough for a slow mobile line, short enough that a dead one is noticed
// instead of the button spinning for minutes.
export const READ_TIMEOUT = 20000;
export const WRITE_TIMEOUT = 30000;

function newKey() {
    try {
        if (window.crypto && window.crypto.randomUUID) {
            return window.crypto.randomUUID();
        }
    } catch (e) {
        // Older browsers and plain-http pages: the fallback below.
    }
    return Date.now().toString(36) + "-" + Math.random().toString(36).slice(2) + Math.random().toString(36).slice(2);
}

// The server keeps the answer to a save this long (Idempotent::KEEP_MINUTES).
const KEEP_MS = 15 * 60 * 1000;
const UNANSWERED = "cash_unanswered_saves";

// What stands for one save: a short fingerprint, never the entry itself, since
// it is kept in the browser (a customer's number, a note). PINs are left out
// before that - a fingerprint with a PIN in it could be guessed back - and a
// save refused for its PIN may be sent again with the same key anyway.
function signatureOf(url, data) {
    const text = url + "|" + JSON.stringify(data, (name, value) => (/(^|_)pin(_|$)/.test(name) ? undefined : value));
    let a = 0xdeadbeef;
    let b = 0x41c6ce57;
    for (let i = 0; i < text.length; i++) {
        const code = text.charCodeAt(i);
        a = Math.imul(a ^ code, 2654435761);
        b = Math.imul(b ^ code, 1597334677);
    }
    a = Math.imul(a ^ (a >>> 16), 2246822507) ^ Math.imul(b ^ (b >>> 13), 3266489909);
    b = Math.imul(b ^ (b >>> 16), 2246822507) ^ Math.imul(a ^ (a >>> 13), 3266489909);
    return (b >>> 0).toString(36) + "-" + (a >>> 0).toString(36);
}

// Saves that got no clear answer, by signature: { key, at }. In the browser's
// storage so they outlive the box and a reload; this copy serves a browser
// that refuses storage.
let unanswered = {};

function stillUnanswered() {
    try {
        const kept = window.localStorage.getItem(UNANSWERED);
        if (kept) {
            const list = JSON.parse(kept);
            unanswered = list && typeof list === "object" && !Array.isArray(list) ? list : {};
        }
    } catch (e) {
        // The copy in memory.
    }
    // Run out, or not something this page wrote.
    Object.keys(unanswered).forEach((signature) => {
        const entry = unanswered[signature];
        if (!entry || !(entry.at > Date.now() - KEEP_MS)) {
            delete unanswered[signature];
        }
    });
    return unanswered;
}

function keep(signature, entry) {
    const list = stillUnanswered();
    if (entry) {
        list[signature] = entry;
    } else if (list[signature]) {
        delete list[signature];
    } else {
        return;
    }
    try {
        window.localStorage.setItem(UNANSWERED, JSON.stringify(list));
    } catch (e) {
        // The copy in memory.
    }
}

/**
 * A save that is safe to send again. When the answer is lost on a slow line
 * the server may already have saved it; sending the same data again reuses
 * the same one-time key, and the server answers from the first save instead
 * of saving twice (see the Idempotent middleware). Changed data is a new save
 * with a new key, and so is the same data again after a success - two equal
 * cash-ins in a row are two cash-ins.
 *
 * `memo` is a plain object the caller keeps for one form. A save left without
 * a clear answer is remembered beyond it: the same entry typed again after
 * the box was closed, or the page reloaded, is still the same save.
 *
 * The answer's `replayed` says it came from the first try: nothing was saved
 * this time.
 */
export function save(url, data, memo) {
    const signature = signatureOf(url, data);
    if (memo.signature !== signature) {
        const waiting = stillUnanswered()[signature];
        memo.signature = signature;
        memo.key = waiting ? waiting.key : newKey();
        memo.at = waiting ? waiting.at : Date.now();
    }

    // With the figures unlocked, the answer may carry them too (a count's
    // expected amount and difference, a row's balance after).
    return axios.post(url, data, {
        timeout: WRITE_TIMEOUT,
        headers: { "X-Idempotency-Key": memo.key, ...unlockHeaders(data && data.outlet_id) },
    }).then((res) => {
        memo.signature = "";
        keep(signature, null);
        res.replayed = !!(res.headers && res.headers["x-idempotent-replay"]);
        return res;
    }, (err) => {
        // No answer, or the host's own error page: the server may have saved
        // it. A refusal (wrong PIN, missing field) saved nothing - but says
        // nothing about an earlier try either, so it forgets nothing.
        const status = (err && err.response && err.response.status) || 0;
        if (!status || status >= 500) {
            keep(signature, { key: memo.key, at: memo.at });
        }
        throw err;
    });
}

// What to tell the employee when a save did not go through.
export function failure(err) {
    if (err && err.isNetworkError) {
        return tr("network_retry");
    }
    const body = (err && err.response && err.response.data) || {};
    return body.message || tr("something_wrong");
}
