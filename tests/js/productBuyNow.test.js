import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as renderer from 'vue/server-renderer';
import * as quantity from '../../resources/js/components/frontend/components/quantityControl.js';
import * as stockLine from '../../resources/js/services/storefrontStockLine.js';
import { loadStoreModule, storeContext } from './helpers/loadStoreModule.js';

const { descriptor } = parse(await fs.readFile(new URL('../../resources/js/components/frontend/product/ProductDetailsComponent.vue', import.meta.url), 'utf8'));
const events = [];
let failTracking = false;
const options = { exports: {} };
vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs' })).code, {
    module: options, exports: options.exports,
    // The sandbox has no timers of its own, and the short "Added" state on the
    // page's Add to Cart button sets one (the product card's test does the
    // same for its own copy of that state).
    setTimeout: () => 0, clearTimeout: () => {},
    require(name) {
        if (name === 'vue') return Vue;
        if (name.endsWith('/quantityControl')) return quantity;
        if (name.endsWith('/storefrontStockLine')) return stockLine;
        if (name.endsWith('/alertService')) return { success: message => events.push(['success', message]), error: message => events.push(['error', message]) };
        if (name.endsWith('/pixelService')) return { addToCart: (...args) => { if (failTracking) throw new Error('Blocked'); events.push(['pixel', ...args]); } };
        return {};
    },
});
const component = options.exports.default;
const { frontendCart } = await loadStoreModule(new URL('../../resources/js/store/modules/frontend/frontendCart.js', import.meta.url));

function context() {
    events.length = 0;
    failTracking = false;
    const cart = storeContext(frontendCart, { frontendSetting: { lists: {} }, frontendOrderArea: { lists: [] } });
    const routes = [];
    const ctx = {
        ...component.data(), ...component.methods,
        productReady: true, initialVariations: [], enableAddToCardButton: false,
        $route: { params: { slug: 'body-lotion' } }, $t: key => key,
        $router: { push: route => { assert.ok(cart.state.lists.length > 0); routes.push(route.name); return Promise.resolve(); } },
        $store: { dispatch: (action, payload) => {
            if (action === 'frontendCart/lists') return cart.dispatch('lists', payload);
            if (action === 'frontendProductVariation/ancestorsToString') return Promise.resolve({ data: { data: 'Size: 300ml' } });
            throw new Error(`Unexpected action: ${action}`);
        } },
    };
    Object.assign(ctx.temp, { productId: 41, name: 'Body lotion', sku: '1234', stock: 100, quantity: '3', price: 750, oldPrice: 800, totalPrice: 2250, maximum_purchase_quantity: 5, taxes: [], shipping: {} });
    return { ctx, cart, routes };
}

test('Buy Now saves the selected quantity before checkout and preserves the existing cart', async () => {
    const { ctx, cart, routes } = context();
    await cart.dispatch('lists', { product_id: 10, variation_id: null, quantity: 1, stock: 8, price: 100, taxes: [], shipping: {} });
    assert.equal(await ctx.buyNow(), true);
    assert.deepEqual(routes, ['frontend.checkout.checkout']);
    assert.equal(cart.state.lists.length, 2);
    const line = cart.state.lists[1];
    assert.equal(line.product_id, 41);
    assert.equal(line.quantity, 3);
    assert.equal(line.total_price, 2250);
    assert.equal(line.price_source, 'catalogue');
    assert.equal(ctx.cartSubmitting, false);
    assert.equal(events.filter(event => event[0] === 'pixel').length, 1);
});

test('Buy Now carries the selected variation ID, name, SKU and price to checkout', async () => {
    const { ctx, cart, routes } = context();
    ctx.initialVariations = [{ id: 6 }];
    ctx.initProduct.sku = 'LOTION';
    ctx.selectedVariationMethod({ id: 27, sku: '5678', stock: 6, price: 900, old_price: 1000, maximum_purchase_quantity: 4 });
    ctx.temp.quantity = 2;
    await ctx.buyNow();
    const line = cart.state.lists[0];
    assert.equal(line.variation_id, 27);
    assert.equal(line.variation_names, 'Size: 300ml');
    assert.equal(line.sku, '5678');
    assert.equal(line.product_sku, 'LOTION');
    assert.equal(events.find(([name]) => name === 'pixel')[1].sku, 'LOTION');
    assert.equal(events.find(([name]) => name === 'pixel')[1].variation_id, 27);
    assert.equal(line.price, 900);
    assert.equal(line.quantity, 2);
    assert.equal(line.total_price, 1800);
    assert.equal(routes.length, 1);
});

