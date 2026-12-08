import { test } from 'node:test';
import assert from 'node:assert/strict';
import { loadStoreModule, storeContext } from './helpers/loadStoreModule.js';

const listModules = [
    'frontendAddress', 'frontendBenefit', 'frontendCoupon', 'frontendLanguage',
    'frontendOrder', 'frontendPaymentGateway', 'frontendProductBrand',
    'frontendPromotion', 'frontendReturnAndRefund',
];

for (const name of listModules) {
    test(`${name} can load without filters and respects vuex:false`, async () => {
        const records = [{ id: 1 }];
        const exports = await loadStoreModule(new URL(`../../resources/js/store/modules/frontend/${name}.js`, import.meta.url), {
            axios: { get: async () => ({ data: { data: records } }) },
        });
        const module = exports[name];
        const context = storeContext(module);
        await context.dispatch('lists');
        assert.equal(context.state.lists, records);
        context.state.lists = [];
        await context.dispatch('lists', { vuex: false });
        assert.equal(context.state.lists.length, 0);
    });
}

test('email password-reset OTP state stays separate from phone OTP state', async () => {
    const { auth } = await loadStoreModule(new URL('../../resources/js/store/modules/auth.js', import.meta.url), {
        axios: { post: async () => ({ data: { status: true } }) },
    });
    const context = storeContext(auth);
    const phone = { phone: '1712345678' };
    const email = { email: 'customer@example.com' };
    await context.dispatch('otpPhone', phone);
    await context.dispatch('otpEmail', email);
    assert.equal(auth.getters.email(context.state).otp, email);
    assert.equal(auth.getters.phone(context.state).otp, phone);
});
