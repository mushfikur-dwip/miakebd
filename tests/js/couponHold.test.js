import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import { loadVueComponent } from './helpers/loadVueComponent.js';
import couponHold from '../../resources/js/composables/couponHold.js';

// ux-funnel-3, leftover from the review: a visitor with no session who typed a
// code on the CART step was told "create yours below in one click" - there is no
// account panel on that step - and the code itself lived in the component's own
// data, so it was gone by the time the address step mounted and the one-click
// account appeared. The code is now held for the SPA session (in memory, never
// in localStorage), offered again on the next step, and applied the moment the
// account exists; the note says only what is true on both steps.
const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');
const extra = 'resources/js/components/frontend/checkout/ExtraComponent.vue';

test('the hold keeps one code in memory and gives it back once', () => {
    couponHold.release();
    assert.equal(couponHold.held(), null, 'nothing held to start with');
    couponHold.hold('EID10');
    assert.equal(couponHold.held(), 'EID10');
    couponHold.hold('  SPRING  ');
    assert.equal(couponHold.held(), 'SPRING', 'trimmed, and the newest code wins');
    couponHold.hold('');
    assert.equal(couponHold.held(), null, 'an empty code clears it');
    couponHold.release();
    assert.equal(couponHold.held(), null);
});

test('nothing of the hold is written to localStorage', async () => {
    const source = (await read('resources/js/composables/couponHold.js'))
        .replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/.*$/gm, '');
    assert.doesNotMatch(source, /localStorage|sessionStorage|document\.cookie/);
    // frontendCart is a persisted module (store/index.js), so the code
    // deliberately does not live there.
    const store = await read('resources/js/store/index.js');
    assert.match(store, /paths: \["auth", "globalState", "frontendCart", "posCart"\]/);
});

test('a code typed without a session survives the step the shopper leaves', async () => {
    const component = await loadVueComponent(new URL(`../../${extra}`, import.meta.url));
    couponHold.release();

    // Cart step: no session at all, so Apply sends nothing and holds the code.
    const cartStep = {
        ...component.data(),
        ...component.methods,
        needsAccount: true,
        hasCoupon: false,
        code: 'EID10',
        $nextTick: fn => fn(),
        $refs: {},
        $t: key => key,
        $store: { dispatch: () => Promise.resolve() },
    };
    cartStep.applyCoupon();
    assert.equal(cartStep.pendingCode, 'EID10', 'the note can name the code');
    assert.equal(couponHold.held(), 'EID10', 'and it outlives this component');

    // Address step: a fresh ExtraComponent, and the code is offered again.
    const addressStep = {
        ...component.data(),
        ...component.methods,
        needsAccount: true,
        hasCoupon: false,
        $t: key => key,
        $store: { dispatch: () => Promise.resolve() },
    };
    assert.equal(addressStep.pendingCode, null, 'a new instance starts empty');
    component.mounted.call(addressStep);
    assert.equal(addressStep.pendingCode, 'EID10', 'the held code is picked up on mount');

    // The account now exists: the watcher applies it and the hold is done.
    const applied = [];
    addressStep.needsAccount = false;
    addressStep.$store = {
        dispatch: (action, payload) => {
            applied.push([action, payload]);
            return Promise.resolve({ data: { data: { code: 'EID10' } } });
        },
    };
    addressStep.subtotal = 1200;
    component.watch.needsAccount.call(addressStep, false, true);
    assert.equal(addressStep.code, 'EID10');
    // Built inside the vm realm, so compared field by field.
    assert.equal(applied[0][0], 'frontendCoupon/checking');
    assert.equal(applied[0][1].total, 1200);
    assert.equal(applied[0][1].code, 'EID10');
    assert.equal(couponHold.held(), null, 'used, so nothing is held any more');

    couponHold.release();
});

test('removing a coupon lets go of the held code too', async () => {
    const component = await loadVueComponent(new URL(`../../${extra}`, import.meta.url));
    couponHold.hold('EID10');
    const context = {
        ...component.data(),
        ...component.methods,
        $t: key => key,
        $store: { dispatch: () => Promise.resolve() },
    };
    await context.destroyCoupon();
    assert.equal(couponHold.held(), null);
});

test('the note says only what is true on both checkout steps', async () => {
    const [en, bn, ar] = await Promise.all([
        read('resources/js/languages/en.json').then(JSON.parse),
        read('resources/js/languages/bn.json').then(JSON.parse),
        read('resources/js/languages/ar.json').then(JSON.parse),
    ]);
    const note = en.message.coupon_after_account;
    assert.match(note, /\{code\}/);
    // There is no panel "below" on the cart step.
    assert.doesNotMatch(note, /below/i);
    for (const [locale, bundle] of [['bn', bn], ['ar', ar]]) {
        const text = bundle.message.coupon_after_account;
        assert.ok(typeof text === 'string' && text.trim() !== '', `missing in ${locale}`);
        assert.match(text, /\{code\}/, `${locale} names the code`);
        assert.doesNotMatch(text.replace('{code}', ''), /[A-Za-z]{4}/, `${locale} is really translated`);
    }
    // "নিচে" / "أدناه" ("below") are gone from the Bangla and Arabic too.
    assert.doesNotMatch(bn.message.coupon_after_account, /নিচে/);
    assert.doesNotMatch(ar.message.coupon_after_account, /أدناه/);
});
