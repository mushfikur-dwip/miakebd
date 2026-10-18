import { test } from 'node:test';
import assert from 'node:assert/strict';
import { loadStoreModule, storeContext } from './helpers/loadStoreModule.js';

const { frontendCart } = await loadStoreModule(new URL('../../resources/js/store/modules/frontend/frontendCart.js', import.meta.url));
const line = (overrides = {}) => ({
    product_id: 1,
    variation_id: 0,
    price: 100,
    quantity: 1,
    stock: 20,
    maximum_purchase_quantity: 10,
    taxes: [],
    shipping: {},
    ...overrides,
});
const cart = () => storeContext(frontendCart, {
    frontendSetting: { lists: {} },
    frontendOrderArea: { lists: [] },
});

test('adding typed quantities never concatenates or reduces a persisted cart line', async () => {
    const context = cart();
    await context.dispatch('lists', line({ quantity: '2' }));
    context.state.lists[0].quantity = '2';
    await context.dispatch('lists', line({ quantity: '3' }));
    assert.equal(context.state.lists[0].quantity, 5);
    await context.dispatch('lists', line({ quantity: -3 }));
    assert.equal(context.state.lists[0].quantity, 6);
    assert.equal(context.state.lists[0].total_price, 600);
});

test('zero purchase limit is unlimited while stock and positive limits still reject excess additions', async () => {
    const context = cart();
    await context.dispatch('lists', line({ maximum_purchase_quantity: 0 }));
    await context.dispatch('lists', line({ maximum_purchase_quantity: 0 }));
    assert.equal(context.state.lists[0].quantity, 2);
    const limited = cart();
    await limited.dispatch('lists', line({ quantity: 2, maximum_purchase_quantity: 2 }));
    await assert.rejects(limited.dispatch('lists', line()), { message: 'maximum_quantity' });
    assert.equal(limited.state.lists[0].quantity, 2);
    const soldOut = cart();
    await assert.rejects(soldOut.dispatch('lists', line({ stock: 0 })), { message: 'stockOut' });
    assert.equal(soldOut.state.lists.length, 0);
});

test('campaign and catalogue prices remain separate and quantity clicks normalize persisted strings', async () => {
    const context = cart();
    await context.dispatch('lists', line());
    await context.dispatch('lists', line({ price: 80, price_source: 'campaign:2', campaign_id: 2 }));
    assert.equal(context.state.lists.length, 2);
    assert.equal(context.state.subtotal, 180);
    context.state.lists[0].quantity = '2';
    await context.dispatch('quantity', { id: 0, status: 'increment' });
    assert.equal(context.state.lists[0].quantity, 3);
});

test('tax recalculation clears removed tax instead of carrying a stale charge', async () => {
    const context = cart();
    await context.dispatch('lists', line({ quantity: 2, taxes: [{ id: 1, tax_rate: 5 }] }));
    assert.equal(context.state.totalTax, 10);
    context.state.lists[0].taxes = [];
    await context.dispatch('recalculate');
    assert.equal(context.state.totalTax, 0);
    assert.equal(context.state.total, 200);
});

test('emptying a delivery cart clears shipping, coupons, wallet and the cart flag', async () => {
    const context = cart();
    context.rootState.frontendSetting.lists = { shipping_setup_method: 10, shipping_setup_flat_rate_wise_cost: '60' };
    await context.dispatch('updateOrderType', 5);
    await context.dispatch('lists', line());
    await context.dispatch('coupon', { code: 'SAVE', convert_discount: 10 });
    await context.dispatch('applyWalletDiscount', 150);
    await context.dispatch('remove', { id: 0 });
    assert.equal(context.state.total, 0);
    assert.equal(context.state.shippingCharge, 0);
    assert.equal(context.state.walletDiscount, 0);
    assert.equal(context.state.discount, 0);
    assert.equal(context.state.isList, false);
});

test('a late coupon re-quote cannot overwrite a different coupon applied meanwhile', async () => {
    const context = cart();
    await context.dispatch('lists', line());
    await context.dispatch('coupon', { code: 'OLD', convert_discount: 5 });
    let finish;
    const dispatch = context.dispatch.bind(context);
    context.dispatch = (name, payload) => name === 'frontendCoupon/checking'
        ? new Promise((resolve) => { finish = resolve; })
        : dispatch(name, payload);
    const pending = context.dispatch('requoteCoupon');
    await context.dispatch('coupon', { code: 'NEW', convert_discount: 15 });
    finish({ data: { data: { code: 'OLD', convert_discount: 5 } } });
    await pending;
    assert.equal(context.state.coupon.code, 'NEW');
    assert.equal(context.state.total, 85);
});

test('changing coupon or delivery charge invalidates an old full-wallet payment', async () => {
    const context = cart();
    context.rootState.frontendSetting.lists = {
        shipping_setup_method: 15,
        shipping_setup_area_wise_default_cost: 100,
    };
    context.rootState.frontendOrderArea.lists = [{ country: 'Bangladesh', state: 'Dhaka', shipping_cost: 60 }];
    await context.dispatch('lists', line());
    await context.dispatch('applyWalletDiscount', 100);
    await context.dispatch('coupon', { code: 'SAVE', convert_discount: 10 });
    assert.equal(context.state.walletDiscount, 0);
    assert.equal(context.state.total, 90);
    await context.dispatch('updateOrderType', 5);
    await context.dispatch('shippingAddress', { country: 'Bangladesh', state: 'Dhaka' });
    await context.dispatch('applyWalletDiscount', 150);
    await context.dispatch('shippingAddress', {});
    assert.equal(context.state.walletDiscount, 0);
    assert.equal(context.state.shippingCharge, 100);
    assert.equal(context.state.total, 190);
});
