import { test } from 'node:test';
import assert from 'node:assert/strict';
import { build } from 'esbuild';
import { fileURLToPath } from 'node:url';
import fs from 'node:fs/promises';
import vm from 'node:vm';

// A guest's InitiateCheckout fires as the checkout opens, before the guest
// form has asked who they are; the server holds its copy (and AddToCart's)
// and pixelService.identify() names them once the form is done, so they reach
// Meta and TikTok with the customer in them - see App\Support\AnonymousEventHold.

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
                contents: 'export default { post: (url, body) => { globalThis.posts.push({ url, body }); return Promise.resolve(); } };',
                loader: 'js',
            }));
        },
    }],
})).outputFiles[0].text;

function storage(initial = {}) {
    const data = new Map(Object.entries(initial));
    return {
        getItem: (key) => (data.has(key) ? data.get(key) : null),
        setItem: (key, value) => data.set(key, String(value)),
        removeItem: (key) => data.delete(key),
    };
}

function tab({ session = storage(), pixel = true } = {}) {
    const run = { posts: [], fbq: [], ttq: [], ids: 0, waiting: [] };
    run.setTimeout = (fn) => { run.waiting.push(fn); return run.waiting.length; };

    const window = {
        __BOOT_PIXEL__: pixel ? { id: '1234567890123456', currency: 'BDT', content_id: 'id' } : null,
        fbq: (...args) => run.fbq.push(args),
        ttq: pixel ? { track: (...args) => run.ttq.push(args) } : undefined,
        crypto: { randomUUID: () => 'event-' + (++run.ids) },
        location: { href: 'https://suglow.com/checkout' },
        sessionStorage: session,
        localStorage: storage(),
    };

    const module = { exports: {} };
    vm.runInNewContext(bundle, { module, exports: module.exports, window, globalThis: run, posts: run.posts });
    run.service = module.exports.default;
    run.flush = () => { for (const fn of run.waiting.splice(0)) fn(); };
    // JSON round trip: arrays made inside the vm are of another realm.
    run.identified = () => JSON.parse(JSON.stringify(run.posts.filter((post) => post.url === 'frontend/track/identify')));

    return run;
}

const basket = [{ product_id: 7, sku: 'SERUM1', quantity: 2, price: 500 }];

test('the checkout event is named once the guest form is done, under the id the browser used', () => {
    const run = tab();

    run.service.initiateCheckout(basket, 1000);
    const checkoutId = run.fbq[0][3].eventID;
    assert.equal(run.posts[0].body.event_id, checkoutId);

    run.service.identify();

    assert.deepEqual(run.identified(), [{ url: 'frontend/track/identify', body: { event_ids: [checkoutId] } }]);
});

test('a basket tap before the checkout is named too', () => {
    const run = tab();

    run.service.addToCart({ id: 7, sku: 'SERUM1', flat_price: 500 }, 1);
    run.flush();
    run.service.initiateCheckout(basket, 1000);
    run.service.identify();

    assert.deepEqual(run.identified()[0].body.event_ids, ['event-1', 'event-2']);
});

test('each event is named once: a second sign-in sends nothing', () => {
    const run = tab();

    run.service.initiateCheckout(basket, 1000);
    run.service.identify();
    run.service.identify();

    assert.equal(run.identified().length, 1);
});

test('nothing to name, nothing sent', () => {
    const run = tab();

    run.service.identify();

    assert.equal(run.posts.length, 0);
});

test('events older than the server holds them are not named', () => {
    const old = JSON.stringify([{ id: 'event-old', at: Date.now() - 16 * 60 * 1000 }]);
    const run = tab({ session: storage({ 'pixel-anonymous-events': old }) });

    run.service.identify();

    assert.equal(run.posts.length, 0);
});

test('a private window without storage loses only the naming, never the page', () => {
    const broken = {
        getItem: () => { throw new Error('denied'); },
        setItem: () => { throw new Error('denied'); },
        removeItem: () => { throw new Error('denied'); },
    };
    const run = tab({ session: broken });

    assert.doesNotThrow(() => {
        run.service.initiateCheckout(basket, 1000);
        run.service.identify();
    });
    assert.equal(run.identified().length, 0);
});

test('with no pixel set up there is nothing to name', () => {
    const run = tab({ pixel: false });

    run.service.initiateCheckout(basket, 1000);
    run.service.identify();

    assert.equal(run.posts.length, 0);
});

async function source(path) {
    return fs.readFile(new URL('../../resources/js/' + path, import.meta.url), 'utf8');
}

test('the guest form names the events after its address is saved, before payment', async () => {
    const gate = await source('components/frontend/checkout/checkout/GuestGateComponent.vue');

    const saved = gate.indexOf('frontendCart/billingAddress');
    const named = gate.indexOf('pixelService.identify()');
    const payment = gate.indexOf('frontend.checkout.payment');

    assert.ok(saved > 0 && named > saved && payment > named, 'address saved -> identify -> payment');
    assert.match(gate, /import pixelService from "..\/..\/..\/..\/services\/pixelService";/);
});

test('signing in names them as well', async () => {
    const auth = await source('store/modules/auth.js');

    for (const endpoint of ['auth/login"', 'auth/login/otp"', 'auth/signup/login-verify"']) {
        const call = auth.indexOf(endpoint);
        const next = auth.slice(call, auth.indexOf('.catch(', call));
        assert.match(next, /context\.commit\("authLogin", res\.data\);\s*(\/\/[^\n]*\s*)*pixelService\.identify\(\);/, endpoint);
    }
    // A staff sign-in waiting for its code has signed nobody in yet.
    const login = auth.slice(auth.indexOf('"auth/login"'), auth.indexOf('loginOtp:'));
    assert.match(login, /if \(!res\.data\.mfa_required\) \{[^}]*pixelService\.identify\(\);/);
});
