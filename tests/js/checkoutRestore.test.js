import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import { loadStoreModule, storeContext } from './helpers/loadStoreModule.js';
import * as cardCartLineModule from '../../resources/js/services/cardCartLine.js';
import * as checkoutRestore from '../../resources/js/services/checkoutRestore.js';

// The page behind the link in the "your order is waiting" text (/c/<code>):
// it asks the shop for the basket as it can be bought today and puts it back
// through the cart's own store action, then opens checkout.

const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');

const COMPONENT = 'resources/js/components/frontend/checkout/restore/CheckoutRestoreComponent.vue';
const ROUTES = 'resources/js/router/modules/frontendRoutes.js';
const KEYS = ['message.basket_restoring', 'message.basket_link_expired', 'message.basket_some_unavailable', 'message.something_went_wrong'];

const { restoreLines, linesToAdd, outcome } = checkoutRestore;
const { frontendCart } = await loadStoreModule(new URL('../../resources/js/store/modules/frontend/frontendCart.js', import.meta.url));

// What GET frontend/checkout-lead/basket/<code> answers (CheckoutLeadBasket).
const card = (extra = {}) => ({
    id: 41, name: 'Body lotion', slug: 'body-lotion', cover: '/lotion.jpg', sku: 'LOT1',
    is_offer: false, flat_price: 550, flat_discounted_price: 550, discount: 0,
    stock: 9, maximum_purchase_quantity: 5, taxes: [], shipping: {}, has_variations: false,
    ...extra,
});
const basket = (lines, skipped = 0) => ({ lines, skipped });
const washCard = card({ id: 52, name: 'Face wash', slug: 'face-wash', sku: 'WASH', flat_price: 400, has_variations: true });
const wash500 = { id: 7, names: '500ml', sku: 'WASH500', stock: 3, price: 520, old_price: 600, discount: 80 };

const plain = value => JSON.parse(JSON.stringify(value));

test('a restored line keeps the saved quantity at today\'s price', () => {
    const [line] = restoreLines(basket([{ card: card(), quantity: 3, variation: null }]));

    assert.equal(line.product_id, 41);
    assert.equal(line.name, 'Body lotion');
    assert.equal(line.slug, 'body-lotion');
    assert.equal(line.quantity, 3);
    assert.equal(line.price, 550);
    assert.equal(line.total_price, 1650);
    assert.equal(line.variation_id, 0);
    assert.equal(line.product_sku, 'LOT1');
    assert.equal(line.stock, 9);
    assert.equal(line.maximum_purchase_quantity, 5);
    assert.equal(line.price_source, 'catalogue');
});

test('an offer price is the price that comes back', () => {
    const [line] = restoreLines(basket([{ card: card({ is_offer: true, flat_discounted_price: 480 }), quantity: 2, variation: null }]));

    assert.equal(line.price, 480);
    assert.equal(line.old_price, 550);
    assert.equal(line.total_price, 960);
});

test('a chosen size comes back as that size: its own price, stock, sku and name', () => {
    const [line] = restoreLines(basket([{ card: washCard, quantity: 2, variation: wash500 }]));

    assert.equal(line.product_id, 52);
    assert.equal(line.variation_id, 7);
    assert.equal(line.variation_names, '500ml');
    assert.equal(line.sku, 'WASH500');
    assert.equal(line.product_sku, 'WASH', 'the product\'s own code stays beside the size\'s');
    assert.equal(line.stock, 3);
    assert.equal(line.price, 520);
    assert.equal(line.old_price, 600);
    assert.equal(line.discount, 80);
    assert.equal(line.total_price, 1040);
    assert.equal(line.price_source, 'catalogue');
    assert.equal(line.campaign_id, null);
});

test('junk in the answer restores nothing instead of breaking the page', () => {
    assert.deepEqual(restoreLines(null), []);
    assert.deepEqual(restoreLines({}), []);
    assert.deepEqual(restoreLines({ lines: 'x' }), []);
    assert.deepEqual(restoreLines(basket([null, {}, { card: null, quantity: 1 }])), []);
    assert.equal(restoreLines(basket([{ card: card(), quantity: 'abc', variation: null }]))[0].quantity, 1);
});

