import { test } from 'node:test';
import assert from 'node:assert/strict';
import { build } from 'esbuild';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

// A tap is answered first and reported second (2026-11-12).
//
// "Add to Cart" and the heart used to tell Meta and TikTok about the tap
// inside the tap itself: fbq('track') and ttq.track() build and send their
// events there and then, and on a phone-speed CPU that was about 60 ms of the
// tap before the basket could show its new count. The report now goes out
// once the tap has been painted - same event, same id, same server copy, one
// frame later. Everything that is not a tap on a product (page views, the
// product page, checkout, payment, the purchase) is still sent at once.

const bundle = (await build({
    entryPoints: [fileURLToPath(new URL('../../resources/js/services/pixelService.js', import.meta.url))],
    bundle: true,
    platform: 'node',
    format: 'cjs',
    write: false,
    logLevel: 'silent',
    plugins: [{
        name: 'axios-recorder',
        setup(builder) {
            builder.onResolve({ filter: /^axios$/ }, () => ({ path: 'axios', namespace: 'stub' }));
            builder.onLoad({ filter: /.*/, namespace: 'stub' }, () => ({
                contents: 'export default { post: (url, body) => { globalThis.posts.push({ url, body }); return Promise.resolve(globalThis.serverResponse); } };',
                loader: 'js',
            }));
        },
    }],
})).outputFiles[0].text;

// A browser tab: the two pixels, the page address, and the frames and timers
// the service may wait for.
function tab({ frames = true, timers = true } = {}) {
    const run = { posts: [], fbq: [], ttq: [], waitingForFrame: [], waiting: [] };

    if (frames) run.requestAnimationFrame = (fn) => { run.waitingForFrame.push(fn); return run.waitingForFrame.length; };
    if (timers) run.setTimeout = (fn, ms = 0) => { run.waiting.push({ fn, ms }); return run.waiting.length; };

    const window = {
        __BOOT_PIXEL__: { id: '1234567890123456', currency: 'BDT', content_id: 'id' },
        fbq: (...args) => run.fbq.push(args),
        ttq: { track: (...args) => run.ttq.push(args) },
        crypto: { randomUUID: () => 'event-' + (++run.ids) },
        location: { href: 'https://suglow.com/product/serum' },
        sessionStorage: { getItem: () => null, setItem: () => {} },
        localStorage: { getItem: () => null, setItem: () => {} },
    };
    run.ids = 0;
    run.window = window;

    const module = { exports: {} };
    vm.runInNewContext(bundle, { module, exports: module.exports, window, globalThis: run, posts: run.posts });
    run.service = module.exports.default;

    // Timers that have waited `ms` or less fall due.
    run.passes = (ms) => {
        const due = run.waiting.filter((timer) => timer.ms <= ms);
        run.waiting = run.waiting.filter((timer) => timer.ms > ms);
        for (const timer of due) timer.fn();
    };
    // The browser draws a frame: what waited for it runs, then what that queued "for right after".
    run.paints = () => {
        for (const fn of run.waitingForFrame.splice(0)) fn();
        run.passes(0);
    };
    run.said = () => ({ meta: run.fbq.length, tiktok: run.ttq.length, server: run.posts.length });

    return run;
}

const serum = { id: 7, sku: 'SERUM1', flat_price: 500 };
const nothing = { meta: 0, tiktok: 0, server: 0 };
const once = { meta: 1, tiktok: 1, server: 1 };

test('variant checkout and payment share the parent SKU and the chosen variant value', () => {
    const run = tab();
    run.window.__BOOT_PIXEL__.content_id = 'sku';
    const lines = [{ product_id: 7, variation_id: 23, sku: 'LARGE', product_sku: 'SERUM1', quantity: 2, price: 850 }];
    run.service.initiateCheckout(lines);
    run.service.addPaymentInfo(lines);
    for (const [, , params] of run.fbq) {
        assert.equal(params.content_ids[0], 'SERUM1');
        assert.equal(params.contents[0].item_price, 850);
        assert.equal(params.value, 1700);
    }
    for (const { body } of run.posts) {
        assert.equal(body.contents[0].variation_id, 23);
        assert.equal(body.contents[0].quantity, 2);
        assert.equal(body.contents[0].item_price, undefined);
    }
});

