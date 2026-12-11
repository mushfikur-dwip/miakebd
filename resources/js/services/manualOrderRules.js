/**
 * Online Orders -> Add Order (2026-11-10): the bookkeeping of the order form
 * - lines, quantities, what a branch is short of, the total - kept apart from
 * the component so node can test it. No imports on purpose.
 *
 * The server prices everything (ManualOrderService); these figures only show
 * staff what the server will charge, and the total is sent back for it to
 * check against its own.
 */

export const MAX_QUANTITY = 10000;

/** Money to two places, the way the server rounds it. */
export function round2(value) {
    const number = Number(value);

    return Number.isFinite(number) ? Math.round((number + Number.EPSILON) * 100) / 100 : 0;
}

/** One line per product, or per variation of a product. */
export function lineKey(item) {
    return item.product_id + "-" + (item.variation_id || 0);
}

/** A whole number from 1 to MAX_QUANTITY, whatever was typed. */
export function toQuantity(value) {
    const number = Math.floor(Number(value));

    if (!Number.isFinite(number) || number < 1) {
        return 1;
    }

    return Math.min(number, MAX_QUANTITY);
}

/** A search result onto the lines. Picking the same item again raises its quantity. */
export function addItem(lines, item) {
    const key = lineKey(item);
    const index = lines.findIndex((line) => line.key === key);

    if (index >= 0) {
        return lines.map((line, at) => (at === index ? { ...line, quantity: toQuantity(line.quantity + 1) } : line));
    }

    return [
        ...lines,
        {
            key,
            product_id: item.product_id,
            variation_id: item.variation_id || null,
            name: item.name,
            variation_names: item.variation_names || "",
            sku: item.sku || "",
            image: item.image || "",
            price: round2(item.price),
            old_price: round2(item.old_price),
            // A running campaign's name when the price is its special price.
            campaign: item.campaign || null,
            stock: Number(item.stock) || 0,
            counted: Boolean(item.counted),
            stock_limited: Boolean(item.stock_limited),
            quantity: 1,
        },
    ];
}

export function setQuantity(lines, index, value) {
    return lines.map((line, at) => (at === index ? { ...line, quantity: toQuantity(value) } : line));
}

export function removeLine(lines, index) {
    return lines.filter((line, at) => at !== index);
}

/** Units a line asks for beyond what the branch holds; never anything for an item the shop does not count. */
export function shortfall(line) {
    if (!line || !line.counted) {
        return 0;
    }

    return Math.max(0, toQuantity(line.quantity) - Math.max(0, Number(line.stock) || 0));
}

/** A short line the server will refuse ("stock cannot be zero" on), not merely mark beyond stock. */
export function blocks(line) {
    return Boolean(line && line.stock_limited) && shortfall(line) > 0;
}

/** The quote's fresh price and the branch's stock onto the lines it was asked for. */
export function applyQuote(lines, quoted) {
    return lines.map((line) => {
        const fresh = (quoted || []).find((row) => row.product_id === line.product_id
            && (row.variation_id || null) === (line.variation_id || null));

        return fresh
            ? {
                ...line,
                price: round2(fresh.price),
                old_price: fresh.old_price === undefined ? line.old_price : round2(fresh.old_price),
                campaign: fresh.campaign || null,
                stock: Number(fresh.stock) || 0,
                counted: Boolean(fresh.counted),
                stock_limited: Boolean(fresh.stock_limited),
            }
            : line;
    });
}

export function subtotalOf(lines) {
    return round2(lines.reduce((sum, line) => sum + round2(line.price) * toQuantity(line.quantity), 0));
}

/**
 * Staff's own discount in taka: a % is a share of the items subtotal, as at
 * the till (2026-12-11); the order always stores the taka figure.
 */
export function staffDiscount(subtotal, type, value) {
    const typed = Math.max(0, Number(value) || 0);

    return type === "percent" ? round2((round2(subtotal) * typed) / 100) : round2(typed);
}

/** subtotal - discount - coupon + tax + delivery charge: the server's formula. */
export function orderTotal({ subtotal = 0, tax = 0, discount = 0, coupon = 0, shipping = 0 }) {
    return round2(round2(subtotal) - round2(discount) - round2(coupon) + round2(tax) + round2(shipping));
}

/** The lines as the quote and the order endpoints take them: what and how many, never a price. */
export function requestLines(lines) {
    return lines.map((line) => ({
        product_id: line.product_id,
        variation_id: line.variation_id || null,
        quantity: toQuantity(line.quantity),
    }));
}

/**
 * The body of POST admin/online-order. `discount` is staff's discount in taka
 * (a % already turned into taka), `couponId` the coupon the quote applied.
 */
export function payload(form, lines, total, { discount = round2(form.discount), couponId = 0 } = {}) {
    return {
        source: form.source,
        outlet_id: form.outlet_id,
        order_type: form.order_type,
        phone: form.phone,
        full_name: String(form.full_name || "").trim(),
        state: form.state || null,
        thana: form.thana || null,
        address: String(form.address || "").trim(),
        lines: requestLines(lines),
        discount: round2(discount),
        coupon_id: Number(couponId) || 0,
        shipping_charge: round2(form.shipping_charge),
        paid: Boolean(form.paid),
        note: String(form.note || "").trim(),
        total: round2(total),
    };
}