test('a line the browser already holds is left alone; another size of the same product is added', () => {
    const lines = restoreLines(basket([
        { card: card(), quantity: 3, variation: null },
        { card: washCard, quantity: 1, variation: wash500 },
    ]));
    const held = [
        { product_id: 41, variation_id: null, price_source: 'catalogue', quantity: 1 },
        { product_id: 52, variation_id: 8, price_source: 'catalogue', quantity: 1 },
    ];

    const add = linesToAdd(held, lines);

    assert.equal(add.length, 1);
    assert.equal(add[0].product_id, 52);
    assert.equal(add[0].variation_id, 7);
    assert.equal(linesToAdd([], lines).length, 2);
    assert.equal(linesToAdd(undefined, lines).length, 2);
});

test('where the shopper lands, and what they are told', () => {
    const where = input => plain(outcome(input));
    const checkout = 'frontend.checkout.checkout';
    const home = 'frontend.home';

    assert.deepEqual(where({ cartCount: 2, skipped: 0 }), { route: checkout, message: null, tone: null });
    assert.deepEqual(where({ cartCount: 2, skipped: 1 }), { route: checkout, message: 'message.basket_some_unavailable', tone: 'warning' });
    assert.deepEqual(where({ cartCount: 0, skipped: 0, expired: true }), { route: home, message: 'message.basket_link_expired', tone: 'info' });
    assert.deepEqual(where({ cartCount: 0, skipped: 2 }), { route: home, message: 'message.basket_some_unavailable', tone: 'warning' });
    assert.deepEqual(where({ cartCount: 0, skipped: 0 }), { route: home, message: 'message.basket_link_expired', tone: 'info' });
    // The shop could not be reached: the link may be fine, so it is not called expired.
    assert.deepEqual(where({ cartCount: 0, skipped: 0, failed: true }), { route: home, message: 'message.something_went_wrong', tone: 'error' });
    // Their own basket is still theirs, whatever happened to the link.
    assert.deepEqual(where({ cartCount: 1, skipped: 0, expired: true }), { route: checkout, message: null, tone: null });
    assert.deepEqual(where({ cartCount: 1, skipped: 0, failed: true }), { route: checkout, message: null, tone: null });
    assert.deepEqual(where(), { route: home, message: 'message.basket_link_expired', tone: 'info' });
});

// ---- the page itself -------------------------------------------------------

async function loadComponent({ axios, alerts }) {
    const { descriptor } = parse(await read(COMPONENT));
    const code = (await transform(descriptor.script.content, { format: 'cjs', loader: 'js' })).code;
    const module = { exports: {} };
    vm.runInNewContext(code, {
        module,
        exports: module.exports,
        encodeURIComponent,
        require(path) {
            const name = path.split('/').pop().replace(/\.(js|vue)$/, '');
            if (name === 'axios') return { __esModule: true, default: axios };
            if (name === 'alertService') {
                return { __esModule: true, default: {
                    warning: message => alerts.push(['warning', message]),
                    error: message => alerts.push(['error', message]),
                    success: message => alerts.push(['success', message]),
                    info: message => alerts.push(['info', message]),
                } };
            }
            if (name === 'checkoutRestore') return checkoutRestore;
            if (name === 'cardCartLine') return cardCartLineModule;
            return { __esModule: true, default: {} };
        },
    });
    return module.exports.default;
}

