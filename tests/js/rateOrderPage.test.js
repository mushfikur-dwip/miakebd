import { test } from 'node:test';
import assert from 'node:assert/strict';
import { loadVueComponent } from './helpers/loadVueComponent.js';

// Task 8: RateOrderComponent - the public /rate/{order}/{token} page a
// reminder SMS links to. No login: the signed token is the only authority,
// since a guest checkout customer cannot sign in at all.

const component = (path) => loadVueComponent(new URL('../../resources/js/components/' + path, import.meta.url));

/** data() the way Vue calls it: with $t on hand. */
const data = (sfc) => sfc.data.call({ $t: (key) => key });

/** Values built inside the component sandbox belong to another realm; compare them as plain data. */
const plain = (value) => JSON.parse(JSON.stringify(value));

test('a valid link shows the order and its products', async () => {
    const page = await component('frontend/rate/RateOrderComponent.vue');
    const order = { order_serial_no: 'SN1', first_name: 'Rima', products: [{ product_id: 7, name: 'Serum', slug: 'serum', image: 'x.png', my_review: null }] };
    const calls = [];
    const ctx = {
        ...data(page), ...page.methods, $t: (k) => k,
        $route: { params: { order: '12', token: 'abc' } },
        $store: { dispatch: (action, payload) => { calls.push([action, payload]); return Promise.resolve({ data: { data: order } }); } },
    };

    await ctx.load();

    assert.equal(ctx.state, 'ready');
    assert.deepEqual(plain(ctx.order), order);
    assert.deepEqual(plain(calls[0]), ['frontendProductReview/rateLinkShow', { order: '12', token: 'abc' }]);
});

test('an expired or wrong link shows the expired message', async () => {
    const page = await component('frontend/rate/RateOrderComponent.vue');
    const ctx = {
        ...data(page), ...page.methods, $t: (k) => k,
        $route: { params: { order: '12', token: 'nope' } },
        $store: { dispatch: () => Promise.reject({ response: { status: 404 } }) },
    };

    await ctx.load();

    assert.equal(ctx.state, 'expired');
});

test('saving through the page posts to the link with the route params', async () => {
    const page = await component('frontend/rate/RateOrderComponent.vue');
    const calls = [];
    const ctx = {
        ...data(page), ...page.methods, $t: (k) => k,
        $route: { params: { order: '12', token: 'abc' } },
        $store: { dispatch: (action, payload) => { calls.push([action, payload]); return Promise.resolve({ data: { data: { id: 3 } } }); } },
    };
    const form = new FormData();

    await ctx.saveFor({ product_id: 7 })(form);

    assert.equal(calls[0][0], 'frontendProductReview/rateLinkSave');
    assert.equal(calls[0][1].order, '12');
    assert.equal(calls[0][1].token, 'abc');
    assert.equal(calls[0][1].form, form);
});
