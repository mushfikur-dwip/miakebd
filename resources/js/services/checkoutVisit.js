// Checkout and payment are different screens of one attempt in this tab.
// Once an order exists, the next checkout starts a new attempt, even when
// its basket is identical. A late receipt must never reset that newer attempt.
const CHECKOUT_KEY = 'pixel-current-checkout';
const receiptKey = (id) => 'checkout-receipt:' + id;

export function beginCheckout(lines) {
    if (!lines.length) return false;
    const items = lines.map((line) => [
        String(line.product_id), String(line.variation_id || 0), line.price_source || 'catalogue', Number(line.quantity),
    ]);
    const signature = JSON.stringify(items.sort());
    try {
        if (window.sessionStorage.getItem(CHECKOUT_KEY) === signature) return false;
        window.sessionStorage.setItem(CHECKOUT_KEY, signature);
    } catch {
        // The checkout still works when browser storage is unavailable.
    }
    return true;
}

export function rememberPlacedOrder(id) {
    try {
        window.sessionStorage.setItem(receiptKey(id), '1');
        window.sessionStorage.removeItem(CHECKOUT_KEY);
    } catch {}
}

export function wasPlacedHere(id) {
    try {
        return window.sessionStorage.getItem(receiptKey(id)) === '1';
    } catch {
        return false;
    }
}

export function forgetPlacedOrder(id) {
    try {
        window.sessionStorage.removeItem(receiptKey(id));
    } catch {}
}
