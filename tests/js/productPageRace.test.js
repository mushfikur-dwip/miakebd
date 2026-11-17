import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as quantity from '../../resources/js/components/frontend/components/quantityControl.js';
import * as stockLine from '../../resources/js/services/storefrontStockLine.js';
import { loadStoreModule, storeContext } from './helpers/loadStoreModule.js';

// On a slow connection a shopper taps a related product before the first one's
// requests answer. Nothing stamped those requests, so the LAST response won:
// product B's page painted product A's shade picker, B could not be bought at
// all without a reload, and picking one of A's shades built a cart line with
// B's product id and A's variation id - which the server refuses as a price
// mismatch at Confirm Order.
const file = new URL('../../resources/js/components/frontend/product/ProductDetailsComponent.vue', import.meta.url);
const { descriptor } = parse(await fs.readFile(file, 'utf8'));
const options = { exports: {} };
vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs' })).code, {
    module: options, exports: options.exports,
    window: { location: { origin: 'https://suglow.test' } },
    // No timers in the sandbox; the short "Added" state on Add to Cart sets one.
    setTimeout: () => 0, clearTimeout: () => {},
    require(name) {
        if (name === 'vue') return Vue;
        if (name.endsWith('/quantityControl')) return quantity;
        if (name.endsWith('/storefrontStockLine')) return stockLine;
        if (name.endsWith('/alertService')) return { success() {}, error() {} };
        if (name.endsWith('/pixelService')) return { viewContent() {}, addToCart() {} };
        return {};
    },
});
const component = options.exports.default;

// Every request is held until the test answers it, so responses can be made to
// land in the wrong order on purpose.
const pending = [];
const held = { get: (url) => new Promise((resolve, reject) => pending.push({ url, resolve, reject })) };
const answer = (match, data) => {
    const index = pending.findIndex((request) => request.url.includes(match));
    assert.notEqual(index, -1, `no request for ${match}, only ${pending.map((r) => r.url)}`);
    const [request] = pending.splice(index, 1);
    request.resolve({ data: { data } });
    return new Promise(setImmediate);
};

const storeUrl = (name) => new URL(`../../resources/js/store/modules/frontend/${name}.js`, import.meta.url);
const { frontendProduct } = await loadStoreModule(storeUrl('frontendProduct'), { axios: held });
const { frontendProductVariation } = await loadStoreModule(storeUrl('frontendProductVariation'), { axios: held });
const { frontendCart } = await loadStoreModule(storeUrl('frontendCart'));

const product = (slug, id) => ({
    id, slug, name: slug, sku: 'SKU' + id, image: '/x.jpg', images: [], reviews: [], videos: [], seo: {},
    category_slug: 'skin-care', stock: 10, price: 1200, old_price: 1200, taxes: [], shipping: {},
    maximum_purchase_quantity: 5, details: 'A product',
});
const shade = (id) => ({ id, name: 'Shade ' + id, price: 1500, old_price: 1500, stock: 4, sku: 'V' + id, maximum_purchase_quantity: 5 });

function page() {
    pending.length = 0;
    const productStore = storeContext(frontendProduct, {});
    const variationStore = storeContext(frontendProductVariation, {});
    const cart = storeContext(frontendCart, { frontendSetting: { lists: {} }, frontendOrderArea: { lists: [] } });
    const ctx = {
        ...component.data(), ...component.methods,
        seoHead: {},
        $route: { params: { slug: 'serum-a' }, path: '/product/serum-a', query: {}, hash: '' },
        $t: (key) => key,
        $router: { push: () => Promise.resolve(), replace: () => Promise.resolve() },
        $store: {
            dispatch(action, payload) {
                if (action === 'frontendProduct/show') return productStore.dispatch('show', payload);
                if (action === 'frontendProductVariation/initialVariation') return variationStore.dispatch('initialVariation', payload);
                if (action === 'frontendProductCategory/ancestorsAndSelf') return Promise.resolve({ data: { data: [] } });
                if (action === 'frontendCart/lists') return cart.dispatch('lists', payload);
                throw new Error(`Unexpected action: ${action}`);
            },
            getters: {
                get 'frontendProduct/show'() { return productStore.state.show; },
                get 'frontendProductVariation/initialVariation'() { return variationStore.state.initialVariation; },
                get 'frontendProductVariation/initialVariationProductId'() { return variationStore.state.initialVariationProductId; },
                get 'frontendProductCategory/ancestorsAndSelf'() { return []; },
                get 'frontendSetting/lists'() { return { company_name: 'Suglow' }; },
            },
        },
    };
    // The component's own computed properties, over that store.
    for (const name of ['product', 'initialVariations', 'productReady', 'setting', 'categories']) {
        Object.defineProperty(ctx, name, { get: () => component.computed[name].call(ctx) });
    }
    return { ctx, cart };
}

test('a late answer for the product left behind cannot paint the product on screen', async () => {
    const { ctx, cart } = page();

    // A (which has shades) is opened and answers, so its variation request is
    // in flight when the shopper taps a related product.
    ctx.show();
    await answer('show/serum-a', product('serum-a', 1));

    ctx.$route = { params: { slug: 'cream-b' }, path: '/product/cream-b', query: {}, hash: '' };
    ctx.show();
    await answer('show/cream-b', product('cream-b', 2));
    await answer('initial-variation/2', []);

    // A's shades land last, long after the shopper moved on.
    await answer('initial-variation/1', [shade(55)]);

    assert.equal(ctx.variationComponent, false, "B's page must not grow a shade picker");
    assert.equal(ctx.initialVariations.length, 0, "A's shades must not be offered on B");
    assert.equal(ctx.temp.productId, 2, 'the page still describes B');
    assert.equal(ctx.loading.isActive, false, 'the spinner is always cleared');

    assert.equal(await ctx.addToCart(), true);
    assert.equal(cart.state.lists.length, 1);
    assert.equal(cart.state.lists[0].product_id, 2);
    assert.equal(cart.state.lists[0].variation_id, null);
});

test('a product with shades still asks for one before it can be bought', async () => {
    const { ctx } = page();
    ctx.$route = { params: { slug: 'cream-b' }, path: '/product/cream-b', query: {}, hash: '' };

    ctx.show();
    await answer('show/cream-b', product('cream-b', 2));
    await answer('initial-variation/2', [shade(77)]);

    assert.equal(ctx.variationComponent, true);
    assert.equal(ctx.initialVariations.length, 1);
    assert.equal(ctx.initialVariations[0].id, 77);
    assert.equal(await ctx.addToCart(), false, 'no shade chosen yet');
});