test('unavailable products and unselected variations never reach checkout', async () => {
    for (const update of [ctx => { ctx.enableAddToCardButton = true; }, ctx => { ctx.temp.stock = 0; }, ctx => { ctx.productReady = false; }, ctx => { ctx.initialVariations = [{ id: 1 }]; }]) {
        const { ctx, cart, routes } = context();
        update(ctx);
        assert.equal(await ctx.buyNow(), false);
        assert.equal(cart.state.lists.length, 0);
        assert.equal(routes.length, 0);
        assert.equal(events.length, 0);
    }
});

test('existing cart stock and purchase limits prevent checkout without discarding the selection', async () => {
    for (const limits of [{ stock: 100, maximum_purchase_quantity: 3 }, { stock: 3, maximum_purchase_quantity: 0 }]) {
        const { ctx, cart, routes } = context();
        Object.assign(ctx.temp, limits, { quantity: 2 });
        await ctx.addToCart();
        const before = structuredClone(cart.state.lists);
        assert.equal(await ctx.buyNow(), false);
        assert.deepEqual(structuredClone(cart.state.lists), before);
        assert.equal(routes.length, 0);
        assert.equal(ctx.temp.quantity, 2);
        assert.equal(ctx.cartSubmitting, false);
    }
});

test('failed variation lookup preserves the selection and allows a corrected retry', async () => {
    const { ctx, cart, routes } = context();
    ctx.selectedVariation = { id: 27 };
    ctx.temp.variationId = 27;
    const dispatch = ctx.$store.dispatch;
    ctx.$store.dispatch = () => Promise.reject(new Error('Network error'));
    assert.equal(await ctx.buyNow(), false);
    assert.equal(ctx.selectedVariation.id, 27);
    assert.equal(ctx.temp.quantity, '3');
    assert.equal(ctx.cartSubmitting, false);
    assert.equal(cart.state.lists.length, 0);
    assert.equal(routes.length, 0);
    assert.deepEqual(events, [['error', 'message.something_went_wrong']]);
    ctx.$store.dispatch = dispatch;
    assert.equal(await ctx.buyNow(), true);
    assert.equal(routes.length, 1);
});

test('double clicks stay guarded through variation lookup and checkout navigation', async () => {
    const { ctx, cart } = context();
    ctx.selectedVariation = { id: 27 };
    let resolveLookup, resolveNavigation;
    const dispatch = ctx.$store.dispatch;
    ctx.$store.dispatch = (action, payload) => action.includes('ancestorsToString')
        ? new Promise(resolve => { resolveLookup = resolve; }) : dispatch(action, payload);
    ctx.$router.push = () => new Promise(resolve => { resolveNavigation = resolve; });
    const buying = ctx.buyNow();
    assert.equal(await ctx.buyNow(), false);
    assert.equal(await ctx.addToCart(), false);
    resolveLookup({ data: { data: '300ml' } });
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(ctx.cartSubmitting, true);
    assert.equal(await ctx.buyNow(), false);
    assert.equal(cart.state.lists[0].quantity, 3);
    resolveNavigation();
    await buying;
    assert.equal(ctx.cartSubmitting, false);
});

test('leaving the product during lookup cancels the pending purchase', async () => {
    const { ctx, cart, routes } = context();
    ctx.selectedVariation = { id: 27 };
    let resolveLookup;
    ctx.$store.dispatch = () => new Promise(resolve => { resolveLookup = resolve; });
    const buying = ctx.buyNow();
    ctx.$route.params.slug = 'another-product';
    resolveLookup({ data: { data: '300ml' } });
    assert.equal(await buying, false);
    assert.equal(cart.state.lists.length, 0);
    assert.equal(routes.length, 0);
    assert.equal(ctx.cartSubmitting, false);
});

test('Add to Cart stays on the product page and blocked tracking cannot stop Buy Now', async () => {
    const { ctx, cart, routes } = context();
    failTracking = true;
    await ctx.addToCart();
    assert.equal(routes.length, 0);
    assert.equal(cart.state.lists.length, 1);
    assert.deepEqual(events, [['success', 'message.add_to_cart']]);
    ctx.temp.quantity = 1;
    await ctx.buyNow();
    assert.equal(routes.length, 1);
    assert.equal(cart.state.lists[0].quantity, 4);
});

