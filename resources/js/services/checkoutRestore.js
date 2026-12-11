import { cardCartLine, lineInCart } from "./cardCartLine.js";

/**
 * The link in the "your order is waiting" text (/c/<code>): turns what the shop
 * answers (GET frontend/checkout-lead/basket/<code>, App\Services\
 * CheckoutLeadBasket) into cart lines, the very shape a product card or the
 * product page adds - so a restored line meets the same stock rules, purchase
 * limit and price check as one added by hand.
 *
 * Prices are the shop's of today, never the ones the browser saved.
 */
export function restoreLines(data) {
    const saved = data && Array.isArray(data.lines) ? data.lines : [];
    const lines = [];

    saved.forEach((item) => {
        if (!item || !item.card || !item.card.id) {
            return;
        }

        const line = cardCartLine(item.card);
        // The product's own code, kept beside a chosen size's (what the pixel
        // and the order read) - the product page sets the same.
        line.product_sku = item.card.sku || '';

        const variation = item.variation;
        if (variation && Number(variation.id) > 0) {
            line.variation_id = Number(variation.id);
            line.variation_names = variation.names || '';
            line.sku = variation.sku || '';
            line.stock = variation.stock === null || variation.stock === undefined ? null : Number(variation.stock);
            line.price = Number(variation.price) || 0;
            line.old_price = Number(variation.old_price) || 0;
            line.discount = Number(variation.discount) || 0;
            line.price_source = 'catalogue';
            line.campaign_id = null;
        }

        line.quantity = Math.max(1, parseInt(item.quantity, 10) || 1);
        line.total_price = line.price * line.quantity;
        lines.push(line);
    });

    return lines;
}

/**
 * The lines the browser does not hold yet. The text is mostly opened on the
 * phone that left checkout, whose basket is still there: adding it again would
 * double every quantity. A line already present is left exactly as the shopper
 * has it, changed quantity included.
 */
export function linesToAdd(cartLists, lines) {
    return (lines || []).filter((line) => !lineInCart(cartLists, line));
}

/**
 * Where the shopper goes next and what they are told.
 *
 * With anything in the basket it is checkout - their own basket is theirs
 * whatever became of the link. With nothing, the shop's front page: `failed`
 * (the shop could not be reached) is kept apart from `expired`, since that
 * link may work on the next tap.
 */
export function outcome({ cartCount = 0, skipped = 0, expired = false, failed = false } = {}) {
    const leftOut = Number(skipped) > 0 && !expired && !failed;
    const told = (route, message, tone) => ({ route, message, tone: message ? tone : null });

    if (Number(cartCount) > 0) {
        return told('frontend.checkout.checkout', leftOut ? 'message.basket_some_unavailable' : null, 'warning');
    }

    if (failed) {
        return told('frontend.home', 'message.something_went_wrong', 'error');
    }

    if (leftOut) {
        return told('frontend.home', 'message.basket_some_unavailable', 'warning');
    }

    return told('frontend.home', 'message.basket_link_expired', 'info');
}
