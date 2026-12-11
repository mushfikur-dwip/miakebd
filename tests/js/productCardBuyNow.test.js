import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as renderer from 'vue/server-renderer';
import { loadStoreModule, storeContext } from './helpers/loadStoreModule.js';
import * as cardCartLineModule from '../../resources/js/services/cardCartLine.js';

// The product card is drawn on the home sections, category, brand, search and
// campaign listings, the related-products strip and the wishlist. Buy Now on
// it must put the product in the cart and open checkout in one tap, signed in
// or as a guest, without touching the rest of the cart.
const file = new URL('../../resources/js/components/frontend/components/ProductListComponent.vue', import.meta.url);
const { descriptor } = parse(await fs.readFile(file, 'utf8'));
const events = [];
const routes = [];
const timers = [];
let navigation = () => Promise.resolve();
let failTracking = false;
const router = { push: route => { routes.push(route); return navigation(route); } };
const script = { exports: {} };
vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs' })).code, {
    module: script, exports: script.exports,
    setTimeout: callback => { timers.push(callback); return timers.length; },
    require(name) {
        if (name === 'vue') return Vue;
        if (name.endsWith('/router')) return router;
        if (name.endsWith('/alertService')) return { success: message => events.push(['success', message]), error: message => events.push(['error', message]) };
        if (name.endsWith('/pixelService')) return {
            addToCart: (product, quantity) => { if (failTracking) throw new Error('Blocked'); events.push(['pixel', product.id, quantity]); },
            addToWishlist: () => {},
        };
        if (name.endsWith('/ProductImage')) return { render: () => null };
        if (name.endsWith('/cardCartLine')) return cardCartLineModule;
        return {};
    },
});
const component = script.exports.default;
const { frontendCart } = await loadStoreModule(new URL('../../resources/js/store/modules/frontend/frontendCart.js', import.meta.url));

const product = (extra = {}) => ({
    id: 41, name: 'Body lotion', slug: 'body-lotion', cover: '/lotion.jpg', sku: '1234', stock: 10,
    is_offer: true, flat_price: 800, flat_discounted_price: 750, taxes: [], shipping: {},
    maximum_purchase_quantity: 5, has_variations: false, rating_star: 0, rating_star_count: 0, wishlist: false,
    ...extra,
});

function context() {
    events.length = 0;
    routes.length = 0;
    timers.length = 0;
    navigation = () => Promise.resolve();
    failTracking = false;
    const cart = storeContext(frontendCart, { frontendSetting: { lists: {} }, frontendOrderArea: { lists: [] } });
    const ctx = {
        ...component.data(), ...component.methods,
        $t: key => key,
        $store: {
            dispatch: (action, payload) => {
                if (action === 'frontendCart/lists') return cart.dispatch('lists', payload);
                throw new Error(`Unexpected action: ${action}`);
            },
            getters: { get 'frontendCart/lists'() { return cart.state.lists; } },
        },
    };
    return { ctx, cart };
}

test('Buy Now on a card adds one unit at the card price and opens checkout', async () => {
    const { ctx, cart } = context();
    assert.equal(await ctx.buyNow(product()), true);
    assert.deepEqual(routes.map(route => route.name), ['frontend.checkout.checkout']);
    assert.equal(cart.state.lists.length, 1);
    const line = cart.state.lists[0];
    assert.equal(line.product_id, 41);
    assert.equal(line.quantity, 1);
    assert.equal(line.price, 750);
    assert.equal(line.old_price, 800);
    assert.equal(line.variation_id, 0);
    assert.equal(line.price_source, 'catalogue');
    assert.equal(ctx.buying, null);
    assert.deepEqual(events, [['pixel', 41, 1]]);
});

test('Buy Now keeps the rest of the cart', async () => {
    const { ctx, cart } = context();
    await cart.dispatch('lists', { product_id: 10, variation_id: 0, quantity: 2, stock: 8, price: 100, taxes: [], shipping: {} });
    await ctx.buyNow(product());
    assert.equal(cart.state.lists.length, 2);
    assert.equal(cart.state.lists[0].product_id, 10);
    assert.equal(cart.state.lists[0].quantity, 2);
    assert.equal(cart.state.lists[1].product_id, 41);
    assert.equal(routes.length, 1);
});

test('a product already in the cart goes to checkout without adding another unit', async () => {
    const { ctx, cart } = context();
    await ctx.addToCart(product());
    assert.equal(cart.state.lists[0].quantity, 1);
    events.length = 0;
    assert.equal(await ctx.buyNow(product()), true);
    assert.equal(cart.state.lists.length, 1);
    assert.equal(cart.state.lists[0].quantity, 1);
    assert.deepEqual(routes.map(route => route.name), ['frontend.checkout.checkout']);
    assert.deepEqual(events, []);
});

