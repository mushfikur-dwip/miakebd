import forEach from "lodash/forEach";
import axios from "axios";
import orderTypeEnum from "../../../enums/modules/orderTypeEnum";
import shippingMethodEnum from "../../../enums/modules/shippingMethodEnum";
import ShippingTypeEnum from "../../../enums/modules/shippingTypeEnum";
import AskEnum from "../../../enums/modules/askEnum";
import alertService from "../../../services/alertService";
import { areaCost } from "../../../services/deliveryArea";
import { rememberPlacedOrder } from "../../../services/checkoutVisit";
import { persistedCart } from "../../persistedCart";
import i18n from "../../../i18n";

/**
 * Price source of a cart line that came from the normal catalogue. Campaign
 * lines carry "campaign:<id>" instead, so the same product bought from a
 * campaign page and from the listing stays two lines at two prices.
 */
const CATALOGUE_SOURCE = "catalogue";

/**
 * How many lines one re-pricing pass may look up. A real cart is a handful of
 * lines; the cap stops a junk localStorage cart from firing dozens of requests
 * at the checkout steps.
 */
const SYNC_LINE_LIMIT = 20;

/**
 * A whole quantity between 1 and what the line may hold: its stock and its
 * product's purchase limit. Typed quantities arrive as strings - "0", "" or
 * "2.5" used to go into the cart as they were, leaving a line the server
 * refuses. A limit of 0 means none.
 */
function clampQuantity(line, value) {
    let quantity = parseInt(value, 10);
    if (!Number.isFinite(quantity) || quantity < 1) {
        quantity = 1;
    }
    if (Number(line.stock) > 0 && quantity > Number(line.stock)) {
        quantity = Number(line.stock);
    }
    if (Number(line.maximum_purchase_quantity) > 0 && quantity > Number(line.maximum_purchase_quantity)) {
        quantity = Number(line.maximum_purchase_quantity);
    }
    return quantity;
}

function clearWallet(context) {
    if (context.state.walletDiscount > 0) {
        context.commit('walletDiscount', 0);
        context.commit('appliedWalletAmount', 0);
        context.commit('subtotal');
        alertService.warning(i18n.global.t('message.wallet_removed_cart_changed'));
    }
}

// Only the newest coupon re-quote may land; an older one answering late would
// otherwise put back a discount for a cart that has since changed.
let couponQuote = 0;

// Keep the order response bound to the basket actually submitted, even if a
// shopper changes it in another tab while the request is on the wire.
function checkoutSnapshot(cart) {
    const lines = Array.isArray(cart.lists) ? cart.lists : [];
    return JSON.stringify([
        cart.placedOrderId, lines.map((line) => [line.product_id, line.variation_id, line.price_source, line.quantity, line.price]),
        cart.coupon?.id, cart.appliedWalletAmount, cart.orderType, cart.shippingAddress?.id,
        cart.billingAddress?.id, cart.outletAddress?.id, cart.paymentMethod?.id,
    ]);
}

