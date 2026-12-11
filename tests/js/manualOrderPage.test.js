import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse } from '@vue/compiler-sfc';
import * as rules from '../../resources/js/services/manualOrderRules.js';
import phoneService from '../../resources/js/services/phoneService.js';
import orderTypeEnum from '../../resources/js/enums/modules/orderTypeEnum.js';
import sourceEnum from '../../resources/js/enums/modules/sourceEnum.js';
import statusEnum from '../../resources/js/enums/modules/statusEnum.js';

// Online Orders -> Add Order (2026-11-10): the page's own logic, run without a
// browser - the network is stubbed, the rules module and phone cleaning are
// the real ones. What matters: Place order waits until the server has priced
// what is on screen, and sends only what staff chose plus that total.

const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');

async function loadPage(network) {
    const { descriptor } = parse(await read('resources/js/components/admin/onlineOrders/OnlineOrderCreateComponent.vue'));
    const module = { exports: {} };
    const esm = value => ({ __esModule: true, default: value });
    vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs', loader: 'js' })).code, {
        module,
        exports: module.exports,
        // Debounced work runs when the test says so.
        setTimeout: (fn) => { network.timers.push(fn); return network.timers.length; },
        clearTimeout: () => {},
        localStorage: { getItem: () => null, setItem() {} },
        require(path) {
            const name = path.split('/').pop();
            if (name === 'axios') return esm(network.axios);
            if (name === 'cashHttp') return { save: network.save };
            if (name === 'manualOrderRules') return rules;
            if (name === 'phoneService') return esm(phoneService);
            if (name === 'bdDistricts') return esm([{ name: 'Rangpur', bn_name: 'রংপুর' }]);
            if (name === 'bdThanas') {
                const all = { Rangpur: [['Kotwali', 'কোতোয়ালী'], ['Rangpur Sadar', 'রংপুর সদর']], Dhaka: [['Mirpur', 'মিরপুর']] };
                return {
                    thanasOf: district => (all[district] || []).map(pair => pair[0]),
                    thanaOptions: district => (all[district] || []).map(([name, bn]) => ({ name, bn_name: bn, label: name + ' (' + bn + ')' })),
                };
            }
            if (name === 'orderTypeEnum') return esm(orderTypeEnum);
            if (name === 'sourceEnum') return esm(sourceEnum);
            if (name === 'statusEnum') return esm(statusEnum);
            if (name === 'alertService') return esm({ error: m => network.alerts.push(['error', m]), success: m => network.alerts.push(['success', m]) });
            if (name === 'appService') return esm({ currencyFormat: amount => '৳' + Number(amount).toFixed(2) });
            return esm({ render: () => null });
        },
    });
    return module.exports.default;
}

/** A component instance without Vue: data, methods and live computed getters. */
function page(component, network) {
    const ctx = {
        $t: (key, values) => key + (values ? JSON.stringify(values) : ''),
        $store: {
            getters: { 'outlet/lists': [{ id: 4, name: 'RAMC' }, { id: 6, name: 'Prime' }], 'frontendSetting/lists': {} },
            dispatch: () => Promise.resolve({ data: { data: [{ id: 4, name: 'RAMC' }, { id: 6, name: 'Prime' }] } }),
        },
        $router: { push: route => network.routes.push(route) },
        $nextTick: fn => fn(),
    };
    Object.assign(ctx, component.data.call(ctx));
    Object.assign(ctx, component.methods);
    for (const [name, fn] of Object.entries(component.computed)) {
        Object.defineProperty(ctx, name, { get: () => fn.call(ctx), configurable: true });
    }
    return ctx;
}

const flush = () => new Promise(resolve => setImmediate(resolve));
const runTimers = network => network.timers.splice(0).forEach(fn => fn());

const toner = (over = {}) => ({
    product_id: 1, variation_id: null, name: 'Rose Toner', variation_names: '', sku: 'TONER1', image: '/t.png',
    price: 135, old_price: 150, stock: 3, counted: true, stock_limited: true, ...over,
});

function network(quote, customer = null) {
    const net = {
        timers: [], alerts: [], routes: [], saved: [], quotes: [],
        axios: {
            get: () => Promise.resolve({ data: { data: { customer, addresses: [] } } }),
            post: (url, body) => {
                net.quotes.push(JSON.parse(JSON.stringify(body)));
                return Promise.resolve({ data: { data: quote } });
            },
        },
        save: (url, body) => {
            net.saved.push({ url, body: JSON.parse(JSON.stringify(body)) });
            return Promise.resolve({ data: { data: { id: 42 } } });
        },
    };
    return net;
}

