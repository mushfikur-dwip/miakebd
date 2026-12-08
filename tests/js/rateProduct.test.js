import { test } from 'node:test';
import assert from 'node:assert/strict';
import { loadVueComponent } from './helpers/loadVueComponent.js';

// Task 6: RateProductComponent - the shared star-row + photo-slot rating
// component later dropped into the order page, account overview, product
// page and the public /rate/{order}/{token} page.

const component = (path) => loadVueComponent(new URL('../../resources/js/components/' + path, import.meta.url));

/** data() the way Vue calls it: with $t on hand. */
const data = (sfc) => sfc.data.call({ $t: (key) => key });

/** Values built inside the component sandbox belong to another realm; compare them as plain data. */
const plain = (value) => JSON.parse(JSON.stringify(value));

/** Wires up the `existing` computed the way a real Vue instance would, since methods now read `this.existing`. */
const withExisting = (rate, ctx) => {
    Object.defineProperty(ctx, 'existing', { get: () => rate.computed.existing.call(ctx) });
    return ctx;
};

test('a fresh rating starts with no star and cannot be submitted', async () => {
    const rate = await component('frontend/components/RateProductComponent.vue');
    const ctx = withExisting(rate, { ...data(rate), review: null, $t: (k) => k, $emit() {} });

    assert.equal(ctx.star, 0);
    assert.equal(rate.computed.canSubmit.call(ctx), false);
    assert.equal(rate.computed.rated.call(ctx), false);
});

test('tapping a star opens the form and allows submitting', async () => {
    const rate = await component('frontend/components/RateProductComponent.vue');
    const ctx = withExisting(rate, { ...data(rate), ...rate.methods, review: null, $t: (k) => k, $emit() {} });

    ctx.pick(4);

    assert.equal(ctx.star, 4);
    assert.equal(ctx.open, true);
    assert.equal(rate.computed.canSubmit.call(ctx), true);
});

test('submitting without a star is refused locally', async () => {
    const rate = await component('frontend/components/RateProductComponent.vue');
    let called = 0;
    const ctx = withExisting(rate, { ...data(rate), ...rate.methods, review: null, product: { id: 7 }, save: () => { called++; return Promise.resolve(); }, $t: (k) => k, $emit() {} });

    await ctx.submit();

    assert.equal(called, 0);
    assert.deepEqual(plain(ctx.errors.star), ['message.choose_a_star']);
});

test('the form sends product, star, text and only newly chosen files', async () => {
    const rate = await component('frontend/components/RateProductComponent.vue');
    const ctx = withExisting(rate, { ...data(rate), ...rate.methods, review: null, product: { id: 7 }, $t: (k) => k, $emit() {} });
    ctx.pick(5);
    ctx.text = 'Glowing';
    ctx.files[0] = new File(['x'], 'a.png', { type: 'image/png' });
    ctx.files[1] = 'https://cdn/old.png';

    const fd = ctx.formData();

    assert.equal(fd.get('product_id'), '7');
    assert.equal(fd.get('star'), '5');
    assert.equal(fd.get('review'), 'Glowing');
    assert.equal(fd.getAll('images[]').length, 1);
});

test('a saved rating is announced and closes the form', async () => {
    const rate = await component('frontend/components/RateProductComponent.vue');
    const emitted = [];
    const ctx = withExisting(rate, {
        ...data(rate), ...rate.methods, review: null, product: { id: 7 }, $t: (k) => k,
        $emit: (name, payload) => emitted.push([name, payload]),
        save: () => Promise.resolve({ data: { data: { id: 3, star: 5 } } }),
    });
    ctx.pick(5);

    await ctx.submit();

    assert.deepEqual(plain(emitted), [['saved', { id: 3, star: 5 }]]);
    assert.equal(ctx.open, false);
    assert.equal(ctx.saved, true);
});

test('editing after a save updates the saved review instead of creating a new one', async () => {
    const rate = await component('frontend/components/RateProductComponent.vue');
    const calls = [];
    const ctx = {
        ...data(rate), ...rate.methods, review: null, product: { id: 7 }, $t: (k) => k, $emit() {},
        save: (form, review) => { calls.push(review); return Promise.resolve({ data: { data: { id: 3, star: 5, review: '' } } }); },
    };
    Object.defineProperty(ctx, 'existing', { get: () => rate.computed.existing.call(ctx) });
    ctx.pick(5);
    await ctx.submit();

    ctx.edit();
    ctx.pick(4);
    await ctx.submit();

    assert.equal(calls[0], null);
    assert.deepEqual(plain(calls[1]), { id: 3, star: 5, review: '' });
});

test('a failed save with no server response re-enables the form without throwing', async () => {
    const rate = await component('frontend/components/RateProductComponent.vue');
    const ctx = {
        ...data(rate), ...rate.methods, review: null, product: { id: 7 }, $t: (k) => k, $emit() {},
        save: () => Promise.reject(new Error('Network Error')),
    };
    Object.defineProperty(ctx, 'existing', { get: () => rate.computed.existing.call(ctx) });
    ctx.pick(3);

    await ctx.submit();

    assert.equal(ctx.saving, false);
    assert.deepEqual(plain(ctx.errors), {});
});

test('submit stays disabled while a chosen photo is still being prepared', async () => {
    const rate = await component('frontend/components/RateProductComponent.vue');
    const ctx = withExisting(rate, { ...data(rate), ...rate.methods, review: null, $t: (k) => k, $emit() {} });
    ctx.pick(5);

    ctx.pendingPhotos = 1;
    assert.equal(rate.computed.canSubmit.call(ctx), false);

    ctx.pendingPhotos = 0;
    assert.equal(rate.computed.canSubmit.call(ctx), true);
});

test('cancelling or leaving the page moves on the photo generation, so a late photo is dropped', async () => {
    const rate = await component('frontend/components/RateProductComponent.vue');
    const ctx = withExisting(rate, { ...data(rate), ...rate.methods, review: null, $t: (k) => k, $emit() {} });

    const before = ctx.photoGeneration;
    ctx.cancel();
    assert.notEqual(ctx.photoGeneration, before);

    const afterCancel = ctx.photoGeneration;
    rate.beforeUnmount.call(ctx);
    assert.notEqual(ctx.photoGeneration, afterCancel);
});

test('the write-review page no longer starts at one star', async () => {
    const review = await component('frontend/account/review/ProductReviewComponent.vue');
    assert.equal(data(review).activeRate, 0);
});