test('a line at the purchase limit still reaches checkout from a card', async () => {
    const { ctx, cart } = context();
    await cart.dispatch('lists', { ...ctx.cartLine(product()), quantity: 5 });
    assert.equal(cart.state.lists[0].quantity, 5);
    assert.equal(await ctx.buyNow(product()), true);
    assert.equal(cart.state.lists[0].quantity, 5);
    assert.equal(routes.length, 1);
    assert.deepEqual(events, []);
});

test('a campaign-priced line and a catalogue line are not confused', async () => {
    const { ctx, cart } = context();
    await cart.dispatch('lists', { ...ctx.cartLine(product()), price_source: 'campaign:3', campaign_id: 3 });
    await ctx.buyNow(product());
    assert.equal(cart.state.lists.length, 2);
    assert.equal(cart.state.lists[1].price_source, 'catalogue');
});

test('stock-out and failed additions never reach checkout', async () => {
    const { ctx, cart } = context();
    assert.equal(await ctx.buyNow(product({ stock: 0 })), false);
    assert.deepEqual(events, [['error', 'message.stock_out']]);
    assert.equal(cart.state.lists.length, 0);
    assert.equal(routes.length, 0);
    assert.equal(ctx.buying, null);

    events.length = 0;
    ctx.$store.dispatch = () => Promise.reject(new Error('Network error'));
    assert.equal(await ctx.buyNow(product()), false);
    assert.deepEqual(events, [['error', 'message.something_went_wrong']]);
    assert.equal(routes.length, 0);
    assert.equal(ctx.buying, null);
});

test('blocked tracking cannot stop Buy Now', async () => {
    const { ctx, cart } = context();
    failTracking = true;
    assert.equal(await ctx.buyNow(product()), true);
    assert.equal(cart.state.lists.length, 1);
    assert.equal(routes.length, 1);
});

test('double taps are guarded until checkout navigation finishes', async () => {
    const { ctx, cart } = context();
    let finish;
    navigation = () => new Promise(resolve => { finish = resolve; });
    const buying = ctx.buyNow(product());
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(ctx.buying, 41);
    assert.equal(await ctx.buyNow(product()), false);
    assert.equal(await ctx.buyNow(product({ id: 42 })), false);
    assert.equal(cart.state.lists.length, 1);
    assert.equal(cart.state.lists[0].quantity, 1);
    assert.equal(routes.length, 1);
    finish();
    assert.equal(await buying, true);
    assert.equal(ctx.buying, null);
});

test('Add to Cart stays on the listing and shows the added state', async () => {
    const { ctx, cart } = context();
    await ctx.addToCart(product());
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(routes.length, 0);
    assert.equal(cart.state.lists.length, 1);
    assert.equal(ctx.added, 41);
    assert.deepEqual(events, [['pixel', 41, 1], ['success', 'message.add_to_cart']]);
});