test('Place order waits for everything it needs, then sends what the server will check', async () => {
    const net = network({
        subtotal: 270, tax: 0, shipping_charge: 60,
        lines: [{ product_id: 1, variation_id: null, price: 135, stock: 3, counted: true, stock_limited: true }],
    }, { id: 9, name: 'Rima', orders: 3 });
    const form = page(await loadPage(net), net);

    assert.equal(form.missing, 'manual_order.need_channel');
    form.setChannel(sourceEnum.WHATSAPP);
    form.setBranch(4);
    assert.equal(form.missing, 'manual_order.need_phone');

    form.onPhone({ target: { value: '০১৭১২-৩৪৫৬৭৮' } });
    assert.equal(form.form.phone, '01712345678', 'Bengali digits and dashes are cleaned as typed');
    runTimers(net); // the customer lookup and the branch's quote
    await flush();
    assert.equal(form.form.full_name, 'Rima', 'a known number fills the name');
    assert.equal(form.missing, 'manual_order.need_address');

    form.setDistrict('Rangpur');
    form.form.address = 'House 12, Dhap';
    assert.equal(form.missing, 'manual_order.need_address', 'a district without its thana is not an address yet');
    assert.deepEqual([...form.thanas], ['Kotwali', 'Rangpur Sadar'], 'the Thana box lists the thanas of the chosen district');
    assert.deepEqual(form.thanaOptions.map(option => option.label), ['Kotwali (কোতোয়ালী)', 'Rangpur Sadar (রংপুর সদর)'], 'each with its Bangla name, as the District box shows it');
    form.setThana('Rangpur Sadar');
    assert.equal(form.missing, 'manual_order.need_products');

    form.pickItem(toner({ price: 150 }));
    form.step(0, 1);
    assert.equal(form.quoting, true);
    assert.equal(form.canPlace, false, 'never placed on figures the server has not confirmed');

    runTimers(net);
    await flush();
    assert.deepEqual(net.quotes.at(-1), {
        order_type: 5, outlet_id: 4, state: 'Rangpur', thana: 'Rangpur Sadar', phone: '01712345678', coupon_id: null,
        lines: [{ product_id: 1, variation_id: null, quantity: 2 }],
    });
    assert.equal(form.lines[0].price, 135, 'the quoted price replaces the search price');
    assert.equal(form.form.shipping_charge, 60, 'the delivery charge follows the district');
    form.form.discount = '20';
    assert.equal(form.total, 310);
    assert.equal(form.canPlace, true);

    form.place();
    await flush();
    assert.equal(net.saved.length, 1);
    assert.equal(net.saved[0].url, 'admin/online-order');
    assert.deepEqual(net.saved[0].body, {
        source: 30, outlet_id: 4, order_type: 5, phone: '01712345678', full_name: 'Rima', state: 'Rangpur',
        thana: 'Rangpur Sadar', address: 'House 12, Dhap', lines: [{ product_id: 1, variation_id: null, quantity: 2 }],
        discount: 20, coupon_id: 0, shipping_charge: 60, paid: false, note: '', total: 310,
    });
    // Made inside the sandbox, so compared as plain data.
    assert.deepEqual(JSON.parse(JSON.stringify(net.routes)), [{ name: 'admin.order.show', params: { id: 42 } }]);
    assert.deepEqual(net.alerts, [['success', 'manual_order.placed']]);
});

test('another district drops the thana picked before; an old address without one leaves the box empty', async () => {
    const net = network({ subtotal: 0, tax: 0, shipping_charge: 0, lines: [] });
    const form = page(await loadPage(net), net);

    form.setDistrict('Rangpur');
    form.setThana('Kotwali');
    form.setDistrict('Dhaka');
    assert.equal(form.form.thana, null, 'Kotwali of Rangpur is not a thana of Dhaka');

    form.useAddress({ full_name: 'Rima', state: 'Rangpur', thana: 'Rangpur Sadar', address: 'House 1' });
    assert.equal(form.form.thana, 'Rangpur Sadar', 'a previous address brings its thana');

    form.useAddress({ full_name: 'Rima', state: 'Rangpur', thana: '', address: 'House 2' });
    assert.equal(form.form.thana, null);
    assert.equal(form.form.address, 'House 2');
});

