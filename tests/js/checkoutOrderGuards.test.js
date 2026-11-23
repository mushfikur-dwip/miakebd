import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse } from '@vue/compiler-sfc';
import forEach from 'lodash/forEach.js';
import { loadStoreModule, storeContext } from './helpers/loadStoreModule.js';

const { frontendCart } = await loadStoreModule(new URL('../../resources/js/store/modules/frontend/frontendCart.js', import.meta.url));

// The payment step is the last thing between a shopper and a real order, so
// the two ways it can go wrong both cost money: an order the server refuses as
// "prices have changed" that can never be retried, and an order placed twice
// because the browser restored this page from the back/forward cache.
const file = new URL('../../resources/js/components/frontend/checkout/payment/PaymentComponent.vue', import.meta.url);
const { descriptor } = parse(await fs.readFile(file, 'utf8'));
const alerts = [];
const script = { exports: {} };
vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs' })).code, {
    module: script, exports: script.exports,
    window: { location: { href: '' }, addEventListener() {}, removeEventListener() {} },
    require(name) {
        if (name === 'lodash/forEach') return forEach;
        if (name.endsWith('/alertService')) return { error: (m) => alerts.push(['error', m]), success: () => {}, warning: (m) => alerts.push(['warning', m]) };
        if (name.endsWith('/pixelService')) return { addPaymentInfo() {}, initiateCheckoutOnce() {} };
        if (name.endsWith('/phoneService')) return { display: () => '' };
        // Checkout-lead capture (Task 3) is exercised on its own in
        // checkoutLead.test.js; here it only needs to not throw.
        if (name.endsWith('/checkoutLead')) return { capture() {}, fromCart: () => ({ items: [], total: 0 }), reset() {}, anonOwner: () => 'anon:test' };
        if (name.endsWith('/env')) return { API_URL: 'https://suglow.test' };
        return {};
    },
});
const component = script.exports.default;

function payment(saves, existing) {
    alerts.length = 0;
    const dispatched = [];
    // The real cart module behind the component, so what one press leaves
    // behind is what the next press reads. Pass a cart in to stand for a NEW
    // document opened on the same persisted basket.
    const cart = existing || storeContext(frontendCart, { frontendSetting: { lists: {} }, frontendOrderArea: { lists: [] } });
    const ctx = {
        ...component.data(),
        ...component.methods,
        $t: (key) => key,
        $router: { push() {}, replace() {} },
        $store: {
            get getters() {
                return { 'frontendCart/checkoutSnapshot': frontendCart.getters.checkoutSnapshot(cart.state) };
            },
            dispatch(action, payload) {
                dispatched.push(action);
                if (action === 'frontendOrder/save') {
                    return saves.shift()();
                }
                if (action.startsWith('frontendCart/')) {
                    return cart.dispatch(action.slice('frontendCart/'.length), payload);
                }
                return Promise.resolve();
            },
        },
        // The computed properties confirmOrder reads, as a filled-in cart with
        // a saved delivery address and Cash on Delivery picked.
        deliverTo: { heading: 'Deliver to', name: 'Rumana', phone: '017', address: 'Dhaka' },
        orderType: 5,
        products: [{ product_id: 7, price: 1200, quantity: 1, subtotal: 1200 }],
        subtotal: 1200,
        discount: 0,
        totalTax: 0,
        shippingCharge: 60,
        total: 1260,
        totalBeforeWallet: 1260,
        remainingAmount: 1260,
        appliedWalletAmount: 0,
        paymentMethod: { id: 3, slug: 'cashondelivery' },
        getShippingAddress: { id: 11 },
        getBillingAddress: { id: 11 },
        getOutletAddress: {},
        cartCoupon: {},
        isGuest: false,
    };
    Object.defineProperty(ctx, 'placedOrderId', {
        get: () => frontendCart.getters.placedOrderId(cart.state),
    });
    return { ctx, dispatched, cart };
}

const refused = (message) => () => Promise.reject({ response: { status: 422, data: { message } } });
const placed = (id) => () => Promise.resolve({ data: { data: { id, payment_token: 'tok' } } });
// confirmOrder answers the shopper through its own callbacks, not a promise.
const confirm = async (ctx) => {
    ctx.confirmOrder();
    await new Promise(setImmediate);
};