/** The page with the real cart store behind it. */
async function page({ answer, held = [] }) {
    const calls = [];
    const alerts = [];
    const replaced = [];
    const axios = {
        get(url) {
            calls.push(url);
            return typeof answer === 'function' ? answer() : Promise.resolve({ data: { data: answer } });
        },
    };
    const cart = storeContext(frontendCart, { frontendSetting: { lists: {} }, frontendOrderArea: { lists: [] } });
    for (const line of held) {
        await cart.dispatch('lists', line);
    }

    const Component = await loadComponent({ axios, alerts });
    const ctx = {
        $t: key => key,
        $route: { params: { code: 'Bcdf2345' } },
        $router: { replace: to => { replaced.push(plain(to)); return Promise.resolve(); } },
        $store: {
            getters: { get 'frontendCart/lists'() { return cart.state.lists; } },
            dispatch: (name, payload) => {
                assert.equal(name, 'frontendCart/lists');
                return cart.dispatch('lists', payload);
            },
        },
    };
    Object.assign(ctx, Component.data.call(ctx), Component.methods);

    return { ctx, cart, calls, alerts, replaced };
}

const rejected = status => () => Promise.reject(status ? { response: { status } } : new Error('Network Error'));

test('the link fills an empty basket and opens checkout', async () => {
    const { ctx, cart, calls, alerts, replaced } = await page({
        answer: basket([{ card: card(), quantity: 3, variation: null }, { card: washCard, quantity: 2, variation: wash500 }]),
    });

    await ctx.restore();

    assert.deepEqual(calls, ['frontend/checkout-lead/basket/Bcdf2345']);
    assert.equal(cart.state.lists.length, 2);
    assert.equal(cart.state.lists[0].quantity, 3);
    assert.equal(cart.state.lists[0].price, 550);
    assert.equal(cart.state.lists[1].variation_id, 7);
    assert.equal(cart.state.lists[1].quantity, 2);
    assert.equal(cart.state.subtotal, 3 * 550 + 2 * 520);
    assert.deepEqual(replaced, [{ name: 'frontend.checkout.checkout' }]);
    assert.deepEqual(alerts, []);
    assert.equal(ctx.loading.isActive, false);
});

// The text is usually opened on the very phone that left checkout, whose
// browser still holds the basket. Adding it again would double every line.
test('opened in the browser that still holds the basket, nothing is doubled', async () => {
    // Quantities that could double without hitting the stock or the purchase
    // limit - a refusal by the cart must not be what keeps this test green.
    const answer = basket([{ card: card(), quantity: 2, variation: null }, { card: washCard, quantity: 1, variation: wash500 }]);
    const held = restoreLines(answer);
    const { ctx, cart, alerts, replaced } = await page({ answer, held });

    await ctx.restore();
    await ctx.restore();

    assert.equal(cart.state.lists.length, 2);
    assert.equal(cart.state.lists[0].quantity, 2);
    assert.equal(cart.state.lists[1].quantity, 1);
    assert.equal(replaced.at(-1).name, 'frontend.checkout.checkout');
    assert.deepEqual(alerts, []);
});

test('the shopper changed a quantity since: their newer number stays', async () => {
    const answer = basket([{ card: card(), quantity: 3, variation: null }]);
    const { ctx, cart } = await page({ answer, held: [{ ...restoreLines(answer)[0], quantity: 1 }] });

    await ctx.restore();

    assert.equal(cart.state.lists.length, 1);
    assert.equal(cart.state.lists[0].quantity, 1);
});

test('products the shop left out are mentioned, the rest still open checkout', async () => {
    const { ctx, cart, alerts, replaced } = await page({ answer: basket([{ card: card(), quantity: 1, variation: null }], 2) });

    await ctx.restore();

    assert.equal(cart.state.lists.length, 1);
    assert.deepEqual(replaced, [{ name: 'frontend.checkout.checkout' }]);
    assert.deepEqual(alerts, [['warning', 'message.basket_some_unavailable']]);
});

test('a line the cart itself refuses counts as left out', async () => {
    const { ctx, cart, alerts, replaced } = await page({
        answer: basket([{ card: card({ stock: 0 }), quantity: 1, variation: null }, { card: washCard, quantity: 1, variation: wash500 }]),
    });

    await ctx.restore();

    assert.equal(cart.state.lists.length, 1);
    assert.equal(cart.state.lists[0].product_id, 52);
    assert.deepEqual(replaced, [{ name: 'frontend.checkout.checkout' }]);
    assert.deepEqual(alerts, [['warning', 'message.basket_some_unavailable']]);
});

