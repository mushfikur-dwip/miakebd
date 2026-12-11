import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import { loadStoreModule, storeContext } from './helpers/loadStoreModule.js';
import * as cardCartLineModule from '../../resources/js/services/cardCartLine.js';

// What a card puts in the cart. It used to substitute stock 100 and purchase
// limit 999 for anything the listing had not loaded, and the cart then enforced
// those invented numbers - so 40 units of a product with 2 in stock were
// accepted everywhere and refused only by the server at Confirm Order.
const file = new URL('../../resources/js/components/frontend/components/ProductListComponent.vue', import.meta.url);
const { descriptor } = parse(await fs.readFile(file, 'utf8'));
const script = { exports: {} };
vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs' })).code, {
    module: script, exports: script.exports,
    setTimeout: () => 0,
    // The line itself lives in services/cardCartLine.js (shared with the
    // mascot's cards); the card must still hand it over unchanged.
    require: (name) => name === 'vue' ? Vue : (name.endsWith('/cardCartLine') ? cardCartLineModule : {}),
});
const card = { ...script.exports.default.methods };
const { frontendCart } = await loadStoreModule(new URL('../../resources/js/store/modules/frontend/frontendCart.js', import.meta.url));

const product = (extra = {}) => ({
    id: 41, name: 'Body lotion', slug: 'body-lotion', cover: '/lotion.jpg', sku: '1234',
    is_offer: false, flat_price: 800, taxes: [], shipping: {},
    ...extra,
});

test('a listing that did not load stock or a limit sends neither, instead of 100 and 999', () => {
    const line = card.cartLine(product({ stock: null, maximum_purchase_quantity: null }));

    assert.equal(line.stock, null);
    assert.ok(!(Number(line.maximum_purchase_quantity) > 0), 'no invented purchase limit');
});

test('a real stock figure and purchase limit are passed through', () => {
    const line = card.cartLine(product({ stock: 2, maximum_purchase_quantity: 5 }));

    assert.equal(line.stock, 2);
    assert.equal(Number(line.maximum_purchase_quantity), 5);
});

test('an untracked product can still be added and is not capped', async () => {
    const context = storeContext(frontendCart, { frontendSetting: { lists: {} }, frontendOrderArea: { lists: [] } });
    const line = card.cartLine(product({ stock: null, maximum_purchase_quantity: null }));

    await context.dispatch('lists', { ...line, quantity: 3 });

    assert.equal(context.state.lists.length, 1);
    assert.equal(context.state.lists[0].quantity, 3);
});

test('a product the shop has run out of is refused by the cart', async () => {
    const context = storeContext(frontendCart, { frontendSetting: { lists: {} }, frontendOrderArea: { lists: [] } });

    await assert.rejects(
        context.dispatch('lists', card.cartLine(product({ stock: 0, maximum_purchase_quantity: 3 }))),
        { message: 'stockOut' },
    );
});

test('the cart holds a line already only when product, variation and price source all match', () => {
    const { lineInCart } = cardCartLineModule;
    const line = { product_id: 7, variation_id: 0, price_source: 'catalogue' };

    assert.equal(lineInCart([{ product_id: 7, variation_id: 0, price_source: 'catalogue' }], line), true);
    assert.equal(lineInCart([{ product_id: 7 }], line), true, 'an old cart line without the two fields is the plain product');
    assert.equal(lineInCart([{ product_id: 7, variation_id: 3, price_source: 'catalogue' }], line), false, 'a chosen size is another line');
    assert.equal(lineInCart([{ product_id: 7, variation_id: 0, price_source: 'campaign' }], line), false, 'a campaign price is another line');
    assert.equal(lineInCart([{ product_id: 8, variation_id: 0, price_source: 'catalogue' }], line), false);
    assert.equal(lineInCart(undefined, line), false);
});
