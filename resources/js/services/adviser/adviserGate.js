import activityEnum from "../../enums/modules/activityEnum.js";

/**
 * Where the mascot's launcher may show (2026-12-05).
 *
 * Admin -> AI Helper saves adviser_status as 5 (on) or 10 (off), and it is
 * 10 until the owner flips it (App\Support\Adviser\AdviserSettings). Anything
 * else - settings not loaded yet, an install from before she existed - is
 * off, as with the cookie pop-up's switch (services/cookiePopup.js).
 */
export function adviserOn(setting) {
    return Number(setting?.adviser_status) === activityEnum.ENABLE;
}

// Nothing competes with the checkout bar once a shopper is in the funnel
// (the cart page included, on purpose), the order page has its own help box,
// and the sign-in and review-reminder pages are single-purpose.
const HIDDEN_ROUTES = ["frontend.account.orderDetails", "frontend.rate"];
const HIDDEN_ROUTE_GROUPS = ["frontend.checkout", "auth"];

export function hiddenOnRoute(routeName) {
    if (typeof routeName !== "string") {
        return false;
    }

    return HIDDEN_ROUTES.includes(routeName)
        || HIDDEN_ROUTE_GROUPS.some((group) => routeName === group || routeName.startsWith(group + "."));
}

// The same pages by address: router/modules/frontendRoutes.js and
// authRoutes.js. A test reads those files, so a new sign-in page that is
// not listed here fails it.
const HIDDEN_PATHS = [
    /^\/checkout(\/|$)/,
    /^\/account\/order-details(\/|$)/,
    /^\/rate\//,
    /^\/login(\/|$)/,
    /^\/signup(\/|$)/,
    /^\/forgot-password(\/|$)/,
];

export function hiddenOnPath(pathname) {
    if (typeof pathname !== "string") {
        return false;
    }

    return HIDDEN_PATHS.some((pattern) => pattern.test(pathname));
}

/**
 * The storefront shell is drawn one tick before the router has matched a
 * route (DefaultComponent.initialTheme), and that blank route has no name:
 * until it matches, the address bar decides. After that the route does - the
 * address bar still shows the page being left while a navigation runs.
 */
export function showLauncher({ setting, route, pathname, isFrontend } = {}) {
    if (isFrontend !== true || !adviserOn(setting)) {
        return false;
    }

    const matched = Array.isArray(route?.matched) && route.matched.length > 0;

    if (!matched) {
        return !hiddenOnPath(pathname);
    }

    return !hiddenOnRoute(route.name) && !hiddenOnPath(route.path);
}