test('a saved quantity above what is left is cut to the stock, not refused', async () => {
    const { ctx, cart } = await page({ answer: basket([{ card: card({ stock: 2, maximum_purchase_quantity: 0 }), quantity: 6, variation: null }]) });

    await ctx.restore();

    assert.equal(cart.state.lists[0].quantity, 2);
});

test('an expired link goes to the shop with a plain word about it', async () => {
    const { ctx, cart, alerts, replaced } = await page({ answer: rejected(404) });

    await ctx.restore();

    assert.equal(cart.state.lists.length, 0);
    assert.deepEqual(replaced, [{ name: 'frontend.home' }]);
    assert.deepEqual(alerts, [['info', 'message.basket_link_expired']]);
    assert.equal(ctx.loading.isActive, false);
});

test('a shop that could not be reached is not called an expired link', async () => {
    for (const answer of [rejected(null), rejected(429), rejected(500)]) {
        const { ctx, alerts, replaced } = await page({ answer });

        await ctx.restore();

        assert.deepEqual(replaced, [{ name: 'frontend.home' }]);
        assert.deepEqual(alerts, [['error', 'message.something_went_wrong']]);
    }
});

test('an expired link in a browser that holds a basket still opens that basket', async () => {
    const { ctx, cart, alerts, replaced } = await page({
        answer: rejected(404),
        held: restoreLines(basket([{ card: card(), quantity: 1, variation: null }])),
    });

    await ctx.restore();

    assert.equal(cart.state.lists.length, 1);
    assert.deepEqual(replaced, [{ name: 'frontend.checkout.checkout' }]);
    assert.deepEqual(alerts, []);
});

test('a navigation that fails does not leave the page spinning', async () => {
    const { ctx } = await page({ answer: basket([{ card: card(), quantity: 1, variation: null }]) });
    ctx.$router.replace = () => Promise.reject(new Error('redirected'));

    await ctx.restore();

    assert.equal(ctx.loading.isActive, false);
});

test('the route is /c/:code, public, and a storefront page', async () => {
    const source = await read(ROUTES);
    const route = source.match(/\{[^{}]*path:\s*"\/c\/:code"[^{}]*\{[^{}]*\}[^{}]*\}/);

    assert.ok(route, 'a route with path "/c/:code" exists');
    assert.match(route[0], /name:\s*"frontend\.checkout\.restore"/);
    assert.match(route[0], /component:\s*CheckoutRestoreComponent/);
    assert.match(route[0], /isFrontend:\s*true/);
    assert.match(route[0], /auth:\s*false/);
    assert.match(source, /const\s+CheckoutRestoreComponent\s*=\s*\(\)\s*=>\s*import\("\.\.\/\.\.\/components\/frontend\/checkout\/restore\/CheckoutRestoreComponent"\)/);
});

test('the page compiles and runs the restore when it opens', async () => {
    const { descriptor } = parse(await read(COMPONENT));
    const compiled = compileTemplate({ filename: COMPONENT, id: 'checkout-restore', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
    assert.deepEqual(compiled.errors, []);

    const Component = await loadComponent({ axios: {}, alerts: [] });
    let ran = 0;
    Component.mounted.call({ restore: () => { ran++; } });
    assert.equal(ran, 1);
});

test('every label the page and its service use exists in en, bn and ar', async () => {
    const source = await read(COMPONENT) + await read('resources/js/services/checkoutRestore.js');
    const used = [...source.matchAll(/['"]((?:message|label|button)\.[\w]+)['"]/g)].map(match => match[1]);

    assert.ok(used.length >= 4, 'the labels are named literally');
    for (const key of used) {
        assert.ok(KEYS.includes(key), `${key} is not one of the expected labels`);
    }
    for (const language of ['en', 'bn', 'ar']) {
        const content = await read(`resources/js/languages/${language}.json`);
        for (const key of KEYS) {
            assert.ok(content.includes(`"${key.split('.').pop()}":`), `${language}.json is missing ${key}`);
        }
    }
});
