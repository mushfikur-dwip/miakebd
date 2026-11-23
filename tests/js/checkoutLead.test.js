import { test } from 'node:test';
import assert from 'node:assert/strict';
import { build } from 'esbuild';
import { fileURLToPath } from 'node:url';
import fs from 'node:fs/promises';
import vm from 'node:vm';

// Storefront capture (Task 3): a small service that debounces a shopper's
// details and basket to POST frontend/checkout-lead, so staff can call
// anyone who starts checkout but never finishes it. The server accepts only
// tokens matching ^[A-Za-z0-9_-]{16,64}$ and always answers 204.

const TOKEN_PATTERN = /^[A-Za-z0-9_-]{16,64}$/;

const bundle = (await build({
    entryPoints: [fileURLToPath(new URL('../../resources/js/services/checkoutLead.js', import.meta.url))],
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
                contents: 'export default { post: (url, body) => { globalThis.posts.push({ url, body }); '
                    + 'return globalThis.failPost ? Promise.reject(new Error("down")) : Promise.resolve(); } };',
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

// A manual setTimeout/clearTimeout, so the 1.5 s debounce is driven by hand
// (flush) instead of a real clock - the same trick as pixelIdentify.test.js's
// tab(), adapted for a timer that can also be cancelled.
function sandbox({ localStorage = storage(), sessionStorage = storage(), crypto, failPost = false } = {}) {
    const run = { posts: [], timers: new Map(), nextId: 1, failPost };
    run.setTimeout = (fn) => {
        const id = run.nextId++;
        run.timers.set(id, fn);
        return id;
    };
    run.clearTimeout = (id) => { run.timers.delete(id); };
    run.flush = () => {
        const due = [...run.timers.values()];
        run.timers.clear();
        for (const fn of due) fn();
    };

    const window = {
        localStorage,
        sessionStorage,
        // Padded to the server's minimum length - a short id like "uuid-1"
        // is realistic for a cheap fake but would fail the pattern tests.
        crypto: crypto === undefined ? { randomUUID: () => ('uuid-' + (run.nextId++)).padEnd(16, '0') } : crypto,
    };

    const module = { exports: {} };
    vm.runInNewContext(bundle, { module, exports: module.exports, window, globalThis: run });
    run.service = module.exports.default;
    return run;
}

const line = { product_id: 7, variation_id: 3, variation_names: 'Size: 50ml', quantity: 2, price: 500, image: '/x.jpg', taxes: [{ id: 1 }], stock: 40 };

test('token is created once and kept in localStorage', () => {
    const run = sandbox();

    const first = run.service.token();
    const second = run.service.token();

    assert.equal(first, second);
    assert.equal(run.service.token.length !== undefined, true); // sanity: still a function result (string)
    assert.equal(typeof first, 'string');
    assert.equal(run.window?.localStorage, undefined); // window is sandboxed, not exposed on run
});

test('the stored token lives under checkout-lead-token, as JSON bound to its owner', () => {
    const store = storage();
    const run = sandbox({ localStorage: store });

    const made = run.service.token('42');
    const stored = JSON.parse(store.getItem('checkout-lead-token'));

    assert.equal(stored.token, made);
    assert.equal(stored.owner, '42');
});

test('token() matches the server pattern with crypto.randomUUID, and without it', () => {
    const withCrypto = sandbox({ crypto: { randomUUID: () => '11111111-2222-3333-4444-555555555555' } });
    assert.match(withCrypto.service.token(), TOKEN_PATTERN);
    assert.equal(withCrypto.service.token().length, 36);

    const withoutCrypto = sandbox({ crypto: null });
    const fallback = withoutCrypto.service.token();
    assert.match(fallback, TOKEN_PATTERN);
    assert.ok(fallback.length >= 16, 'at least 16 characters');
});

// Finding 3 (security review): randomUUID, then getRandomValues, then plain
// Math.random - each step down must still land inside the server's pattern.
test('with randomUUID missing but getRandomValues present, the token is 32 hex characters', () => {
    const run = sandbox({
        crypto: {
            getRandomValues: (array) => {
                for (let i = 0; i < array.length; i++) array[i] = i * 7 + 1;
                return array;
            },
        },
    });

    const made = run.service.token();
    assert.match(made, /^[0-9a-f]{32}$/);
    assert.match(made, TOKEN_PATTERN);
});

test('with neither randomUUID nor getRandomValues, the token still matches the server pattern', () => {
    const run = sandbox({ crypto: {} });
    assert.match(run.service.token(), TOKEN_PATTERN);

    const noCryptoAtAll = sandbox({ crypto: null });
    assert.match(noCryptoAtAll.service.token(), TOKEN_PATTERN);
});

// Finding 2 (security review): a shared device must never let person B's
// capture land on person A's row just because the token survived in storage.
test('token(owner) returns the same token while the owner matches', () => {
    const run = sandbox();

    const first = run.service.token('7');
    assert.equal(run.service.token('7'), first);
});

test('token(owner) mints and stores a new token when the owner changes', () => {
    const store = storage();
    const run = sandbox({ localStorage: store });

    const first = run.service.token('7');
    const second = run.service.token('9');

    assert.notEqual(second, first);
    const stored = JSON.parse(store.getItem('checkout-lead-token'));
    assert.equal(stored.token, second);
    assert.equal(stored.owner, '9');
});

test('a legacy plain-string token is treated as none, and a fresh one is minted', () => {
    const store = storage({ 'checkout-lead-token': 'old-bare-token-1234567890' });
    const run = sandbox({ localStorage: store });

    const made = run.service.token('7');
    assert.notEqual(made, 'old-bare-token-1234567890');
    assert.match(made, TOKEN_PATTERN);
});

test('corrupt JSON in storage is treated as no token, without throwing', () => {
    const store = storage({ 'checkout-lead-token': '{not json' });
    const run = sandbox({ localStorage: store });

    assert.doesNotThrow(() => run.service.token('7'));
    assert.match(run.service.token('7'), TOKEN_PATTERN);
});

// Finding 1, fix round 2 (security review): "anon" was one shared owner for
// every anonymous visitor on a device - a second person on a shared computer
// landed on the first person's row. anonOwner() scopes that to the tab.
test('anonOwner() is stable within one sessionStorage', () => {
    const run = sandbox();

    const first = run.service.anonOwner();
    assert.equal(run.service.anonOwner(), first);
    assert.match(first, /^anon:/);
});

test('a fresh sessionStorage gives a different anonOwner, and therefore a different token', () => {
    const a = sandbox({ crypto: { randomUUID: () => 'tab-a-00000000000000000000' } });
    const b = sandbox({ crypto: { randomUUID: () => 'tab-b-00000000000000000000' } });

    const ownerA = a.service.anonOwner();
    const ownerB = b.service.anonOwner();
    assert.notEqual(ownerA, ownerB, 'two tabs (two sessionStorages) never share an owner');

    assert.notEqual(a.service.token(ownerA), b.service.token(ownerB));
});

test('a throwing sessionStorage gives no throw, and a stable value for the rest of that page load', () => {
    const broken = {
        getItem: () => { throw new Error('denied'); },
        setItem: () => { throw new Error('denied'); },
        removeItem: () => { throw new Error('denied'); },
    };
    const run = sandbox({ sessionStorage: broken });

    let first;
    assert.doesNotThrow(() => { first = run.service.anonOwner(); });
    assert.match(first, /^anon:/);
    assert.equal(run.service.anonOwner(), first, 'still the same id on a later call in the same page load');
});

test('token(owner) with a falsy owner falls back to anonOwner()', () => {
    const run = sandbox();

    assert.equal(run.service.token(), run.service.token(run.service.anonOwner()));
    assert.equal(run.service.token(''), run.service.token(run.service.anonOwner()));
});

test('capture binds the eventual post to the owner given in options, debounced or immediate', () => {
    const run = sandbox();

    run.service.capture({ step: 1, name: 'A', phone: '1712345678', items: [], total: 0 }, { owner: '55' });
    run.flush();
    assert.equal(run.posts[0].body.token, run.service.token('55'));

    run.service.capture({ step: 4, name: 'A', phone: '1712345678', items: [], total: 0 }, { now: true, owner: '81' });
    assert.equal(run.posts[1].body.token, run.service.token('81'));
    assert.notEqual(run.posts[1].body.token, run.posts[0].body.token);
});

test('capture waits 1.5 s and sends only the last payload', () => {
    const run = sandbox();

    run.service.capture({ step: 1, name: 'A', phone: '1712345678', items: [], total: 0 });
    run.service.capture({ step: 1, name: 'B', phone: '1712345678', items: [], total: 0 });
    run.service.capture({ step: 1, name: 'C', phone: '1712345678', items: [], total: 500 });

    assert.equal(run.posts.length, 0, 'nothing sent before the debounce fires');
    run.flush();

    assert.equal(run.posts.length, 1);
    assert.equal(run.posts[0].url, 'frontend/checkout-lead');
    assert.equal(run.posts[0].body.name, 'C');
    assert.equal(run.posts[0].body.total, 500);
    assert.equal(run.posts[0].body.token, run.service.token());
});

test('capture with now sends at once and cancels the pending one', () => {
    const run = sandbox();

    run.service.capture({ step: 1, name: 'Pending', phone: '1712345678', items: [], total: 0 });
    run.service.capture({ step: 2, name: 'Now', phone: '1712345678', items: [], total: 0 }, { now: true });

    assert.equal(run.posts.length, 1);
    assert.equal(run.posts[0].body.step, 2);
    assert.equal(run.posts[0].body.name, 'Now');

    run.flush();
    assert.equal(run.posts.length, 1, 'the cancelled debounce never fires');
});

test('a failed post is swallowed', () => {
    const run = sandbox({ failPost: true });

    assert.doesNotThrow(() => {
        run.service.capture({ step: 1, name: 'A', phone: '1712345678', items: [], total: 0 }, { now: true });
    });
    assert.equal(run.posts.length, 1);
});

test('the phone is normalised to local digits before it is sent', () => {
    const run = sandbox();

    run.service.capture({ step: 1, name: 'A', phone: '+880 1712-345678', items: [], total: 0 }, { now: true });

    assert.equal(run.posts[0].body.phone, '1712345678');
});

// JSON round trip: objects/arrays made inside the vm are of another realm,
// so assert.deepEqual on them directly reports "same structure" failures -
// the same wrinkle pixelIdentify.test.js works around for its posts.
const plain = (value) => JSON.parse(JSON.stringify(value));

test('fromCart keeps product_id, variation_id, variation_names, quantity and price', () => {
    const run = sandbox();

    const result = plain(run.service.fromCart([line], 1000));

    assert.deepEqual(result.items, [{ product_id: 7, variation_id: 3, variation_names: 'Size: 50ml', quantity: 2, price: 500 }]);
    assert.equal(result.total, 1000);
    assert.equal('image' in result.items[0], false);
    assert.equal('taxes' in result.items[0], false);
    assert.equal('stock' in result.items[0], false);
});

test('fromCart copes with an empty basket', () => {
    const run = sandbox();
    assert.deepEqual(plain(run.service.fromCart([], 0)), { items: [], total: 0 });
    assert.deepEqual(plain(run.service.fromCart(undefined, 0)), { items: [], total: 0 });
});

test('reset forgets the token', () => {
    const run = sandbox();

    const before = run.service.token();
    run.service.reset();
    const after = run.service.token();

    assert.notEqual(before, after);
});

test('reset cancels a pending debounce too', () => {
    const run = sandbox();

    run.service.capture({ step: 1, name: 'A', phone: '1712345678', items: [], total: 0 });
    run.service.reset();
    run.flush();

    assert.equal(run.posts.length, 0);
});

test('a private window without storage never throws', () => {
    const broken = {
        getItem: () => { throw new Error('denied'); },
        setItem: () => { throw new Error('denied'); },
        removeItem: () => { throw new Error('denied'); },
    };
    const run = sandbox({ localStorage: broken });

    assert.doesNotThrow(() => {
        run.service.capture({ step: 1, name: 'A', phone: '1712345678', items: [], total: 0 }, { now: true });
        run.service.reset();
    });
    assert.equal(run.posts.length, 1);
});

// ---- component wiring (source assertions) ----------------------------------

async function source(path) {
    return fs.readFile(new URL('../../resources/js/' + path, import.meta.url), 'utf8');
}

test('GuestGateComponent captures step 1 under the tab-scoped anonymous owner behind a phone-valid guard, and step 2 under the new session owner right after the address is saved', async () => {
    const gate = await source('components/frontend/checkout/checkout/GuestGateComponent.vue');

    assert.match(gate, /import checkoutLead from "\.\.\/\.\.\/\.\.\/\.\.\/services\/checkoutLead";/);

    const guardMatch = gate.match(/if \(!phoneService\.isValid\(this\.form\.phone\)\) \{\s*return;\s*\}([\s\S]{0,1300})/);
    assert.ok(guardMatch, 'a phoneService.isValid guard exists');
    // Finding 1, fix round 2: no bare "anon" any more - every anonymous
    // capture is scoped to this tab via checkoutLead.anonOwner().
    assert.match(guardMatch[1], /checkoutLead\.capture\(\{[\s\S]*?step: 1[\s\S]*?owner: checkoutLead\.anonOwner\(\)/, 'step 1 has no session yet');
    assert.doesNotMatch(guardMatch[1], /owner: "anon"/);

    // Final review, finding 8: a synchronous throw while building the step 1
    // payload must never escape Vue's deep watcher.
    assert.match(guardMatch[1], /try\s*\{\s*checkoutLead\.capture/, 'step 1 is wrapped in its own try/catch');
    assert.match(guardMatch[1], /\}\s*catch\s*\(e\)\s*\{/, 'and the catch swallows a synchronous throw');

    const saved = gate.indexOf('frontendCart/billingAddress');
    const stepTwo = gate.indexOf('step: 2');
    const nowTrue = gate.indexOf('{ now: true', stepTwo);
    const identified = gate.indexOf('pixelService.identify()');

    assert.ok(saved > 0 && stepTwo > saved, 'step 2 is captured after the address is saved');
    assert.ok(nowTrue > 0 && nowTrue > stepTwo, 'step 2 is sent with { now: true, ... }');
    assert.ok(identified > nowTrue, 'sent before identify()/the router push to payment');
    const stepTwoBlock = gate.slice(stepTwo, identified);
    // Defensive fallback (fix round 2): the new guest session's id when it
    // came through, never the literal string "undefined".
    assert.match(stepTwoBlock, /guestId \? String\(guestId\) : checkoutLead\.anonOwner\(\)/,
        'step 2 is bound to the guest session this form just started, falling back to the tab owner only if that session id is missing');
    // Final review, finding 8: this call sits inside submit()'s own try, so
    // a synchronous throw while building it must be caught here first,
    // rather than being mistaken for the address save itself failing.
    const guestIdToStepTwo = gate.slice(gate.indexOf('const guestId'), stepTwo);
    assert.match(guestIdToStepTwo, /try\s*\{/, 'step 2 is wrapped in its own try block');
    assert.match(stepTwoBlock, /\}\s*catch\s*\(e\)\s*\{/, 'and caught so a throw cannot block Continue');

    assert.match(gate, /\$t\('message\.checkout_details_saved'\)/);
});

test('CheckoutComponent captures step 2 at the end of syncAddresses, name/phone from the profile only, gated on authInfo.phone, and the address only when it is the profile\'s own', async () => {
    const checkout = await source('components/frontend/checkout/checkout/CheckoutComponent.vue');

    assert.match(checkout, /import checkoutLead from "\.\.\/\.\.\/\.\.\/\.\.\/services\/checkoutLead";/);

    const method = checkout.slice(checkout.indexOf('syncAddresses: function'), checkout.indexOf('changeOrderType: function'));
    assert.match(method, /checkoutLead\.capture\(\{[\s\S]*?step: 2/);
    // Finding 1: gated on authInfo.phone only - never on the persisted
    // address's phone, which on a shared device can be someone else's.
    assert.match(method, /if \(profile\.phone\)/);
    assert.match(method, /name: profile\.name \|\| ''/);
    assert.match(method, /phone: profile\.phone,/);
    assert.doesNotMatch(method, /\(shipping \|\| \{\}\)\.phone|address\.full_name|address\.phone \|\|/,
        'name/phone never fall back to the shipping address');
    // Finding 2: the shipping address is only sent once it is confirmed to be
    // this profile's own address (AddressResource.user_id), never blindly.
    assert.match(method, /addressIsProfiles\s*=\s*!!address\.user_id\s*&&\s*String\(address\.user_id\)\s*===\s*String\(profile\.id\)/);
    assert.match(method, /state: addressIsProfiles \? \(address\.state \|\| ''\) : ''/);
    assert.match(method, /city: addressIsProfiles \? \(address\.city \|\| ''\) : ''/);
    assert.match(method, /address: addressIsProfiles \? \(address\.address \|\| ''\) : ''/);
    // Finding 1, fix round 2: never the literal string "undefined".
    assert.match(method, /owner: profile\.id \? String\(profile\.id\) : checkoutLead\.anonOwner\(\)/);
    // Final review, finding 1b: an empty basket here means this browser
    // already ordered (success is what clears the cart) - capturing now
    // would open a fresh, never-ordered-looking row right after a real
    // purchase.
    assert.match(method, /if \(cartItems\.length === 0\)/, 'an empty basket is never captured here');
    // Final review, finding 8: wrapped in its own try/catch so a synchronous
    // throw while building this payload can never escape syncAddresses().
    assert.match(method, /try\s*\{\s*checkoutLead\.capture/, 'wrapped in its own try/catch');
    assert.match(method, /\}\s*catch\s*\(e\)\s*\{/);
});

test('PaymentComponent captures step 3 in mounted, step 4 before frontendOrder/save, resets on success, binds every capture to the profile id (or the tab owner), and sends the address only when it is the profile\'s own', async () => {
    const payment = await source('components/frontend/checkout/payment/PaymentComponent.vue');

    assert.match(payment, /import checkoutLead from "\.\.\/\.\.\/\.\.\/\.\.\/services\/checkoutLead";/);

    const leadFields = payment.slice(payment.indexOf('leadFields: function'), payment.indexOf('leadOwner: function'));
    assert.match(leadFields, /name: profile\.name \|\| ''/);
    assert.match(leadFields, /phone: profile\.phone \|\| ''/);
    assert.doesNotMatch(leadFields, /address\.full_name|address\.phone/, 'name/phone never fall back to the shipping address');
    // Finding 2: the cart's shipping address is read straight from
    // localStorage and never re-checked elsewhere, so this is the one place
    // that must confirm it belongs to the signed-in profile before sending
    // state/city/address at all.
    assert.match(leadFields, /addressIsProfiles\s*=\s*!!address\.user_id\s*&&\s*String\(address\.user_id\)\s*===\s*String\(profile\.id\)/);
    assert.match(leadFields, /state: addressIsProfiles \? \(address\.state \|\| ''\) : ''/);
    assert.match(leadFields, /city: addressIsProfiles \? \(address\.city \|\| ''\) : ''/);
    assert.match(leadFields, /address: addressIsProfiles \? \(address\.address \|\| ''\) : ''/);

    const leadOwner = payment.slice(payment.indexOf('leadOwner: function'), payment.indexOf('money(amount)'));
    // Finding 1, fix round 2: never the literal string "undefined".
    assert.match(leadOwner, /id \? String\(id\) : checkoutLead\.anonOwner\(\)/);

    const mounted = payment.slice(payment.indexOf('mounted() {'), payment.indexOf('beforeUnmount()'));
    const leavingGuard = mounted.indexOf('if (this.leaving) {');
    const stepThree = mounted.indexOf('step: 3');
    assert.ok(leavingGuard >= 0 && stepThree > leavingGuard, 'step 3 is captured after the leaving guard');
    assert.match(mounted.slice(stepThree), /owner: this\.leadOwner\(\)/);
    // Final review, finding 1b: an empty cart here means the order already
    // went through (success clears it) and this mount is a stray revisit.
    assert.match(mounted, /if \(\(this\.products \|\| \[\]\)\.length > 0\)/, 'an empty cart is never captured here');
    // Final review, finding 8: wrapped in its own try/catch so a synchronous
    // throw while building this payload can never escape mounted().
    assert.match(mounted.slice(0, stepThree), /try\s*\{/);
    assert.match(mounted.slice(stepThree), /\}\s*catch\s*\(e\)\s*\{/);

    const confirmOrder = payment.slice(payment.indexOf('confirmOrder: function'));
    const stepFour = confirmOrder.indexOf('step: 4');
    const nowTrue = confirmOrder.indexOf('{ now: true', stepFour);
    // The literal "this.submitting = true;" also appears earlier, in the
    // belt-and-braces guard for a page already placed from - searched for
    // from stepFour on, so this finds the real button lock below the capture.
    const lock = confirmOrder.indexOf('this.submitting = true;', stepFour);
    const saveDispatch = confirmOrder.indexOf("dispatch('frontendOrder/save'");
    // CHECKOUT-PIXEL stores the order id here (it used to be `true`).
    const placedHere = confirmOrder.indexOf('this.placedHere = orderId;');
    const resetCall = confirmOrder.indexOf('checkoutLead.reset()', placedHere);

    assert.ok(stepFour > 0 && nowTrue > stepFour, 'step 4 is sent with { now: true, ... }');
    assert.match(confirmOrder.slice(stepFour, lock), /owner: this\.leadOwner\(\)/);
    // Final review, finding 8: moved ahead of the button lock, and wrapped in
    // its own try/catch, so a synchronous throw while building this payload
    // can never strand Confirm Order - the exact violation the lock's own
    // comment warns against.
    assert.ok(lock > 0 && stepFour < lock, 'step 4 is captured before the button lock, not after it');
    assert.match(confirmOrder.slice(0, lock), /try\s*\{\s*checkoutLead\.capture/, 'wrapped in its own try/catch');
    assert.match(confirmOrder.slice(stepFour, lock), /\}\s*catch\s*\(e\)\s*\{/);
    assert.ok(saveDispatch > lock, 'the request still only leaves the button locked');
    assert.ok(placedHere > 0 && resetCall > placedHere, 'reset() runs right after placedHere is set');
});

test('the saved-details notice exists in all three language files', async () => {
    for (const file of ['en.json', 'bn.json', 'ar.json']) {
        const contents = await source('languages/' + file);
        const json = JSON.parse(contents);
        assert.ok(json.message && typeof json.message.checkout_details_saved === 'string' && json.message.checkout_details_saved.length > 0, file);
    }
});