async function renderCards(products, data = {}) {
    const compiled = compileTemplate({ filename: file.pathname, id: 'card', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
    assert.deepEqual(compiled.errors, []);
    const template = { exports: {} };
    vm.runInNewContext((await transform(compiled.code, { format: 'cjs' })).code, { module: template, exports: template.exports, require: name => name === 'vue' ? Vue : renderer });
    const empty = { render: () => null };
    const rendered = {
        ...component, ssrRender: template.exports.ssrRender,
        components: Object.fromEntries(Object.keys(component.components).map(name => [name, empty])),
        props: {}, data: () => ({ ...component.data(), ...data, products }),
    };
    const app = Vue.createSSRApp(rendered);
    app.config.globalProperties.$t = key => key;
    app.directive('reveal', {});
    app.component('RouterLink', {
        props: ['to'],
        setup: (props, { slots }) => () => Vue.h('a', { href: `${props.to.name}:${props.to.params ? props.to.params.slug : ''}` }, slots.default ? slots.default() : []),
    });
    const html = await renderer.renderToString(app);
    return html.split('<article').slice(1);
}

const buyNowButton = /<button\b[^>]*>(?:(?!<\/button>).)*button\.buy_now(?:(?!<\/button>).)*<\/button>/s;
const addToCartButton = /<button\b[^>]*aria-label="button\.add_to_cart"[^>]*>/;
// The attribute, not the `disabled:` utility classes.
const disabledAttribute = / disabled(?=[\s>])/;

// The whole Add to Cart button, with its visible label (not just the aria-label).
const addToCartLabelled = /<button\b[^>]*aria-label="button\.add_to_cart"[^>]*>(?:(?!<\/button>).)*button\.add_to_cart(?:(?!<\/button>).)*<\/button>/s;
const classesOf = tag => (tag.match(/class="([^"]*)"/) || [null, ''])[1].split(/\s+/);

test('every card shows Add to Cart and Buy Now, both labelled, and variations go to the product page', async () => {
    const [simple, variation, stockOut] = await renderCards([
        product(),
        product({ id: 42, slug: 'shade-stick', has_variations: true }),
        product({ id: 43, slug: 'sold-out', stock: 0 }),
    ]);

    assert.match(simple, buyNowButton);
    assert.match(simple, addToCartLabelled, 'Add to Cart shows its words, not only an icon');
    assert.ok(simple.indexOf(simple.match(addToCartLabelled)[0]) < simple.indexOf(simple.match(buyNowButton)[0]), 'Add to Cart, then Buy Now');
    // Same colours as the product page: Add to Cart in the logo's blush with
    // dark rose words, Buy Now filled in the rose.
    const cart = classesOf(simple.match(addToCartButton)[0]), buy = classesOf(simple.match(buyNowButton)[0]);
    assert.ok(cart.includes('bg-primary-light') && cart.includes('text-primary-dark'), cart.join(' '));
    assert.ok(buy.includes('bg-primary') && buy.includes('text-white'), buy.join(' '));
    assert.doesNotMatch(simple.match(buyNowButton)[0], disabledAttribute);

    for (const label of ['button.add_to_cart', 'button.buy_now']) {
        assert.match(variation, new RegExp(`<a href="frontend\\.product\\.details:shade-stick"[^>]*>(?:(?!</a>).)*${label.replace('.', '\\.')}`, 's'), label);
    }
    assert.doesNotMatch(variation, buyNowButton);
    assert.doesNotMatch(variation, addToCartButton);

    assert.match(stockOut, /<button[^>]*disabled[^>]*>(?:(?!<\/button>).)*label\.stock_out/s);
    assert.doesNotMatch(stockOut, /button\.buy_now/);
    assert.doesNotMatch(stockOut, addToCartButton);
});

test('checkout stays open to guests, so Buy Now works signed out', async () => {
    // The router guard sends only meta.auth === true routes to the login
    // page; guests then get the one-step guest form on checkout.
    const routes = await fs.readFile(new URL('../../resources/js/router/modules/frontendRoutes.js', import.meta.url), 'utf8');
    for (const name of ['frontend.checkout', 'frontend.checkout.checkout']) {
        const at = routes.indexOf(`name: "${name}"`);
        assert.ok(at > 0, `${name} route exists`);
        const meta = routes.slice(at).match(/meta:\s*{([^}]*)}/);
        assert.ok(meta, `${name} has meta`);
        assert.match(meta[1], /auth:\s*false/, `${name} is open to guests`);
    }
    const guard = await fs.readFile(new URL('../../resources/js/router/index.js', import.meta.url), 'utf8');
    assert.match(guard, /to\.meta\.auth === true/);
});

test('every icon class on the card and the product page exists in the icon font', async () => {
    // A class the font does not define draws nothing: the bag was an empty
    // circle, and "Read more" on reviews had no arrow.
    const font = await fs.readFile(new URL('../../public/themes/default/fonts/iconly/iconly.css', import.meta.url), 'utf8');
    const page = parse(await fs.readFile(new URL('../../resources/js/components/frontend/product/ProductDetailsComponent.vue', import.meta.url), 'utf8')).descriptor;
    for (const template of [descriptor.template.content, page.template.content]) {
        const icons = new Set(template.match(/\blab-[a-z-]+/g));
        assert.ok(icons.size > 0);
        for (const icon of icons) {
            assert.ok(font.includes(`.${icon}:before`), `${icon} is not in iconly.css`);
        }
        // The font's own `[class^=lab-] { display: inline-block }` loads after
        // Tailwind with the same weight, so a plain `hidden` on an icon does
        // nothing; it has to be `!hidden`.
        for (const [, classes] of template.matchAll(/class="([^"]*\blab-[^"]*)"/g)) {
            for (const name of classes.split(/\s+/).filter(name => /(^|:)hidden$/.test(name))) {
                assert.match(name, /(^|:)!hidden$/, `${name} on an icon: use !hidden`);
            }
        }
    }
});

test('the flash-sale badge never sits beside the heart, even in Bangla on a 320 px phone', async () => {
    // "ফ্ল্যাশ বিক্রয়" is about 84 px wide as a badge; the top of a 2-up card
    // has about 60 px left of the heart. The badge stacks above the discount
    // at the bottom-left, where the photo's full width is free.
    const [flash] = await renderCards([product({ flash_sale: true })]);
    assert.match(flash, /<div class="[^"]*\babsolute bottom-3 left-3\b[^"]*"[^>]*><span[^>]*>label\.flash_sale<\/span><span[^>]*>\s*-6%\s*<\/span><\/div>/);
    assert.doesNotMatch(flash, /top-3 left-3/);
});

test('the card being bought is disabled while checkout opens', async () => {
    const [busy, other] = await renderCards([product(), product({ id: 42, slug: 'other' })], { buying: 41 });
    assert.match(busy.match(buyNowButton)[0], disabledAttribute);
    assert.match(busy.match(addToCartButton)[0], disabledAttribute);
    assert.doesNotMatch(other.match(buyNowButton)[0], disabledAttribute);
});