async function renderPage(data = {}) {
    const compiled = compileTemplate({ filename: 'ProductDetailsComponent.vue', id: 'purchase', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
    assert.deepEqual(compiled.errors, []);
    const template = { exports: {} };
    vm.runInNewContext((await transform(compiled.code, { format: 'cjs' })).code, { module: template, exports: template.exports, require: name => name === 'vue' ? Vue : renderer });
    const { ctx } = context();
    const empty = { render: () => null };
    const rendered = { ...component, setup: undefined, mounted: undefined, watch: undefined, computed: {}, ssrRender: template.exports.ssrRender,
        components: Object.fromEntries(Object.keys(component.components).map(name => [name, empty])),
        data: () => ({ ...component.data(), temp: ctx.temp, productReady: true, orderHelpProduct: {}, initialVariations: [], cartButtonsVisible: false,
            cartSubmitting: false, enableAddToCardButton: false, product: { name: 'Body lotion', rating_star: 0, rating_star_count: 0, wishlist: false },
            setting: {}, images: [], categories: [], videos: [], reviews: [], relatedProducts: [],
            // The stock line under the quantity box (sold beyond stock, 2026-11-01).
            stockShown: component.computed.stockShown.call({ temp: ctx.temp }), ...data }),
        methods: { ...component.methods, currencyFormat: value => String(value) },
    };
    const app = Vue.createSSRApp(rendered);
    app.config.globalProperties.$t = key => key;
    const ssrContext = {};
    const html = await renderer.renderToString(app, ssrContext);
    return { html, bar: ssrContext.teleports.body };
}

const buttonWith = label => new RegExp(`<button\\b[^>]*>(?:(?!</button>).)*${label.replace('.', '\\.')}(?:(?!</button>).)*</button>`, 's');
const classesOf = tag => (tag.match(/class="([^"]*)"/) || [null, ''])[1].split(/\s+/);
const disabledAttribute = / disabled(?=[\s>])/;

test('desktop and sticky mobile controls both render a Buy Now action', async () => {
    const { html, bar } = await renderPage({ cartSubmitting: true });
    for (const content of [html, bar]) {
        const button = content.match(buttonWith('button.buy_now'));
        assert.ok(button, 'Buy Now button rendered');
        assert.match(button[0], disabledAttribute);
        assert.ok(classesOf(button[0]).includes('bg-primary'));
    }
});

test('Add to Cart and Buy Now are two equal filled buttons, on the page and in the sticky bar', async () => {
    const { html, bar } = await renderPage();
    for (const content of [html, bar]) {
        const pair = content.match(/<div\b[^>]*class="[^"]*\bgrid-cols-2\b[^"]*"[^>]*>(.*?)<\/div>/s);
        assert.ok(pair, 'the two buttons share one two-column row');
        const cart = pair[1].match(buttonWith('button.add_to_cart'));
        const buy = pair[1].match(buttonWith('button.buy_now'));
        assert.ok(cart && buy, 'both buttons are in the row');
        assert.ok(pair[1].indexOf(cart[0]) < pair[1].indexOf(buy[0]), 'Add to Cart, then Buy Now');
        const cartClasses = classesOf(cart[0]), buyClasses = classesOf(buy[0]);
        assert.ok(cartClasses.includes('bg-primary-light') && cartClasses.includes('text-primary-dark'), 'Add to Cart is filled in blush');
        assert.ok(buyClasses.includes('bg-primary') && buyClasses.includes('text-white'), 'Buy Now is filled');
        const size = list => list.filter(name => /^(w-full|h-\d+|rounded-|text-\[?\d|font-)/.test(name)).sort().join(' ');
        assert.equal(size(cartClasses), size(buyClasses), 'same size and type');
        assert.doesNotMatch(cart[0], disabledAttribute);
        assert.doesNotMatch(buy[0], disabledAttribute);
    }
});

test('the favourite is a square filled button with a white heart, left of the quantity stepper', async () => {
    for (const saved of [false, true]) {
        const { html } = await renderPage({ product: { name: 'Body lotion', rating_star: 0, rating_star_count: 0, wishlist: saved } });
        const heart = html.match(/<button\b[^>]*aria-label="button\.favorite"[^>]*>(?:(?!<\/button>).)*<\/button>/s);
        assert.ok(heart, 'favourite button rendered');
        const classes = classesOf(heart[0]);
        for (const name of ['w-12', 'h-12', 'rounded-xl', 'text-white']) assert.ok(classes.includes(name), name);
        assert.ok(classes.includes(saved ? 'bg-primary-dark' : 'bg-primary'), saved ? 'saved: deep rose' : 'not saved: rose');
        assert.match(heart[0], new RegExp(`aria-pressed="${saved}"`));
        assert.match(heart[0], saved ? /lab-fill-heart/ : /lab-line-heart/);
        const at = html.indexOf(heart[0]), stepper = html.indexOf('<input type="number"');
        assert.ok(at >= 0 && at < stepper && stepper - at < 1500, 'the heart sits just before the quantity stepper');
    }
    // The old "Favorite" pill in the cart row is gone.
    assert.doesNotMatch((await renderPage()).html, /button\.favorite<\/span>/);
});


test('the star rating is 0 when there are no reviews, never NaN', () => {
    assert.equal(component.computed.ratingValue.call({ product: { rating_star: 0, rating_star_count: 0 } }), 0);
    assert.equal(component.computed.ratingValue.call({ product: { rating_star: 9, rating_star_count: 2 } }), 4.5);
    assert.equal(component.computed.ratingValue.call({ product: {} }), 0);
});