test('a short line blocks Place order while the switch is on, and a typed charge is kept', async () => {
    const net = network({
        subtotal: 675, tax: 0, shipping_charge: 120,
        lines: [{ product_id: 1, variation_id: null, price: 135, stock: 3, counted: true, stock_limited: true }],
    });
    const form = page(await loadPage(net), net);
    Object.assign(form.form, { source: 25, outlet_id: 4, phone: '01712345678', full_name: 'Rima', state: 'Dhaka', thana: 'Mirpur', address: 'Road 1' });

    form.form.shipping_charge = 50;
    form.shippingTouched = true;
    form.pickItem(toner());
    form.typeQuantity(0, { target: { value: '5' } });
    runTimers(net);
    await flush();

    assert.equal(form.form.shipping_charge, 50, 'a charge staff typed is not overwritten by the suggestion');
    assert.equal(form.missing, 'manual_order.need_stock');
    assert.equal(form.canPlace, false);

    form.useSuggestedShipping();
    assert.equal(form.form.shipping_charge, 120);
});

test('a refusal from the server is shown and the figures are fetched again', async () => {
    const net = network({
        subtotal: 135, tax: 0, shipping_charge: 60,
        lines: [{ product_id: 1, variation_id: null, price: 135, stock: 3, counted: true, stock_limited: true }],
    });
    net.save = () => Promise.reject({ response: { status: 422, data: { status: false, message: 'Not enough stock of Rose Toner at RAMC: only 0 left.' } } });
    const form = page(await loadPage(net), net);
    Object.assign(form.form, { source: 25, outlet_id: 4, phone: '01712345678', full_name: 'Rima', state: 'Rangpur', thana: 'Kotwali', address: 'Road 1' });
    form.pickItem(toner());
    runTimers(net);
    await flush();
    const quotesBefore = net.quotes.length;

    form.place();
    await flush();

    assert.deepEqual(net.alerts, [['error', 'Not enough stock of Rose Toner at RAMC: only 0 left.']]);
    assert.equal(form.submitting, false, 'staff can fix it and try again');
    assert.equal(net.quotes.length, quotesBefore + 1, 'the shelf may have moved: fresh figures');
    assert.deepEqual(net.routes, []);
});

// Offers (2026-12-11): a % discount like the till's, the coupon the server
// picked, a campaign price on the line, and the rule behind the charge.
test('a % discount, the coupon and the delivery rule reach the total and the order', async () => {
    const net = network({
        subtotal: 1595, tax: 0, shipping_charge: 95, shipping_rule: { kind: 'district', area: 'Dhaka' },
        coupon: { id: 3, code: 'WINTER10', name: 'Winter', amount: 159.5 },
        coupons: [
            { id: 3, code: 'WINTER10', name: 'Winter', amount: 159.5, usable: true, reason: null, minimum_order: 0 },
            { id: 4, code: 'BIG', name: 'Big basket', amount: 300, usable: false, reason: 'minimum_order', minimum_order: 2000 },
            { id: 5, code: 'ONCE', name: 'Once', amount: 50, usable: false, reason: 'limit', minimum_order: 0 },
        ],
        lines: [{ product_id: 1, variation_id: null, price: 1595, old_price: 1800, campaign: 'Winter Sale', stock: 3, counted: true, stock_limited: true }],
    });
    const form = page(await loadPage(net), net);
    Object.assign(form.form, { source: 25, outlet_id: 4, phone: '01712345678', full_name: 'Rima', address: 'Road 1' });
    form.setDistrict('Dhaka');
    form.setThana('Mirpur');
    form.pickItem(toner({ price: 1595 }));
    runTimers(net);
    await flush();

    assert.equal(form.lines[0].campaign, 'Winter Sale', 'the line names the campaign');
    assert.equal(form.lines[0].old_price, 1800);
    assert.equal(form.shippingRuleLabel, 'Dhaka', 'the charge says which rule it follows');
    assert.equal(form.couponValue, 3, 'the best coupon is already chosen');
    assert.equal(form.couponAmount, 159.5);
    assert.equal(form.couponLabel(form.quote.coupons[1]), 'BIG - manual_order.coupon_needs{"amount":"৳2000.00"}');
    assert.equal(form.couponLabel(form.quote.coupons[2]), 'ONCE - manual_order.coupon_used_up');

    form.setDiscountType('percent');
    form.form.discount = '101';
    assert.equal(form.missing, 'manual_order.percent_too_big');
    assert.equal(form.canPlace, false);

    form.form.discount = '5';
    assert.equal(form.discount, 79.75, '5% of 1595');
    assert.equal(form.total, 1450.75, '1595 - 79.75 - 159.50 + 95');
    assert.equal(form.canPlace, true);

    form.place();
    await flush();
    const body = net.saved[0].body;
    assert.deepEqual([body.discount, body.coupon_id, body.total], [79.75, 3, 1450.75]);

    form.chooseCoupon('0');
    runTimers(net);
    await flush();
    assert.equal(net.quotes.at(-1).coupon_id, 0, 'No coupon is asked for as 0');
});

