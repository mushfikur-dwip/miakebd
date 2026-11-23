/**
 * Meta (Facebook) Pixel for the storefront.
 *
 * The base code is printed by master.blade.php, which also leaves the pixel id
 * on window.__BOOT_PIXEL__. Everything here is the part a single-page app has
 * to do for itself: the base code fires exactly one PageView, for the first
 * screen, and Meta never hears about any other page, product or purchase
 * unless the app says so.
 *
 * What this feeds:
 *   PageView        - every screen, so "visited the site" audiences are real
 *   ViewContent     - product pages: the event retargeting and catalogue ads
 *                     are built on
 *   AddToCart       - "added but did not buy" audiences
 *   AddToWishlist   - "saved it for later" audiences
 *   InitiateCheckout- "reached checkout but did not buy" audiences; fired on
 *                     the checkout (address) step, where most drop off
 *   AddPaymentInfo  - pressed Confirm on the payment step
 *   Purchase        - conversion, and the value ads optimise towards
 *   CompleteRegistration - server-side only (MetaConversionsService)
 *
 * Deliberately not sent from the browser:
 *   - product names and categories. Here they read "acne", "salicylic",
 *     "eczema", and Meta restricts pixels it judges to be sending health
 *     information. The catalogue feed supplies names, matched on content_ids.
 *   - the customer's details. Matching is done by the Conversions API on the
 *     server, hashed there; handing them to the pixel meant calling
 *     fbq('init') a second time, which Meta reports as a duplicate pixel.
 *
 * TikTok: every event above except PageView also goes to the TikTok Pixel
 * (master.blade.php), under the same name and event id, with the same
 * content ids. TikTok's pixel counts single-page-app screens by itself, so it
 * is never sent a PageView from here. The server mirror below feeds TikTok's
 * Events API too (TikTokEventsService), deduplicated on the same event id.
 *
 * Every entry point is guarded: with no pixel configured, or with fbevents.js
 * blocked (common), each call is a no-op. Tracking must never be able to break
 * a page.
 *
 * Nor slow one: the two events a shopper sets off by tapping a product -
 * AddToCart and AddToWishlist - are reported once the tap has been painted
 * (afterTap below), not inside it. The pixel scripts themselves are fetched
 * when the visitor is there (views/partials/pixel-start.blade.php); until
 * then `fbq` and `ttq` queue what is sent here.
 */

import axios from "axios";
import afterPaint from "./afterPaint";
import { beginCheckout } from "./checkoutVisit";

/** Purchases already reported, so a refreshed receipt is not counted twice. */
const PURCHASE_KEY = "pixel-purchased-orders";

/**
 * Checkout and basket events this tab reported, for identify(). The server
 * holds a guest's copies this long (App\Support\AnonymousEventHold::MINUTES)
 * and then sends them as they were, so older ones are not worth naming.
 */
const ANONYMOUS_KEY = "pixel-anonymous-events";
const HOLD_MS = 15 * 60 * 1000;

function config() {
    return (typeof window !== "undefined" && window.__BOOT_PIXEL__) || null;
}

function metaReady() {
    return typeof window !== "undefined" && typeof window.fbq === "function";
}

function tiktokReady() {
    return typeof window !== "undefined" && typeof window.ttq?.track === "function";
}

/**
 * Meta's parameters in TikTok's shape: `contents` items are
 * { content_id, content_type, quantity, price } there. Events that only
 * carry content_ids (a product page, a wishlist heart) become one item each.
 */
function tiktokParams(params) {
    const contents = params.contents
        ? params.contents.map((c) => ({ content_id: c.id, content_type: "product", quantity: c.quantity, price: c.item_price }))
        : (params.content_ids || []).map((id) => ({ content_id: id, content_type: "product", quantity: 1, price: params.value }));

    return {
        contents,
        content_type: "product",
        value: params.value,
        currency: params.currency,
    };
}

function currency() {
    return config()?.currency || "BDT";
}

/**
 * Which field a product is identified by - "id" or "sku".
 *
 * It must match the id column of the catalogue feed or catalogue ads retarget
 * the wrong item, so it is set once on the server (META_CONTENT_ID) and read
 * from there by the browser, the Conversions API and the feed alike.
 */
