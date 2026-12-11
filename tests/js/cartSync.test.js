import { test } from 'node:test';
import assert from 'node:assert/strict';
import { loadStoreModule, storeContext } from './helpers/loadStoreModule.js';

// The cart is kept in localStorage, so a line can sit there for days while the
// admin edits a price or a campaign window closes. The server recomputes every
// line and refuses the order ("prices have changed"), which used to leave the
// shopper with a cart that could never be checked out again. frontendCart/sync
// re-reads each line from the product endpoint the product page already calls.
const requests = [];
const warnings = [];
let answer = () => Promise.resolve({ data: { data: {} } });
const { frontendCart } = await loadStoreModule(
    new URL('../../resources/js/store/modules/frontend/frontendCart.js', import.meta.url),
    {
        axios: { get: (url) => { requests.push(url); return answer(url); } },
        alertService: { warning: (message) => warnings.push(message), error: (message) => warnings.push(message) },
    },
);

const line = (overrides = {}) => ({
    name: 'Night cream',
    slug: 'night-cream',
    product_id: 7,
    variation_id: 0,
    price: 1200,
    old_price: 1200,
    discount: 0,
    quantity: 2,
    stock: 20,
    maximum_purchase_quantity: 10,
    taxes: [],
    shipping: {},
    ...overrides,
});

const product = (overrides = {}) => ({
    id: 7,
    price: 1400,
    old_price: 1600,
    discount: 0,
    stock: 20,
    maximum_purchase_quantity: 10,
    ...overrides,
});

function cart() {
    requests.length = 0;
    warnings.length = 0;
    answer = () => Promise.resolve({ data: { data: product() } });
    return storeContext(frontendCart, {
        frontendSetting: { lists: {} },
        frontendOrderArea: { lists: [] },
    });
}

test('a cart saved before a price change is re-priced from the catalogue', async () => {
    const context = cart();
    await context.dispatch('lists', line());
    assert.equal(context.state.subtotal, 2400);

    await context.dispatch('sync');

    assert.deepEqual(requests, ['frontend/product/show/night-cream']);
    assert.equal(context.state.lists[0].price, 1400);
    assert.equal(context.state.lists[0].old_price, 1600);
    assert.equal(context.state.subtotal, 2800);
    assert.equal(warnings.length, 1);
});

test('campaign lines and lines saved without a slug are left exactly as they are', async () => {
    const context = cart();
    await context.dispatch('lists', line({ price_source: 'campaign:2', campaign_id: 2 }));
    await context.dispatch('lists', line({ product_id: 9, slug: undefined }));

    await context.dispatch('sync');

    assert.deepEqual(requests, []);
    assert.equal(context.state.lists[0].price, 1200);
    assert.equal(context.state.lists[1].price, 1200);
    assert.equal(warnings.length, 0);
});

test('a line that can no longer be bought is flagged rather than dropped', async () => {
    const context = cart();
    await context.dispatch('lists', line());
    answer = () => Promise.resolve({ data: { data: product({ price: 1200, old_price: 1200, stock: 0 }) } });

    await context.dispatch('sync');

    assert.equal(context.state.lists.length, 1);
    assert.equal(context.state.lists[0].unavailable, true);
    assert.equal(warnings.length, 1);
});

test('a line above what is left in stock is reduced instead of being refused at checkout', async () => {
    const context = cart();
    await context.dispatch('lists', line({ quantity: 5 }));
    answer = () => Promise.resolve({ data: { data: product({ price: 1200, old_price: 1200, stock: 2 }) } });

    await context.dispatch('sync');

    assert.equal(context.state.lists[0].quantity, 2);
    assert.equal(context.state.lists[0].unavailable, undefined);
    assert.equal(context.state.subtotal, 2400);
});

test('a failed lookup changes nothing and never clears the cart', async () => {
    const context = cart();
    await context.dispatch('lists', line());
    answer = () => Promise.reject(new Error('Network Error'));

    await context.dispatch('sync');

    assert.equal(context.state.lists.length, 1);
    assert.equal(context.state.lists[0].price, 1200);
    assert.equal(context.state.subtotal, 2400);
    assert.equal(warnings.length, 0);
});