test('a coupon and a discount together above the subtotal block Place order', async () => {
    const net = network({
        subtotal: 300, tax: 0, shipping_charge: 95, shipping_rule: { kind: 'district', area: 'Dhaka' },
        coupon: { id: 3, code: 'FIFTY', name: 'Fifty', amount: 50 },
        coupons: [{ id: 3, code: 'FIFTY', name: 'Fifty', amount: 50, usable: true, reason: null, minimum_order: 0 }],
        lines: [{ product_id: 1, variation_id: null, price: 300, stock: 3, counted: true, stock_limited: true }],
    });
    const form = page(await loadPage(net), net);
    Object.assign(form.form, { source: 25, outlet_id: 4, phone: '01712345678', full_name: 'Rima', state: 'Dhaka', thana: 'Mirpur', address: 'Road 1' });
    form.pickItem(toner({ price: 300 }));
    runTimers(net);
    await flush();

    form.form.discount = '260';
    assert.equal(form.missing, 'manual_order.discount_too_big');
    form.form.discount = '250';
    assert.equal(form.missing, '');
});

test('a new district or thana brings the automatic charge back after a typed one', async () => {
    const net = network({ subtotal: 0, tax: 0, shipping_charge: 95, shipping_rule: { kind: 'default', area: null }, lines: [] });
    const form = page(await loadPage(net), net);

    assert.equal(form.shippingRuleLabel, 'manual_order.choose_area', 'nothing to follow yet');
    form.setDistrict('Dhaka');
    form.setThana('Mirpur');
    runTimers(net);
    await flush();
    assert.equal(form.shippingRuleLabel, 'manual_order.other_areas');

    form.form.shipping_charge = 50;
    form.shippingTouched = true;
    form.setThana('Mirpur');
    assert.equal(form.shippingTouched, true, 'the same thana again keeps the typed charge');

    form.setDistrict('Rangpur');
    assert.equal(form.shippingTouched, false, 'another district: the charge follows the address again');
    runTimers(net);
    await flush();
    assert.equal(form.form.shipping_charge, 95);

    form.setOrderType(10);
    assert.equal(form.shippingRuleLabel, '', 'a pick-up has no delivery rule');
});

test('a quote reply that lands after staff changed the form is ignored and Place order stays off', async () => {
    const withCoupon = {
        subtotal: 300, tax: 0, shipping_charge: 95,
        coupon: { id: 3, code: 'FIFTY', name: 'Fifty', amount: 50 },
        coupons: [{ id: 3, code: 'FIFTY', name: 'Fifty', amount: 50, usable: true, reason: null, minimum_order: 0 }],
        lines: [{ product_id: 1, variation_id: null, price: 300, stock: 3, counted: true, stock_limited: true }],
    };
    const net = network(withCoupon);
    const replies = [];
    net.axios.post = (url, body) => {
        net.quotes.push(JSON.parse(JSON.stringify(body)));
        return new Promise(resolve => replies.push(resolve));
    };
    const form = page(await loadPage(net), net);
    Object.assign(form.form, { source: 25, outlet_id: 4, phone: '01712345678', full_name: 'Rima', state: 'Dhaka', thana: 'Mirpur', address: 'Road 1' });
    form.pickItem(toner({ price: 300 }));
    runTimers(net); // the first quote is on its way
    assert.equal(replies.length, 1);

    form.chooseCoupon('0'); // staff pick "No coupon" before it lands
    replies[0]({ data: { data: withCoupon } });
    await flush();
    assert.equal(form.quoting, true, 'the old reply does not end the wait');
    assert.equal(form.canPlace, false, 'nor free Place order with its coupon');
    assert.equal(form.quote.coupon, null);

    runTimers(net);
    replies[1]({ data: { data: { ...withCoupon, coupon: null } } });
    await flush();
    assert.equal(net.quotes.at(-1).coupon_id, 0);
    assert.equal(form.quoting, false);
    assert.equal(form.couponAmount, 0);
    assert.equal(form.canPlace, true);
});
