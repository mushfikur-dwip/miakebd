import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse } from '@vue/compiler-sfc';
import { createStore } from 'vuex';
import { createMemoryHistory, createRouter } from 'vue-router';
import createPersistedState from 'vuex-persistedstate';
import { loadStoreModule } from './helpers/loadStoreModule.js';

const source = (path) => new URL('../../resources/js/' + path, import.meta.url);
const receipt = parse(await fs.readFile(source('components/frontend/account/orderDetails/OrderDetailsComponent.vue'), 'utf8'));
const componentCode = (await transform(receipt.descriptor.script.content, { format: 'cjs' })).code;
const navigation = await fs.readFile(source('router/index.js'), 'utf8');
const afterEach = navigation.slice(navigation.indexOf('router.afterEach('), navigation.indexOf('export default router;'));
const line = { product_id: 9, variation_id: 0, price: 90, quantity: 1, taxes: [], shipping: {} };
const order = (id, confirmed = true) => ({ id, purchase_confirmed: confirmed, total_amount_price: 90, order_products: [line] });
const settle = () => new Promise(setImmediate);

function storage() {
    const entries = new Map();
    return {
        getItem: (key) => entries.get(key) ?? null,
        setItem: (key, value) => entries.set(key, String(value)),
        removeItem: (key) => entries.delete(key),
    };
}

async function tab(localStorage = storage(), sessionStorage = storage()) {
    const events = [];
    const window = {
        localStorage, sessionStorage, fbq: (...args) => events.push(args),
        __BOOT_PIXEL__: { id: '1234567890123456' }, location: { href: 'https://shop.test/checkout' },
    };
    const load = (file) => loadStoreModule(source(file), { axios: { post: () => Promise.resolve() } }, { window });
    const [{ frontendCart }, { default: pixel }, visit, { subscribeWithCurrentCart }] = await Promise.all([
        load('store/modules/frontend/frontendCart.js'), load('services/pixelService.js'),
        load('services/checkoutVisit.js'), load('store/persistedCart.js'),
    ]);
    const store = createStore({
        modules: { frontendCart, frontendOrder: { namespaced: true, mutations: { show() {} } } },
        mutations: { profile() {} },
        plugins: [createPersistedState({ storage: localStorage, paths: ['frontendCart'], subscriber: subscribeWithCurrentCart })],
    });
    const bridge = { isShown: () => true, release() {} };
    const componentModule = { exports: {} };
    vm.runInNewContext(componentCode, {
        module: componentModule, exports: componentModule.exports, setTimeout, clearTimeout, requestAnimationFrame: (fn) => fn(),
        require: (name) => name.endsWith('/checkoutVisit') ? visit : name.endsWith('/pixelService') ? pixel
            : name.endsWith('/orderBridge') ? bridge : {},
    });
    const component = componentModule.exports.default;
    async function open(url, getOrder) {
        const router = createRouter({
            history: createMemoryHistory(),
            routes: [{ path: '/account/order-details/:id', name: 'frontend.account.orderDetails', component: {} }],
        });
        vm.runInNewContext(afterEach, { router, pixelService: pixel, orderBridge: bridge });
        await router.push(url);
        const ctx = {
            loading: {}, get $route() { return router.currentRoute.value; }, $router: router, $nextTick: (fn) => fn(),
            $store: { getters: store.getters, dispatch: (action, arg) => action === 'frontendOrder/show'
                ? getOrder().then((data) => { store.commit('frontendOrder/show'); return { data: { data } }; })
                : store.dispatch(action, arg) },
        };
        ctx.showSuccess = component.methods.showSuccess.bind(ctx);
        component.mounted.call(ctx);
        await settle();
        return ctx;
    }
    return { window, store, pixel, events, open };
}