function contentIdField() {
    return config()?.content_id === "sku" ? "sku" : "id";
}

/** Ties a browser event to the server's copy of it, so Meta keeps only one. */
function newEventId() {
    try {
        if (window.crypto?.randomUUID) {
            return window.crypto.randomUUID();
        }
    } catch (e) {
        // falls through
    }

    return "e" + Date.now() + "-" + Math.random().toString(36).slice(2, 10);
}

/**
 * The id the server reported the landing product's ViewContent under
 * (window.__LANDING_EVENTS__, App\Support\LandingEvents) - once, and only for
 * that product. Every later product view is the browser's own event.
 */
function landingViewContentId(product) {
    const planned = typeof window !== "undefined" ? window.__LANDING_EVENTS__?.view_content : null;

    if (!planned || planned.used || !planned.id || String(planned.product_id) !== String(product?.id)) {
        return null;
    }

    planned.used = true;

    return String(planned.id);
}

function money(value) {
    const amount = Number(value);
    return Number.isFinite(amount) ? Number(amount.toFixed(2)) : 0;
}

/** `{ id, sku }` in, the catalogue id out - the SKU only when there is one. */
function contentId(product) {
    if (!product) {
        return null;
    }

    const preferred = contentIdField() === "sku" ? product.sku : product.id;
    const value = preferred !== undefined && preferred !== null && preferred !== "" ? preferred : product.id;

    return value === undefined || value === null ? null : String(value);
}

/**
 * Sends the same event to the shop's own server, which forwards it to Meta's
 * Conversions API and TikTok's Events API.
 *
 * This is the copy that survives an ad blocker or iOS: facebook.net and
 * tiktok.com may be unreachable, this site is not. Both copies carry the same
 * event_id, so each platform counts one. Prices are not sent - the server
 * reads them from the database - and a failure here is ignored, because
 * tracking must never surface an error to a customer.
 */
function mirrorToServer(event, eventId, body, sourceUrl = window.location.href) {
    if (!config()?.id && !tiktokReady()) {
        return;
    }

    try {
        return axios.post("frontend/track", { event, event_id: eventId, source_url: sourceUrl, ...body })
            .catch(() => {});
    } catch (e) {
        // ignore
    }
}

function priceSelection(line) {
    const selection = {};
    if (Number(line.variation_id) > 0) {
        selection.variation_id = Number(line.variation_id);
    }
    if (line.price_source && line.price_source !== "catalogue") {
        selection.price_source = line.price_source;
    }
    return selection;
}

function reportBasket(service, event, lines) {
    const basket = lines.filter((line) => line?.product_id);
    if (!basket.length) return;

    const eventId = newEventId();
    const contents = [];
    const serverLines = [];
    let resolveCatalogue = false;
    let quantity = 0;
    let value = 0;
    for (const line of basket) {
        const units = Number(line.quantity) || 1;
        const price = money(line.price);
        quantity += units;
        value += price * units;
        serverLines.push({ id: line.product_id, quantity: units, ...priceSelection(line) });

        if (contentIdField() === "sku" && Number(line.variation_id) > 0 && line.product_sku == null) {
            resolveCatalogue = true;
            continue;
        }
        const id = contentId({ id: line.product_id, sku: line.product_sku ?? line.sku });
        contents.push({ id, quantity: units, item_price: price });
    }

    const report = (items) => service.track(event, {
        content_ids: [...new Set(items.map((item) => item.id))],
        content_type: "product",
        contents: items,
        ...(event === "InitiateCheckout" ? { num_items: quantity } : {}),
        value: money(value),
        currency: currency(),
    }, eventId);

    const body = { contents: serverLines };
    if (resolveCatalogue) {
        // Older carts saved the selected variant SKU only. The same request
        // that mirrors this event can supply the public catalogue items.
        body.resolve_catalogue = true;
        Promise.resolve(mirrorToServer(event, eventId, body))
            .then((response) => report(response?.data?.contents ?? contents));
    } else {
        report(contents);
        mirrorToServer(event, eventId, body);
    }
    if (event === "InitiateCheckout") rememberForIdentify(eventId);
}

