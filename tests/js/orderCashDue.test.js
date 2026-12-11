import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse } from '@vue/compiler-sfc';
import paymentStatusEnum from '../../resources/js/enums/modules/paymentStatusEnum.js';
import paymentTypeEnum from '../../resources/js/enums/modules/paymentTypeEnum.js';

// ux-funnel-11, leftover from the review: "Have ৳X ready to pay on delivery"
// was decided by the payment STATUS alone, so any order that came back unpaid
// from an online gateway told the customer to hold cash at the door for an order
// the shop still expects to be paid online. Cash on delivery is the gateway
// whose id is paymentTypeEnum.CASH_ON_DELIVERY (orders.payment_method points at
// payment_gateways; the column's own default is that id).
const path = 'frontend/account/orderDetails/OrderSuccessComponent.vue';

async function component() {
    const url = new URL('../../resources/js/components/' + path, import.meta.url);
    const { descriptor } = parse(await fs.readFile(url, 'utf8'));
    const script = { exports: {} };
    vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs' })).code, {
        module: script,
        exports: script.exports,
        Math,
        require(name) {
            if (name.endsWith('/paymentStatusEnum')) return { __esModule: true, default: paymentStatusEnum };
            if (name.endsWith('/paymentTypeEnum')) return { __esModule: true, default: paymentTypeEnum };
            return {};
        },
    });
    return script.exports.default;
}

const order = (extra = {}) => ({
    id: 11,
    total_currency_price: '৳1,295',
    payment_method: paymentTypeEnum.CASH_ON_DELIVERY,
    payment_status: paymentStatusEnum.UNPAID,
    ...extra,
});

const due = (component, over) => component.computed.amountDueOnDelivery.call({ order: order(over) });

test('a cash-on-delivery order says what to have ready at the door', async () => {
    const success = await component();
    assert.equal(due(success, {}), '৳1,295');
});

test('an order left unpaid by an online gateway asks for no cash', async () => {
    const success = await component();
    // bKash or Credit: still UNPAID, but the money is owed to the gateway, not
    // to the rider.
    assert.equal(due(success, { payment_method: 4 }), null);
    assert.equal(due(success, { payment_method: '7' }), null);
});

test('an order already paid says nothing either way', async () => {
    const success = await component();
    assert.equal(due(success, { payment_status: paymentStatusEnum.PAID }), null);
    assert.equal(
        due(success, { payment_status: paymentStatusEnum.PAID, payment_method: 4 }),
        null,
    );
});

test('nothing is claimed before the order has answered', async () => {
    const success = await component();
    assert.equal(success.computed.amountDueOnDelivery.call({ order: {} }), null);
    assert.equal(success.computed.amountDueOnDelivery.call({}), null);
    // A cash order whose total has not arrived yet.
    assert.equal(due(success, { total_currency_price: '' }), null);
});