test('after a failed receipt GET a refresh reports the confirmed order once and keeps other query parameters', async () => {
    const first = await tab();
    await first.store.dispatch('frontendCart/placedOrderId', 17);
    const url = '/account/order-details/17?status=success&lang=bn#items';
    const failed = await first.open(url, () => Promise.reject(Error('temporary failure')));
    assert.equal(failed.$route.fullPath, url);
    assert.equal(first.store.state.frontendCart.placedOrderId, 17);
    assert.equal(failed.justOrdered, undefined);
    const refreshed = await tab(first.window.localStorage, first.window.sessionStorage);
    const complete = await refreshed.open(url, async () => order(17));
    assert.equal(complete.justOrdered, true);
    assert.equal(complete.successReady, true);
    assert.equal(complete.$route.fullPath, '/account/order-details/17?lang=bn#items');
    await refreshed.open(complete.$route.fullPath, async () => order(17));
    assert.deepEqual(refreshed.events.map((event) => event[1]), ['Purchase']);
    assert.equal(refreshed.store.state.frontendCart.placedOrderId, null);
});

test('a late receipt and unrelated store writes preserve a cart edited in another tab', async () => {
    const receiptTab = await tab();
    await receiptTab.store.dispatch('frontendCart/placedOrderId', 17);
    let finish;
    const pending = new Promise((resolve) => { finish = resolve; });
    await receiptTab.open('/account/order-details/17?status=success', () => pending);
    const shoppingTab = await tab(receiptTab.window.localStorage);
    shoppingTab.store.commit('frontendCart/placedOrderId', null);
    shoppingTab.store.state.frontendCart.lists.push({ ...line, quantity: 3 });
    shoppingTab.store.commit('frontendCart/subtotal');
    receiptTab.store.commit('profile');
    finish(order(17));
    await settle();
    assert.equal(receiptTab.events.filter((event) => event[1] === 'Purchase').length, 1);
    assert.equal(receiptTab.store.state.frontendCart.lists[0].quantity, 3);
    assert.equal(JSON.parse(receiptTab.window.localStorage.getItem('vuex')).frontendCart.lists[0].quantity, 3);
});

test('a history link never claims a sale and an unconfirmed order keeps its basket for a later receipt', async () => {
    const page = await tab();
    await page.open('/account/order-details/68?status=success', async () => order(68));
    assert.equal(page.events.length, 0);
    await page.store.dispatch('frontendCart/placedOrderId', 69);
    const unpaid = await page.open('/account/order-details/69?status=success', async () => order(69, false));
    assert.equal(unpaid.justOrdered, undefined);
    assert.equal(page.store.state.frontendCart.placedOrderId, 69);
    assert.equal(page.events.length, 0);
    // The payment page restored by Back can return to the order without its query.
    await page.open('/account/order-details/69', async () => order(69));
    assert.deepEqual(page.events.map((event) => event[1]), ['Purchase']);
});

test('a delayed order-save response cannot claim the changed basket or consume its coupon', async () => {
    const checkout = await tab();
    checkout.store.state.frontendCart.lists.push({ ...line });
    checkout.store.commit('frontendCart/subtotal');
    const snapshot = checkout.store.getters['frontendCart/checkoutSnapshot'];
    const shopping = await tab(checkout.window.localStorage);
    shopping.store.commit('frontendCart/quantity', { id: 0, status: 3 });
    shopping.store.commit('frontendCart/coupon', { id: 2, code: 'NEW', convert_discount: 10 });
    await checkout.store.dispatch('frontendCart/placedOrderId', { id: 17, snapshot });
    await checkout.open('/account/order-details/17?status=success', async () => order(17));
    const saved = JSON.parse(checkout.window.localStorage.getItem('vuex')).frontendCart;
    assert.equal(saved.placedOrderId, null);
    assert.equal(saved.lists[0].quantity, 3);
    assert.equal(saved.coupon.code, 'NEW');
    assert.deepEqual(checkout.events.map((event) => event[1]), ['Purchase']);
});

test('checkout and payment share an event, and a second identical order starts a new one', async () => {
    const page = await tab();
    page.pixel.initiateCheckoutOnce([line], 90);
    page.pixel.initiateCheckoutOnce([line], 90);
    await page.store.dispatch('frontendCart/placedOrderId', 17);
    page.pixel.initiateCheckoutOnce([line], 90);
    await page.open('/account/order-details/17?status=success', async () => order(17));
    page.pixel.initiateCheckoutOnce([line], 90);
    assert.deepEqual(page.events.map((event) => event[1]), ['InitiateCheckout', 'InitiateCheckout', 'Purchase']);
});
