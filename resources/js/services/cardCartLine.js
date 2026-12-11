/**
 * The cart line a product card adds: one unit at the card's price.
 *
 * Shared by the shop card (ProductListComponent) and the mascot's cards
 * (components/frontend/adviser), so a product added from her panel meets the
 * same stock rules, purchase limit and price as one added from a listing.
 */
export function cardCartLine(product) {
    // Determine the correct price based on whether it's an offer
    const finalPrice = product.is_offer ? (product.flat_discounted_price || 0) : (product.flat_price || 0);
    const oldPrice = product.flat_price || 0;

    return {
        name: product.name,
        // Lets the cart row link back to the product and lets the cart
        // re-read this line's price later (frontendCart/sync).
        slug: product.slug || null,
        product_id: product.id,
        image: product.cover,
        variation_names: '',
        variation_id: 0,
        sku: product.sku || '',
        // A listing that did not load stock sends null, which the cart
        // treats as untracked - it must not be invented as 100, or an
        // out-of-stock product is accepted everywhere and refused only
        // by the server at Confirm Order. Same for the purchase limit:
        // 0 or missing means "no limit", never 999.
        stock: product.stock === null || product.stock === undefined ? null : Number(product.stock),
        taxes: product.taxes || [],
        shipping: product.shipping || {},
        quantity: 1,
        discount: product.discount || 0,
        price: finalPrice,
        old_price: oldPrice,
        total_price: finalPrice,
        maximum_purchase_quantity: product.maximum_purchase_quantity || 0,
        // Only campaign resources emit price_source; every other
        // listing that renders this card falls through to "catalogue".
        // It is what keeps a campaign-priced line and a normally
        // priced line for the same product apart in the cart.
        price_source: product.price_source || 'catalogue',
        campaign_id: product.campaign_id || null
    };
}

/**
 * The language key that explains why the cart refused a line
 * (frontendCart/lists rejects with message "maximum_quantity" or "stockOut").
 */
export function cartErrorKey(err) {
    if (err && err.message === 'maximum_quantity') {
        return 'message.maximum_quantity';
    }
    if (err && err.message === 'stockOut') {
        return 'message.stock_out';
    }
    return 'message.something_went_wrong';
}

/**
 * Whether the cart already holds this very line: the same product, with no
 * size or shade chosen, at the same kind of price. A campaign price and a
 * chosen variation are lines of their own.
 */
export function lineInCart(lists, line) {
    return (lists || []).some((item) =>
        item.product_id === line.product_id
        && Number(item.variation_id || 0) === Number(line.variation_id || 0)
        && (item.price_source || "catalogue") === (line.price_source || "catalogue")
    );
}
