// The branch PIN's unlock of the Cash Calculation figures: one branch at a
// time, in this tab's memory only. Never in storage, so a reload, another tab
// or leaving the page is locked again. The server checks the note on every
// request (App\Support\CashViewLock); this module only carries it.

export const UNLOCK_HEADER = "X-Cash-Unlock";

let current = null;

export function setUnlock(outletId, token, seconds) {
    current = { outletId: Number(outletId), token: String(token), expiresAt: Date.now() + Number(seconds) * 1000 };
}

export function clearUnlock() {
    current = null;
}

// The live unlock - { outletId, token, expiresAt } - or null once it has run out.
export function activeUnlock() {
    if (current && current.expiresAt <= Date.now()) {
        current = null;
    }
    return current;
}

// The header for a request about outletId. A request that names no branch
// (a reversal names only its entry) carries the unlocked branch's note; the
// server opens nothing unless the note is for the branch it works on.
export function unlockHeaders(outletId = null) {
    const unlock = activeUnlock();
    if (!unlock) {
        return {};
    }
    if (outletId !== null && outletId !== undefined && outletId !== "" && Number(outletId) !== unlock.outletId) {
        return {};
    }
    return { [UNLOCK_HEADER]: unlock.token };
}
