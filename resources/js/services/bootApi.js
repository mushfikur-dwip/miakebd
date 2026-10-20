/**
 * API answers the server already printed into the page.
 *
 * On a first visit the product page could not draw its gallery until the
 * bundle had run AND GET /api/frontend/product/show had gone to the server and
 * back: ~0.3s on a 4G phone, after everything else. RootController::product()
 * puts that answer in the HTML as
 * window.__BOOT_API__ = { locale, responses: { "<url>": <json> } }, keyed by
 * the exact URL the store asks for, and the axios interceptor in app.js hands
 * the matching request its answer without the round trip.
 *
 * Measured on a throttled 4G phone (2026-10-21): it pays on the product page
 * (largest paint -0.44s with the page's chunk preloaded). The home page's
 * slides were tried the same way and rejected: the hero then joins the first
 * paint, which came later by about as much as the hero came sooner.
 *
 * Deliberately narrow, so it can never show something the server would not:
 * - GET only, exact URL match - if the app ever builds the URL differently it
 *   simply goes to the network, as before;
 * - each answer is used once - coming back to the screen asks the server;
 * - guests only - the page is rendered without the visitor's login, so its
 *   answer has no wishlist and no account-specific prices;
 * - only in the language the server rendered it in.
 */
export function takeBootResponse(config, { boot, guest, language }) {
    if (!boot || !boot.responses || !guest) {
        return null;
    }

    if ((config.method || "get").toLowerCase() !== "get" || config.params) {
        return null;
    }

    // No x-localization header means English to the API (the localization
    // middleware's default), so that is what an unset language compares as.
    if ((language || "en") !== (boot.locale || "en")) {
        return null;
    }

    const key = config.url;

    if (typeof key !== "string" || !Object.prototype.hasOwnProperty.call(boot.responses, key)) {
        return null;
    }

    const data = boot.responses[key];
    delete boot.responses[key];

    return data && typeof data === "object" ? data : null;
}

/** An axios adapter that answers with `data`, shaped like a real 200. */
export function bootAdapter(data) {
    return (config) => Promise.resolve({
        data,
        status: 200,
        statusText: "OK",
        headers: {},
        config,
        request: null,
    });
}
