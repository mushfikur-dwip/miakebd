/**
 * The coupon code a shopper typed before they had an account.
 *
 * Coupons are used from an account (the shop's rule), so a visitor's Apply only
 * holds the code until the one-click account exists. The coupon panel is on both
 * the cart step and the address step, and the component is destroyed in between,
 * so the code cannot live in its own data or it is lost on the way - which is
 * what happened: the shopper typed it again, or gave up.
 *
 * In memory for this page visit only, deliberately: the cart module is
 * persisted to localStorage (store/index.js), and a code left there would come
 * back days later and be applied to a basket it was never meant for.
 */
let code = null;

export default {
    /** Keeps a typed code; an empty one clears the hold. */
    hold(value) {
        const trimmed = String(value === null || value === undefined ? "" : value).trim();
        code = trimmed === "" ? null : trimmed;
    },

    /** The held code, or null. */
    held() {
        return code;
    },

    /** Used, removed, or no longer wanted. */
    release() {
        code = null;
    },
};