/** The remembered events still inside the server's hold, oldest first. */
function anonymousEvents(now) {
    try {
        const list = JSON.parse(window.sessionStorage.getItem(ANONYMOUS_KEY) || "[]");

        return Array.isArray(list)
            ? list.filter((e) => e && typeof e.id === "string" && now - Number(e.at) < HOLD_MS)
            : [];
    } catch (e) {
        return [];
    }
}

/**
 * Remembers a mirrored checkout or basket event, in case the visitor is a
 * guest about to fill in the guest form - see identify(). Kept whether or not
 * they are signed in: this file cannot tell, and the server ignores ids it is
 * not holding.
 */
function rememberForIdentify(eventId) {
    try {
        const now = Date.now();
        const list = anonymousEvents(now);

        list.push({ id: eventId, at: now });
        window.sessionStorage.setItem(ANONYMOUS_KEY, JSON.stringify(list.slice(-20)));
    } catch (e) {
        // No storage (private window): those events go out without the customer.
    }
}

/**
 * Reports a tap once the tap itself has shown on screen.
 *
 * fbq('track') and ttq.track() build and send their events as they are
 * called. Inside the tap on "Add to Cart" that was about 60 ms on a
 * phone-speed CPU before the basket could show its new count - a third of
 * what Google allows a tap altogether. One frame later costs the shopper
 * nothing and the platforms nothing: the event, its id and its server copy
 * are the same.
 *
 * A tab that draws no frame (put away that instant) reports after 300 ms
 * instead, and a browser with neither frames nor timers reports at once.
 * Only for taps that stay in the shop: something sent as the page leaves for
 * a payment gateway must go out there and then.
 */
function afterTap(report) {
    let reported = false;
    const once = () => {
        if (!reported) {
            reported = true;
            report();
        }
    };

    try {
        afterPaint(once);
        globalThis.setTimeout(once, 300);
    } catch (e) {
        once();
    }
}