test('an order refused because prices changed re-reads the cart once, not on every retry', async () => {
    const { ctx, dispatched } = payment([
        refused('message.order_price_changed'),
        refused('message.order_price_changed'),
    ]);

    await confirm(ctx);
    assert.equal(ctx.submitting, false, 'the button is released so the shopper can confirm again');
    assert.equal(dispatched.filter((action) => action === 'frontendCart/sync').length, 1);

    await confirm(ctx);
    assert.equal(dispatched.filter((action) => action === 'frontendCart/sync').length, 1, 'never loops');
    assert.deepEqual(alerts, [['error', 'message.order_price_changed'], ['error', 'message.order_price_changed']]);
});

test('an order refused for any other reason does not re-read the cart', async () => {
    const { ctx, dispatched } = payment([refused('Not enough stock')]);

    await confirm(ctx);

    assert.equal(dispatched.includes('frontendCart/sync'), false);
});

test('a payment step restored from the back/forward cache cannot place the order twice', async () => {
    const { ctx, dispatched, cart } = payment([placed(7), placed(8)]);

    await confirm(ctx);
    assert.equal(dispatched.filter((action) => action === 'frontendOrder/save').length, 1);
    assert.equal(cart.state.placedOrderId, 7, 'the cart remembers what it was sold as');

    // Back from the order page: Chrome hands the document back with its heap
    // intact, the cart still in it and the Confirm button alive.
    ctx.onPageShow({ persisted: true });
    assert.equal(ctx.submitting, true, 'the confirm button stays locked');

    await confirm(ctx);
    assert.equal(dispatched.filter((action) => action === 'frontendOrder/save').length, 1, 'no second order');
});

// The lock must never outlive the basket it belongs to: a shopper who walked
// away from an online gateway (order created, never paid) has to be able to
// buy again from the same browser.
test('starting a new basket releases the payment step again', async () => {
    const { ctx, cart } = payment([placed(7)]);
    await confirm(ctx);
    assert.equal(ctx.placedOrderId, 7);

    await cart.dispatch('lists', {
        name: 'Night cream', slug: 'night-cream', product_id: 7, variation_id: 0,
        price: 1200, quantity: 1, stock: 5, maximum_purchase_quantity: 5, taxes: [], shipping: {},
    });

    assert.equal(ctx.placedOrderId, null);
});

// bKash is abandoned often: the order row exists, nothing was paid, and the
// cart is still there because only the success page clears it. The lock belongs
// to the document that placed that order - a later visit to the payment step
// must be able to place a new one, or the shop loses every one of those sales.
test('a later visit can still place an order after an abandoned gateway', async () => {
    const first = payment([placed(7)]);
    await confirm(first.ctx);
    assert.equal(first.cart.state.placedOrderId, 7);

    // A new document on the same persisted cart: the component is new, the
    // cart (and its placedOrderId) was restored from localStorage.
    const second = payment([placed(8)], first.cart);
    await confirm(second.ctx);

    assert.equal(second.dispatched.filter((action) => action === 'frontendOrder/save').length, 1,
        'the shopper can still buy');
    assert.equal(second.cart.state.placedOrderId, 8);
});

// Same document, nothing placed from it: a restore must not bounce the shopper
// to the order they abandoned days ago.
test('a restored payment step that placed nothing is not sent to an old order', async () => {
    const first = payment([placed(7)]);
    await confirm(first.ctx);

    const second = payment([placed(8)], first.cart);
    let replaced = null;
    second.ctx.$router = { push() {}, replace: (to) => { replaced = to; } };
    second.ctx.onPageShow({ persisted: true });

    assert.equal(replaced, null);
    assert.equal(second.ctx.submitting, false, 'the button is usable');
});

test('clearing the cart after a finished order releases the payment step', async () => {
    const { ctx, cart } = payment([placed(7)]);
    await confirm(ctx);

    await cart.dispatch('resetCart');

    assert.equal(ctx.placedOrderId, null);
});