export const frontendCart = {
    namespaced: true,
    state: {
        lists: [],
        subtotal: 0,
        total: 0,
        coupon: {},
        discount: 0,
        walletBalance: 0,
        walletDiscount: 0,
        appliedWalletAmount: 0,
        orderType: null,
        shippingAddress: {},
        billingAddress: {},
        outletAddress: {},
        paymentMethod: {},
        totalTax: 0,
        shippingCharge: 0,
        isList: false,
        // The order this cart was last turned into. Persisted with the cart,
        // so a payment step the browser restores from the back/forward cache
        // cannot place the same basket twice. Cleared the moment the cart is
        // reset or something new is added, or a shopper who abandoned an
        // online gateway could never order from this browser again.
        placedOrderId: null,
    },
    getters: {
        checkoutSnapshot,
        lists: function (state) {
            return state.lists;
        },
        subtotal: function (state) {
            return state.subtotal;
        },
        coupon: function (state) {
            return state.coupon;
        },
        discount: function (state) {
            return state.discount;
        },
        walletBalance: function (state) {
            return state.walletBalance;
        },
        walletDiscount: function (state) {
            return state.walletDiscount;
        },
        appliedWalletAmount: function (state) {
            return state.appliedWalletAmount;
        },
        total: function (state) {
            return state.total;
        },
        orderType: function (state) {
            return state.orderType;
        },
        shippingAddress: function (state) {
            return state.shippingAddress;
        },
        billingAddress: function (state) {
            return state.billingAddress;
        },
        outletAddress: function (state) {
            return state.outletAddress;
        },
        paymentMethod: function (state) {
            return state.paymentMethod;
        },
        totalTax: function (state) {
            return state.totalTax;
        },
        shippingCharge: function (state) {
            return state.shippingCharge;
        },
        isList: function (state) {
            return state.isList;
        },
        // Persisted to localStorage, so anything that is not a plain id is
        // treated as "no order placed".
        placedOrderId: function (state) {
            const id = parseInt(state.placedOrderId, 10);

            return Number.isFinite(id) && id > 0 ? id : null;
        }
    },
    actions: {
        listChecker: function (context) {
            const status = context.state.lists.length > 0;
            context.commit('isList', status);
            return Promise.resolve({ status });
        },
        lists: function (context, payload) {
            return new Promise((resolve, reject) => {
                let changed = false;
                if (payload && Object.keys(payload).length > 0) {
                    let isNew = false;
                    let productMatch = false;
                    // A quantity typed on the product page arrives as text, and
                    // `1 + "2"` merged into an existing line as "12".
                    payload = { ...payload, quantity: Math.max(1, parseInt(payload.quantity, 10) || 1) };
                    if (payload.stock !== null && payload.stock !== undefined && Number(payload.stock) <= 0) {
                        reject({ message: "stockOut", status: false });
                        return;
                    }
                    if (context.state.lists.length === 0) {
                        isNew = true;
                    } else {
                        const payloadSource = payload.price_source || CATALOGUE_SOURCE;

                        forEach(context.state.lists, (list, listKey) => {
                            // Keyed by price_source as well as product and
                            // variation. The same product added from a campaign
                            // page and from the normal listing is two lines at
                            // two prices — that is intended. Merging on product
                            // alone would collapse them into one line and keep
                            // whichever price happened to land first, silently
                            // charging the wrong amount.
                            //
                            // Falls back to CATALOGUE_SOURCE on both sides: the
                            // cart is persisted to localStorage, so lines saved
                            // before campaigns existed carry no price_source
                            // and must still merge with a normal add.
                            const listSource = list.price_source || CATALOGUE_SOURCE;

                            if (
                                list.product_id === payload.product_id
                                && list.variation_id === payload.variation_id
                                && listSource === payloadSource
                            ) {
                                productMatch = true;
                                const quantity = payload.quantity + Math.max(1, parseInt(list.quantity, 10) || 1);
                                if (Number(list.stock) > 0 && quantity > Number(list.stock)) {
                                    reject({ message: "stockOut", status: false });
                                } else if (Number(list.maximum_purchase_quantity) > 0 && quantity > Number(list.maximum_purchase_quantity)) {
                                    reject({ message: "maximum_quantity", status: false });
                                } else {
                                    context.state.lists[listKey].quantity = quantity;
                                    if (payload.product_sku !== undefined) {
                                        context.state.lists[listKey].product_sku = payload.product_sku;
                                    }
                                    changed = true;
                                }
                            }
                        });

                        if (!productMatch) {
                            isNew = true;
                        }
                        productMatch = false;
                    }

                    if (isNew) {
                        context.state.lists.push({
                            name: payload.name,
                            // The product this line came from: what re-prices
                            // the line later (`sync`) and what the cart rows
                            // link back to. Lines saved before it existed
                            // carry none and keep working without it.
                            slug: payload.slug || null,
                            product_id: payload.product_id,
                            image: payload.image,
                            variation_names: payload.variation_names,
                            variation_id: payload.variation_id,
                            sku: payload.sku,
                            product_sku: payload.product_sku,
                            stock: payload.stock,
                            taxes: payload.taxes,
                            shipping: payload.shipping,
                            quantity: clampQuantity(payload, payload.quantity),
                            discount: payload.discount,
                            price: payload.price,
                            old_price: payload.old_price,
                            total_tax: 0,
                            subtotal: 0,
                            total: 0,
                            total_price: payload.total_price,
                            maximum_purchase_quantity: payload.maximum_purchase_quantity,
                            price_source: payload.price_source || CATALOGUE_SOURCE,
                            campaign_id: payload.campaign_id || null
                        });
                        isNew = false;
                        changed = true;
                    }
                }
                context.commit("taxCalculation");
                context.commit("shippingCharge", {
                    setting: context.rootState.frontendSetting.lists,
                    area: context.rootState.frontendOrderArea.lists
                });
                context.commit("subtotal");
                context.dispatch('listChecker').then().catch();
                if (changed) {
                    // A new basket - the last order must not go on holding the
                    // payment step locked.
                    context.dispatch('linesChanged').then().catch();
                }
                resolve({ data: context.state.lists, status: true });
            });
        },
        quantity: function (context, payload) {
            const line = context.state.lists[payload.id];
            const before = line ? line.quantity : null;
            context.commit("quantity", payload);
            context.commit("taxCalculation");
            context.commit("shippingCharge", {
                setting: context.rootState.frontendSetting.lists,
                area: context.rootState.frontendOrderArea.lists
            });
            context.commit("subtotal");
            // A click that hits a limit changes nothing, and must not cost the
            // customer their wallet payment.
            if (line && line.quantity !== before) {
                context.dispatch('linesChanged').then().catch();
            }
        },
        remove: function (context, payload) {
            context.commit("remove", payload);
            context.commit("taxCalculation");
            context.commit("shippingCharge", {
                setting: context.rootState.frontendSetting.lists,
                area: context.rootState.frontendOrderArea.lists
            });
            context.commit("subtotal");
            context.dispatch('listChecker').then().catch();
            context.dispatch('linesChanged').then().catch();
        },
        /**
         * After any change to the lines, the money taken off them has to be
         * worked out again, or checkout sends a total the server refuses as
         * "price changed" and the customer cannot order.
         *
         * A wallet payment must cover the whole total exactly, so it is
         * dropped and the customer told to apply it again. A coupon is quoted
         * afresh for the new subtotal - a percentage coupon is worth a
         * different amount now - and dropped, with the reason, if it no
         * longer applies (e.g. the cart fell under its minimum order).
         */
        linesChanged: function (context) {
            if (context.state.placedOrderId) context.commit('placedOrderId', null);
            clearWallet(context);
            if (context.state.lists.length === 0) {
                context.commit('coupon', {});
                context.commit('subtotal');
                return Promise.resolve();
            }
            if (Object.keys(context.state.coupon).length > 0) {
                return context.dispatch('requoteCoupon');
            }
            return Promise.resolve();
        },
        requoteCoupon: function (context) {
            const code = context.state.coupon && context.state.coupon.code;
            if (!code) {
                return Promise.resolve();
            }
            const ticket = ++couponQuote;

            return context.dispatch('frontendCoupon/checking', {
                total: context.state.subtotal,
                code: code
            }, { root: true }).then((res) => {
                if (ticket !== couponQuote || Object.keys(context.state.coupon).length === 0) {
                    return;
                }
                if (Number(context.state.discount) !== Number(res.data.data.convert_discount)) {
                    clearWallet(context);
                }
                context.commit("coupon", res.data.data);
                context.commit("subtotal");
            }).catch((err) => {
                if (ticket !== couponQuote) {
                    return;
                }
                clearWallet(context);
                context.commit("coupon", {});
                context.commit("subtotal");
                const reason = err && err.response && err.response.data && err.response.data.message;
                alertService.warning(i18n.global.t('message.coupon_remove') + (reason ? ": " + reason : ""));
            });
        },
        coupon: function (context, payload) {
            clearWallet(context);
            context.commit("coupon", payload);
            context.commit("subtotal");
        },
        // Carts are persisted, so one saved before a pricing change keeps its
        // old totals until something is edited. Re-derives tax and totals from
        // the lines. Shipping is left alone: it needs the order-area list,
        // which the payment step does not load.
        recalculate: function (context) {
            context.commit("taxCalculation");
            context.commit("subtotal");
        },
        /**
         * Re-reads the cart's lines from the catalogue, so a cart that sat in
         * localStorage through a price, stock or purchase-limit change can
         * still be checked out. Without it the server (OrderPriceGuard) kept
         * refusing the order as "prices have changed" on every retry and the
         * only escape was to guess that the line had to be removed and added
         * again. The server stays the authority; this only brings the
         * browser's copy back in line with it.
         *
         * Deliberately narrow - it must never raise what a shopper is charged
         * behind their back:
         * - campaign lines are left alone (the catalogue price is higher than
         *   the campaign price they were offered),
         * - so are variation lines: this endpoint answers the product's own
         *   price, not the chosen shade's,
         * - so are lines saved by an older build, which carry no slug,
         * - a failed lookup changes nothing.
         * A line that can no longer be bought is marked, never dropped, and
         * every change is announced.
         */
        sync: function (context) {
            const targets = [];
            forEach(context.state.lists, (line) => {
                if (targets.length >= SYNC_LINE_LIMIT || !line || !line.slug) {
                    return;
                }
                if ((line.price_source || CATALOGUE_SOURCE) !== CATALOGUE_SOURCE) {
                    return;
                }
                if (Number(line.variation_id) > 0) {
                    return;
                }
                targets.push(line);
            });

            if (targets.length === 0) {
                return Promise.resolve({ changed: false });
            }

            return Promise.all(targets.map((line) => axios
                .get(`frontend/product/show/${line.slug}`)
                .then((res) => ({ line, fresh: res && res.data ? res.data.data : null }))
                .catch((err) => ({
                    line,
                    fresh: null,
                    // A removed product: the shopper has to be told, a dropped
                    // connection must change nothing.
                    gone: !!(err && err.response && err.response.status === 404)
                }))
            )).then((answers) => {
                let repriced = false;
                let blocked = false;

                forEach(answers, (answer) => {
                    const line = answer.line;
                    // The cart can be edited while the lookups are in flight.
                    if (context.state.lists.indexOf(line) === -1) {
                        return;
                    }
                    if (!answer.fresh) {
                        if (answer.gone) {
                            line.unavailable = true;
                            blocked = true;
                        }
                        return;
                    }

                    const fresh = answer.fresh;
                    const price = Number(fresh.price);
                    if (Number.isFinite(price) && price !== Number(line.price)) {
                        line.price = price;
                        line.old_price = fresh.old_price;
                        line.discount = fresh.discount || 0;
                        repriced = true;
                    } else if (fresh.old_price !== undefined && fresh.old_price !== line.old_price) {
                        line.old_price = fresh.old_price;
                    }

                    if (fresh.stock !== undefined) {
                        line.stock = fresh.stock === null ? null : Number(fresh.stock);
                    }
                    if (fresh.maximum_purchase_quantity !== undefined) {
                        line.maximum_purchase_quantity = fresh.maximum_purchase_quantity;
                    }

                    const quantity = clampQuantity(line, line.quantity);
                    if (quantity !== Number(line.quantity)) {
                        line.quantity = quantity;
                        repriced = true;
                    }

                    if (line.stock !== null && line.stock !== undefined && Number(line.stock) <= 0) {
                        line.unavailable = true;
                        blocked = true;
                    } else if (line.unavailable) {
                        line.unavailable = false;
                    }
                });

                context.commit("taxCalculation");
                context.commit("shippingCharge", {
                    setting: context.rootState.frontendSetting.lists,
                    area: context.rootState.frontendOrderArea.lists
                });
                context.commit("subtotal");

                if (repriced) {
                    alertService.warning(i18n.global.t('message.cart_updated_from_shop'));
                }
                if (blocked) {
                    alertService.warning(i18n.global.t('message.cart_line_unavailable'));
                }

                // The coupon is worth a different amount on the new subtotal
                // and a wallet payment no longer covers the total exactly.
                if (repriced) {
                    return context.dispatch('linesChanged').then(() => ({ changed: true }));
                }

                return { changed: blocked };
            });
        },
        destroyCoupon: function (context) {
            clearWallet(context);
            context.commit('coupon', {});
            context.commit("subtotal");
        },
        fetchWalletBalance: function (context) {
            return new Promise((resolve, reject) => {
                axios.get('/frontend/wallet/balance').then((res) => {
                    // More defensive response handling
                    const balance = res.data && res.data.data && res.data.data.balance ? parseFloat(res.data.data.balance) : 0;
                    context.commit('walletBalance', balance);
                    resolve(res);
                }).catch((err) => {
                    // Set balance to 0 on error
                    context.commit('walletBalance', 0);
                    reject(err);
                });
            });
        },
        applyWalletDiscount: function (context, amount) {
            return new Promise((resolve, reject) => {
                const appliedAmount = parseFloat(amount);
                context.commit('walletDiscount', appliedAmount);
                context.commit('appliedWalletAmount', appliedAmount);
                context.commit("subtotal");
                resolve();
            });
        },
        removeWalletDiscount: function (context) {
            context.commit('walletDiscount', 0);
            context.commit('appliedWalletAmount', 0);
            context.commit("subtotal");
        },
        initOrderType: function (context, payload) {
            context.commit('orderTypeInit', payload);
            context.commit("shippingCharge", {
                setting: context.rootState.frontendSetting.lists,
                area: context.rootState.frontendOrderArea.lists
            });
            context.commit("subtotal");
        },
        updateOrderType: function (context, payload) {
            const before = context.state.total;
            context.commit('updateOrderType', payload);
            context.commit("shippingCharge", {
                setting: context.rootState.frontendSetting.lists,
                area: context.rootState.frontendOrderArea.lists
            });
            context.commit("subtotal");
            if (context.state.total !== before) {
                clearWallet(context);
            }
        },
        shippingAddress: function (context, payload) {
            const before = context.state.total;
            context.commit('shippingAddress', payload);
            context.commit("shippingCharge", {
                setting: context.rootState.frontendSetting.lists,
                area: context.rootState.frontendOrderArea.lists
            });
            context.commit("subtotal");
            if (context.state.total !== before) {
                clearWallet(context);
            }
        },
        billingAddress: function (context, payload) {
            context.commit('billingAddress', payload);
            context.commit("subtotal");
        },
        outletAddress: function (context, payload) {
            context.commit('outletAddress', payload);
            context.commit("subtotal");
        },
        paymentMethod: function (context, payload) {
            context.commit('paymentMethod', payload);
        },
        placedOrderId: function (context, payload) {
            const id = payload?.id ?? payload;
            if (id) rememberPlacedOrder(id);
            if (payload?.snapshot !== undefined) {
                const saved = persistedCart();
                if (saved && checkoutSnapshot(saved) !== payload.snapshot) {
                    context.commit('restoreCart', saved);
                    return;
                }
                if (checkoutSnapshot(context.state) !== payload.snapshot) return;
                // Only the submitted basket spent this coupon.
                context.dispatch('destroyCoupon');
            }
            context.commit('placedOrderId', id);
        },
        resetPlacedCart: function (context, orderId) {
            if (String(context.state.placedOrderId) !== String(orderId)) return;
            const saved = persistedCart();
            if (saved && String(saved.placedOrderId) !== String(orderId)) {
                // Another tab edited or checked out the basket while this receipt loaded.
                context.commit('restoreCart', saved);
                return;
            }
            context.commit('resetCart');
        },
        resetCart: function (context) {
            context.commit('resetCart');
        },
    },
    mutations: {
        subtotal: function (state) {
            state.total = 0;
            if (state.lists.length > 0) {
                let subtotal = 0;
                let total = 0;
                forEach(state.lists, (list, listKey) => {
                    state.lists[listKey].subtotal = state.lists[listKey].price * state.lists[listKey].quantity;
                    state.lists[listKey].total_price = state.lists[listKey].subtotal;
                    // `discount` is NOT subtracted: `price` is already the offer
                    // price, so taking it off again discounted offer items twice
                    // (and by a raw percentage when added from a listing). The
                    // server computes the same total and refuses any other.
                    state.lists[listKey].total = (state.lists[listKey].price * state.lists[listKey].quantity) + state.lists[listKey].total_tax;
                    subtotal += state.lists[listKey].subtotal;
                    total += state.lists[listKey].total;
                });
                state.subtotal = subtotal;
                state.total = total;
            } else {
                state.subtotal = 0;
                state.total = 0;
                return;
            }

            if (state.shippingCharge > 0) {
                state.total += state.shippingCharge;
            }

            if (Object.keys(state.coupon).length > 0) {
                state.total -= state.coupon.convert_discount;
            }

            if (state.walletDiscount > 0) {
                state.total -= state.walletDiscount;
            }
        },
        quantity: function (state, payload) {
            const line = state.lists[payload.id];
            if (!line) {
                return;
            }

            let quantity = payload.status;
            if (payload.status === "increment") {
                quantity = Number(line.quantity) + 1;
            } else if (payload.status === "decrement") {
                quantity = line.quantity - 1;
            }

            line.quantity = clampQuantity(line, quantity);
            line.total_price = line.price * line.quantity;
        },
        remove: function (state, payload) {
            state.lists.splice(payload.id, 1);
        },
        coupon: function (state, payload) {
            // Applying/removing a coupon invalidates any earlier async quote.
            ++couponQuote;
            state.coupon = payload;
            if (Object.keys(payload).length > 0) {
                state.discount = payload.convert_discount;
            } else {
                state.discount = 0;
            }
        },
        walletBalance: function (state, payload) {
            state.walletBalance = payload;
        },
        appliedWalletAmount: function (state, payload) {
            state.appliedWalletAmount = payload;
        },
        walletDiscount: function (state, payload) {
            state.walletDiscount = payload;
        },
        orderTypeInit: function (state, payload) {
            if (state.orderType === null) {
                state.orderType = payload.order_type;
            }
        },
        updateOrderType: function (state, payload) {
            if (orderTypeEnum.DELIVERY === payload || orderTypeEnum.PICK_UP === payload) {
                state.orderType = payload;
            } else {
                state.orderType = null;
            }
        },
        shippingAddress: function (state, payload) {
            state.shippingAddress = payload;
        },
        billingAddress: function (state, payload) {
            state.billingAddress = payload;
        },
        outletAddress: function (state, payload) {
            state.outletAddress = payload;
        },
        paymentMethod: function (state, payload) {
            state.paymentMethod = payload;
        },
        taxCalculation: function (state) {
            let stateTotalTax = 0;
            forEach(state.lists, (list, listKey) => {
                state.lists[listKey].total_tax = 0;
                if (Array.isArray(list.taxes) && list.taxes.length > 0) {
                    let taxes = [];
                    let total_tax = 0;
                    forEach(list.taxes, (tax, taxKey) => {
                        if (tax.tax_rate > 0) {
                            let taxPercentagePrice = ((list.price / 100) * parseFloat(tax.tax_rate));
                            total_tax += taxPercentagePrice;
                            taxes.push({
                                id: tax.id,
                                name: tax.name,
                                code: tax.code,
                                tax_rate: parseFloat(tax.tax_rate),
                                tax_amount: parseFloat(taxPercentagePrice)
                            })
                        }
                    });
                    state.lists[listKey].taxes = taxes;
                    state.lists[listKey].total_tax = (total_tax * state.lists[listKey].quantity);
                }
                stateTotalTax += state.lists[listKey].total_tax;
            });
            state.totalTax = stateTotalTax;
        },
        shippingCharge: function (state, payload) {
            state.shippingCharge = 0;
            if (state.lists.length > 0 && state.orderType === orderTypeEnum.DELIVERY) {
                if (payload.setting.shipping_setup_method === shippingMethodEnum.FLAT_RATE_WISE) {
                    state.shippingCharge = parseFloat(payload.setting.shipping_setup_flat_rate_wise_cost);
                } else if (payload.setting.shipping_setup_method === shippingMethodEnum.PRODUCT_WISE) {
                    let totalShippingCost = 0;
                    forEach(state.lists, (list, listKey) => {
                        if (list.shipping?.shipping_type === ShippingTypeEnum.FLAT_RATE) {
                            if (list.shipping.is_product_quantity_multiply === AskEnum.YES) {
                                totalShippingCost += (parseFloat(list.shipping.shipping_cost) * list.quantity);
                            } else {
                                totalShippingCost += (parseFloat(list.shipping.shipping_cost));
                            }
                        }
                    });
                    state.shippingCharge = totalShippingCost;
                } else if (payload.setting.shipping_setup_method === shippingMethodEnum.AREA_WISE) {
                    state.shippingCharge = parseFloat(payload.setting.shipping_setup_area_wise_default_cost) || 0;
                    if (Object.keys(state.shippingAddress).length > 0) {
                        // Thana first, then district, then the default - the
                        // server prices the order by the same rule.
                        state.shippingCharge = areaCost(payload.area, state.shippingAddress, parseFloat(payload.setting.shipping_setup_area_wise_default_cost));
                    }
                }
            } else {
                state.shippingCharge = 0;
            }
        },
        isList: function (state, payload) {
            state.isList = payload;
        },
        placedOrderId: function (state, payload) {
            state.placedOrderId = payload || null;
        },
        restoreCart: function (state, cart) {
            ++couponQuote;
            Object.assign(state, cart);
        },
        resetCart: function (state) {
            ++couponQuote;
            state.placedOrderId = null;
            state.isList = false;
            state.appliedWalletAmount = 0;
            state.lists = [];
            state.subtotal = 0;
            state.total = 0;
            state.coupon = {};
            state.discount = 0;
            state.walletDiscount = 0;
            state.shippingAddress = {};
            state.billingAddress = {};
            state.outletAddress = {};
            state.paymentMethod = {};
            state.totalTax = 0;
            state.shippingCharge = 0;
        }
    },
};