test('a persisted variant without its parent SKU uses the server catalogue response', async () => {
    const run = tab();
    run.window.__BOOT_PIXEL__.content_id = 'sku';
    run.serverResponse = { data: { contents: [{ id: 'SERUM1', quantity: 2, item_price: 850 }] } };
    run.service.initiateCheckout([{ product_id: 7, variation_id: 23, sku: 'LARGE', quantity: 2, price: 850 }]);
    await new Promise(setImmediate);
    assert.equal(run.posts.length, 1);
    assert.equal(run.posts[0].body.resolve_catalogue, true);
    assert.equal(run.fbq.length, 1);
    assert.equal(run.fbq[0][2].content_ids[0], 'SERUM1');
    assert.equal(run.fbq[0][3].eventID, run.posts[0].body.event_id);
});

test('adding to the cart tells the pixels nothing until the tap has been painted', () => {
    const run = tab();

    run.service.addToCart(serum, 2);
    assert.deepEqual(run.said(), nothing, 'the tap itself reports nothing');

    run.paints();
    assert.deepEqual(run.said(), once);

    const [, event, params, options] = run.fbq[0];
    assert.equal(event, 'AddToCart');
    assert.equal(params.value, 1000);
    assert.equal(params.currency, 'BDT');
    assert.equal(JSON.stringify(params.contents), JSON.stringify([{ id: '7', quantity: 2, item_price: 500 }]));

    // One event, three copies, one id.
    assert.equal(run.ttq[0][0], 'AddToCart');
    assert.equal(run.ttq[0][2].event_id, options.eventID);
    assert.equal(run.posts[0].url, 'frontend/track');
    assert.equal(run.posts[0].body.event, 'AddToCart');
    assert.equal(run.posts[0].body.event_id, options.eventID);
    assert.equal(run.posts[0].body.product_id, 7);
    assert.equal(run.posts[0].body.quantity, 2);
});

test('the heart on a product waits for the paint too', () => {
    const run = tab();

    run.service.addToWishlist(serum);
    assert.deepEqual(run.said(), nothing);

    run.paints();
    assert.deepEqual(run.said(), once);
    assert.equal(run.fbq[0][1], 'AddToWishlist');
    assert.equal(run.posts[0].body.event, 'AddToWishlist');
    assert.equal(run.posts[0].body.event_id, run.fbq[0][3].eventID);
});

test('"Buy now" has moved to the checkout by then: the server copy still names the page that was tapped', () => {
    const run = tab();

    run.service.addToCart(serum, 1);
    run.window.location.href = 'https://suglow.com/checkout/checkout';
    run.paints();

    assert.equal(run.posts[0].body.source_url, 'https://suglow.com/product/serum');
});

test('a tab that draws no frame still reports the tap, and only once', () => {
    const run = tab();

    run.service.addToCart(serum, 1);
    run.passes(299);
    assert.deepEqual(run.said(), nothing, 'the frame is given a moment');

    run.passes(300);
    assert.deepEqual(run.said(), once, 'no frame came: reported anyway');

    run.paints();
    assert.deepEqual(run.said(), once, 'a frame that turns up late adds nothing');
});

test('reported once when the frame comes first', () => {
    const run = tab();

    run.service.addToCart(serum, 1);
    run.paints();
    run.passes(300);

    assert.deepEqual(run.said(), once);
});

test('two taps are two events, each with its own id', () => {
    const run = tab();

    run.service.addToCart(serum, 1);
    run.service.addToCart({ id: 9, flat_price: 300 }, 1);
    run.paints();

    assert.equal(run.fbq.length, 2);
    assert.notEqual(run.fbq[0][3].eventID, run.fbq[1][3].eventID);
    assert.deepEqual(run.posts.map((post) => post.body.product_id), [7, 9]);
});

test('where there is nothing to wait for, the tap is reported there and then', () => {
    const run = tab({ frames: false, timers: false });

    run.service.addToCart(serum, 1);

    assert.deepEqual(run.said(), once);
});

test('everything that is not a tap on a product is still said at once', () => {
    const lines = [{ product_id: 7, sku: 'SERUM1', quantity: 1, price: 500 }];

    const view = tab();
    view.service.viewContent(serum);
    assert.deepEqual(view.said(), once, 'a product page');

    const screen = tab();
    screen.service.pageView();
    assert.equal(screen.fbq.length, 1, 'a page view');

    const checkout = tab();
    checkout.service.initiateCheckout(lines, 500);
    assert.deepEqual(checkout.said(), once, 'reaching the checkout');

    // Confirm on the payment step: the page may be leaving for the gateway.
    const payment = tab();
    payment.service.addPaymentInfo(lines, 500);
    assert.deepEqual(payment.said(), once, 'confirming the payment');

    const receipt = tab();
    receipt.service.purchase({ id: 31, purchase_confirmed: true, total_amount_price: 500, order_products: lines });
    assert.equal(receipt.fbq.length, 1, 'the purchase');
    assert.equal(receipt.fbq[0][1], 'Purchase');
});