export default {
    /**
     * `eventId` is what pairs this with the server's copy of the same event.
     * Meta keeps whichever arrives first and drops the other.
     */
    track(event, params = {}, eventId = null) {
        let accepted = false;
        if (metaReady()) {
            try {
                window.fbq("track", event, params, eventId ? { eventID: eventId } : undefined);
                accepted = true;
            } catch (e) {
                // ignore
            }
        }

        if (tiktokReady()) {
            try {
                window.ttq.track(event, tiktokParams(params), eventId ? { event_id: eventId } : undefined);
                accepted = true;
            } catch (e) {
                // ignore
            }
        }
        return accepted;
    },

    /** Meta only: TikTok's pixel sees the URL change and counts the screen itself. */
    pageView() {
        if (!metaReady()) {
            return;
        }

        try {
            window.fbq("track", "PageView");
        } catch (e) {
            // ignore
        }
    },

    /** The product page a visitor lands on from an ad. */
    viewContent(product) {
        const id = contentId(product);
        if (!id) {
            return;
        }

        // The page this visit landed on was reported by the server when it was
        // rendered; this copy takes that id so Meta and TikTok keep one, and
        // is not mirrored again.
        const landingId = landingViewContentId(product);
        const eventId = landingId || newEventId();

        this.track("ViewContent", {
            content_ids: [id],
            content_type: "product",
            value: money(product.flat_discounted_price ?? product.flat_price ?? product.price),
            currency: currency(),
        }, eventId);

        if (!landingId) {
            mirrorToServer("ViewContent", eventId, { product_id: product.id });
        }
    },

    addToCart(product, quantity = 1) {
        const id = contentId(product);
        if (!id) {
            return;
        }

        const price = money(product.flat_discounted_price ?? product.flat_price ?? product.price);
        const eventId = newEventId();
        const params = {
            content_ids: [id],
            content_type: "product",
            contents: [{ id, quantity, item_price: price }],
            value: money(price * quantity),
            currency: currency(),
        };
        // The page that was tapped: "Buy now" is on the checkout by the time
        // this is sent.
        const tappedOn = window.location.href;

        afterTap(() => {
            this.track("AddToCart", params, eventId);
            mirrorToServer("AddToCart", eventId, { product_id: product.id, quantity, ...priceSelection(product) }, tappedOn);
            rememberForIdentify(eventId);
        });
    },

    /** Hearted from a card or a product page - a "wants it later" audience. */
    addToWishlist(product) {
        const id = contentId(product);
        if (!id) {
            return;
        }

        const eventId = newEventId();
        const params = {
            content_ids: [id],
            content_type: "product",
            value: money(product.flat_discounted_price ?? product.flat_price ?? product.price),
            currency: currency(),
        };
        const tappedOn = window.location.href;

        afterTap(() => {
            this.track("AddToWishlist", params, eventId);
            mirrorToServer("AddToWishlist", eventId, { product_id: product.id }, tappedOn);
        });
    },

    /**
     * On the checkout page, once per basket per visit: going back and forth
     * between checkout and payment is one checkout, not several, and Meta
     * optimises on the count.
     */
    initiateCheckoutOnce(lines = []) {
        if (beginCheckout(lines)) {
            this.initiateCheckout(lines);
        }
    },

    /** The shopper pressed Confirm on the payment step. */
    addPaymentInfo(lines = []) {
        reportBasket(this, "AddPaymentInfo", lines);
    },

    /** Cart lines as the storefront cart stores them. */
    initiateCheckout(lines = []) {
        reportBasket(this, "InitiateCheckout", lines);
    },

    /**
     * The visitor has just said who they are: the guest form started their
     * session and saved their address, or they signed in.
     *
     * A guest's checkout opens - and InitiateCheckout fires - before the
     * guest form has asked for anything, so the server's copies of that event
     * and of AddToCart knew nobody, and Meta could match them to nobody. The
     * server holds them back for a few minutes; this names them, and the
     * server fills them in with the customer's details (hashed there) before
     * they go to Meta and TikTok - under the same event ids, so each event
     * still counts once. See App\Support\AnonymousEventHold.
     */
    identify() {
        const pending = anonymousEvents(Date.now());

        try {
            window.sessionStorage.removeItem(ANONYMOUS_KEY);
        } catch (e) {
            // ignore
        }

        if (pending.length === 0 || (!config()?.id && !tiktokReady())) {
            return;
        }

        try {
            axios.post("frontend/track/identify", { event_ids: [...new Set(pending.map((e) => e.id))].slice(-20) })
                .catch(() => {});
        } catch (e) {
            // ignore
        }
    },

    /**
     * Fires once per order, and only for a real sale: cash on delivery, or an
     * online payment that has gone through. An abandoned bKash payment is not
     * a conversion - the server holds its copy back on the same rule.
     *
     * The receipt is a normal page a customer can reload, bookmark or reach
     * again from their order list, and every reload would otherwise be counted
     * - and paid for - as another sale.
     */
    purchase(order) {
        const orderId = order?.id;
        if ((!metaReady() && !tiktokReady()) || !orderId || order.purchase_confirmed !== true) {
            return false;
        }

        let reported = [];
        try {
            const saved = JSON.parse(window.localStorage.getItem(PURCHASE_KEY) || "[]");
            reported = Array.isArray(saved) ? saved.map(String) : [];
        } catch (e) {
            reported = [];
        }

        if (reported.includes(String(orderId))) {
            return true;
        }

        const contents = (order.order_products || order.products || [])
            .map((line) => {
                const id = contentId(line.product_id ? { id: line.product_id, sku: line.product_sku } : null);
                return id ? { id, quantity: Number(line.quantity) || 1, item_price: money(line.price) } : null;
            })
            .filter(Boolean);

        // "order-{id}" on both sides: the server reports this same purchase
        // from OrderObserver, where no ad blocker can reach it, and Meta keeps
        // whichever copy arrives first. Never mirrored from here - a purchase
        // the browser could declare would be a forgeable conversion.
        const accepted = this.track("Purchase", {
            content_ids: [...new Set(contents.map((c) => c.id))],
            content_type: "product",
            contents,
            num_items: contents.reduce((sum, c) => sum + (Number(c.quantity) || 0), 0),
            // OrderDetailsResource calls the plain number total_amount_price;
            // the others are formatted strings with a currency symbol in them.
            value: money(order.total_amount_price ?? order.total),
            currency: currency(),
        }, "order-" + orderId);
        if (!accepted) return false;

        try {
            window.localStorage.setItem(PURCHASE_KEY, JSON.stringify([...reported, String(orderId)].slice(-50)));
        } catch (e) {
            // A private window cannot store this; a duplicate is better than a lost sale.
        }
        return true;
    },
};
