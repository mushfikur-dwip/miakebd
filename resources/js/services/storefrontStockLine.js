/**
 * The product page's stock line (sold beyond stock, 2026-11-01).
 *
 * stock is what the cart is capped at. While the "stock cannot be zero"
 * switch is off it is the site's non-purchase quantity, not what the shop
 * holds, so the page prints shelf_stock - the real count of a counted product
 * - when the server sends one:
 *
 *   { kind: 'out' }             "Stock out": it cannot be bought
 *   { kind: 'count', count }    "Available: (count)"
 *   { kind: 'order' }           "Available to order": sold beyond stock, nothing on the shelf
 *
 * An uncounted product (shelf null) prints its figure as it always did.
 */
export function stockLine(stock, shelf) {
    if (!(Number(stock) > 0)) {
        return { kind: 'out' };
    }
    if (shelf === null || shelf === undefined) {
        return { kind: 'count', count: Number(stock) };
    }

    return Number(shelf) > 0 ? { kind: 'count', count: Number(shelf) } : { kind: 'order' };
}
