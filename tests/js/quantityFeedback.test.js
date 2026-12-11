import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import { loadVueComponent } from './helpers/loadVueComponent.js';

// ux-motion-6: both quantity steppers were icon buttons whose only state change
// was a `hover:` colour - nothing at all on a phone - so a shopper tapping + to
// order three units saw nothing move under the thumb and the number change a
// beat later, tapped more, and overshot. The buttons now press, and the stepper
// gives the number one short pop when the value really changes.
const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');
const page = 'resources/js/components/frontend/product/ProductDetailsComponent.vue';
const cart = 'resources/js/components/frontend/checkout/cartList/CartListComponent.vue';

const steppers = source => [...source.matchAll(/class="lab-fill-circle-(?:minus|plus)[^"]*"/g)].map(match => match[0]);

test('all four stepper buttons press when tapped', async () => {
    for (const file of [page, cart]) {
        const buttons = steppers(await read(file));
        assert.equal(buttons.length, 2, `${file}: minus and plus`);
        for (const button of buttons) {
            assert.match(button, /\bactive:scale-90\b/, button);
            assert.match(button, /\btransition-transform\b/, button);
            assert.match(button, /\bduration-press\b/, button);
            assert.match(button, /\bease-out-soft\b/, button);
            // transition-all would have tweened colour and shadow as well.
            assert.doesNotMatch(button, /transition-all/, button);
        }
    }
});

test('the stepper box pops, not the input, so the caret is untouched', async () => {
    const pageSource = await read(page);
    assert.match(pageSource, /class="flex items-center gap-1 w-32 h-12 px-1 rounded-xl border border-line bg-white"\s*:class="bumped \? 'qty-pop' : ''"/);
    const cartSource = await read(cart);
    assert.match(cartSource, /class="flex items-center gap-1 w-28 p-1 rounded-full bg-cream"\s*:class="bumped === index \? 'qty-pop' : ''"/);
    for (const source of [pageSource, cartSource]) {
        assert.doesNotMatch(source, /<input[^>]*qty-pop/);
    }
});

test('app.css defines the pop, transform only, on the spring token', async () => {
    const css = await read('resources/css/app.css');
    assert.match(css, /\.storefront-shell \.qty-pop \{ animation: qty-pop 180ms var\(--ease-spring\); \}/);
    const frames = css.slice(css.indexOf('@keyframes qty-pop'));
    const block = frames.slice(0, frames.indexOf('\n}'));
    assert.match(block, /45% \{ transform: scale\(1\.18\); \}/);
    assert.doesNotMatch(block, /height|width|padding|margin/);
});

test('the pop fires when the number changes and not when it is already at the limit', async () => {
    for (const [name, path, isDetail] of [['product page', page, true], ['cart page', cart, false]]) {
        const component = await loadVueComponent(new URL(`../../${path}`, import.meta.url));
        const product = { quantity: 1, stock: 20, maximum_purchase_quantity: 0, price: 10, totalPrice: 10 };
        const context = {
            ...component.data(),
            ...component.methods,
            temp: product,
            $t: key => key,
            $store: { dispatch: (action, payload) => { product.quantity = payload.status; return Promise.resolve(); } },
        };
        assert.equal(context.bumped, null, `${name}: nothing pops before a tap`);

        if (isDetail) context.quantityIncrement(); else context.quantityIncrement(0, product);
        assert.equal(product.quantity, 2, name);
        assert.equal(context.bumped, isDetail ? true : 0, `${name}: the stepper pops`);

        // At the shelf's limit the number does not move, so nothing may pop.
        const stuck = { quantity: 2, stock: 2, maximum_purchase_quantity: 0, price: 10, totalPrice: 20 };
        const atLimit = { ...context, temp: stuck, bumped: null };
        if (isDetail) atLimit.quantityIncrement(); else atLimit.quantityIncrement(0, stuck);
        assert.equal(stuck.quantity, 2, name);
        assert.equal(atLimit.bumped, null, `${name}: no pop when the value is unchanged`);

        clearTimeout(context.bumpTimer);
    }
});
