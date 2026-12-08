// Quantity controls follow the cart store's rules: a positive stock or purchase
// limit bounds the value; a missing or zero limit does not cap the input.
export function quantityLimit(product) {
    const limits = [product.stock, product.maximum_purchase_quantity]
        .map(Number)
        .filter(value => Number.isFinite(value) && value > 0);
    return limits.length ? Math.min(...limits) : Infinity;
}

export function normalizeQuantity(value, product = {}) {
    const parsed = parseInt(value, 10);
    const quantity = Number.isFinite(parsed) && parsed > 0 ? parsed : 1;
    return Math.min(quantity, quantityLimit(product));
}

export function quantityAtLimit(product) {
    return normalizeQuantity(product.quantity) >= quantityLimit(product);
}
