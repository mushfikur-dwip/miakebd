/**
 * The till's stock rule (2026-10-31, "sold beyond stock").
 *
 * While the "stock cannot be zero" switch is on, a counted product cannot go
 * into the cart beyond what the branch holds: the server marks such products
 * stock_limited. Switch off, or an uncounted product, and there is no limit -
 * the sale goes through and is recorded as sold beyond stock.
 */
export function exceedsStock(line, wanted) {
    return Boolean(line && line.stock_limited) && Number(wanted) > Number(line.stock ?? 0);
}

/** How many more of an item the till may add, given what the cart already holds of it. */
export function roomLeft(item, inCart = 0) {
    if (!item || !item.stock_limited) {
        return Infinity;
    }

    return Math.max(0, Number(item.stock ?? 0) - Number(inCart || 0));
}

/**
 * The message for a refused quantity (the cart rejects with {name, stock}):
 * how many the branch has when it has some, "Stock Out" when it has none.
 */
export function refusalText(t, err) {
    const stock = Number(err && err.stock);
    const name  = err && err.name ? err.name + ': ' : '';

    return name + (stock > 0 ? t('message.only_n_in_stock', { n: stock }) : t('label.stock_out'));
}

/**
 * A tile's corner badge: the branch's count; a red "Stock Out" only when the
 * till refuses the product; otherwise a plain 0 - nothing recorded, but it
 * still sells (switch off, or a product whose stock is not counted).
 */
export function tileBadge(product) {
    const stock = Number(product && product.stock);
    if (stock > 0) {
        return { tone: 'count', count: stock };
    }

    return { tone: product && product.stock_out ? 'out' : 'zero', count: 0 };
}
