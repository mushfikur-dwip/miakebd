import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import { parse } from '@vue/compiler-sfc';

async function sfc(path) {
    const source = await fs.readFile(new URL('../../resources/js/components/' + path, import.meta.url), 'utf8');
    const { descriptor, errors } = parse(source);
    assert.deepEqual(errors, []);
    return descriptor;
}

// The "I have read and agree to About us, Legal" tick is asked when an account
// is created, not on every order (2026-10-21).
test('placing an order asks for no policy tick', async () => {
    const payment = await sfc('frontend/checkout/payment/PaymentComponent.vue');
    assert.doesNotMatch(payment.template.content, /co-terms|PolicyAgree|agree_to/);
    assert.doesNotMatch(payment.script.content, /agreed/);
});

test('every way of creating an account asks for the policy tick', async () => {
    for (const path of [
        'frontend/auth/SignupComponent.vue',
        'frontend/checkout/GuestAccountComponent.vue',
        'frontend/account/orderDetails/GuestClaimComponent.vue',
    ]) {
        const component = await sfc(path);
        assert.match(component.template.content, /<PolicyAgreeComponent v-model="agreed"/, path);
        assert.match(component.script.content, /if \(!this\.agreed\)/, path + ' refuses to go on unticked');
        assert.match(component.script.content, /agreed: false/, path + ' starts unticked');
    }
});

// The guest panel used to promise "create your account in one click" and only
// offered a link to the sign-in page.
test('a guest at checkout can create their account from the coupon panel', async () => {
    const extra = await sfc('frontend/checkout/ExtraComponent.vue');
    assert.match(extra.template.content, /<GuestAccountComponent v-if="isGuest" ref="account"/);

    const panel = await sfc('frontend/checkout/GuestAccountComponent.vue');
    assert.match(panel.script.content, /frontendGuest\/sendOtp/);
    assert.match(panel.script.content, /frontendGuest\/claim/);
    assert.match(panel.template.content, /autocomplete="one-time-code"/);
});

// The shop's rule (2026-10-21): guests SEE the coupon box and the codes, but a
// code is used from an account - Apply holds it, points at the one-click
// account panel, and applies it once the account exists.
test('a guest sees the coupon box, and the code applies after the account is made', async () => {
    const extra = await sfc('frontend/checkout/ExtraComponent.vue');
    assert.match(extra.template.content, /<div class="co-extra">/, 'the coupon box has no guest condition');
    // ux-funnel-3 (2026-11-12) widened the guest condition to `needsAccount`
    // (= a guest session OR no session at all), so the cart and address steps
    // can show the panel to a first-time visitor too. The rule is unchanged:
    // nobody without an account reaches coupon-checking.
    assert.match(extra.script.content, /needsAccount: function \(\) \{[\s\S]*?this\.isGuest \|\| !this\.\$store\.getters\.authStatus/,
        'a guest session and a session-less visitor both need an account first');
    assert.match(extra.script.content, /if \(this\.needsAccount\) \{[\s\S]*?this\.pendingCode = this\.code;[\s\S]*?attention\(\)[\s\S]*?return;/,
        'their Apply sends nothing and holds the code');
    assert.match(extra.script.content, /needsAccount: function \(value, before\) \{[\s\S]*?this\.code = this\.pendingCode;[\s\S]*?this\.applyCoupon\(\)/,
        'the held code is applied once the account exists');
    assert.match(extra.script.content, /if \(this\.needsAccount && this\.hasCoupon\)[\s\S]*?destroyCoupon/, 'a stale coupon never shows as applied to someone who cannot use it');

    // The order itself still never carries a coupon for a guest.
    const payment = await sfc('frontend/checkout/payment/PaymentComponent.vue');
    assert.match(payment.script.content, /coupon_id: this\.isGuest \? 0 :/);
});

// Phones cropped every hero banner to 2:1 from the left, cutting off the right
// third. The whole banner shows unless every slide has a 2:1 phone image.
test('the hero shows each banner whole on phones', async () => {
    const slider = await sfc('frontend/home/SliderComponent.vue');
    assert.doesNotMatch(slider.template.content, /object-left|aspect-\[2\/1\]/);
    assert.match(slider.template.content, /<source v-if="phoneImages"/);
    assert.match(slider.script.content, /every\(slider => !!slider\.mobile_image\)/);
    assert.match(slider.styles.map((s) => s.content).join('\n'), /padding-top: 35\.524%/);
});
