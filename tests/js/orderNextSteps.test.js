import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as renderer from 'vue/server-renderer';
import paymentStatusEnum from '../../resources/js/enums/modules/paymentStatusEnum.js';
import paymentTypeEnum from '../../resources/js/enums/modules/paymentTypeEnum.js';

// A first-time cash-on-delivery buyer used to be shown an order id, a total
// and two buttons - nothing about what happens next, no amount to have ready,
// and no way to reach the shop from the order page. That turns into Messenger
// questions, or a second identical order.

async function loadSfc(path, stubs = {}) {
    const url = new URL('../../resources/js/components/' + path, import.meta.url);
    const { descriptor } = parse(await fs.readFile(url, 'utf8'));
    const script = { exports: {} };
    vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs' })).code, {
        module: script,
        exports: script.exports,
        Math,
        document: { addEventListener() {}, removeEventListener() {}, body: { style: {}, classList: { add() {}, remove() {} } } },
        require(name) {
            if (name === 'vue') return Vue;
            for (const [suffix, value] of Object.entries(stubs)) {
                if (name.endsWith(suffix)) return value;
            }
            return {};
        },
    });
    const compiled = compileTemplate({ filename: url.pathname, id: path, source: descriptor.template.content, ssr: true, ssrCssVars: [] });
    assert.deepEqual(compiled.errors, []);
    const template = { exports: {} };
    vm.runInNewContext((await transform(compiled.code, { format: 'cjs' })).code, {
        module: template,
        exports: template.exports,
        require: (name) => (name === 'vue' ? Vue : renderer),
    });
    return { component: script.exports.default, ssrRender: template.exports.ssrRender, descriptor };
}

async function render({ component, ssrRender }, { props = {}, getters = {}, data = {}, computed = {} } = {}) {
    const marker = (name) => ({
        inheritAttrs: false,
        setup: (unused, { slots }) => () => Vue.h('div', { 'data-component': name }, Object.values(slots).map((slot) => slot())),
    });
    const rendered = {
        ...component,
        ssrRender,
        setup: undefined,
        components: Object.fromEntries(Object.keys(component.components || {}).map((name) => [name, marker(name)])),
        computed: { ...component.computed, ...computed },
        mounted() {},
        unmounted() {},
        beforeUnmount() {},
        watch: {},
        data: component.data ? function () { return { ...component.data.call(this), ...data }; } : undefined,
    };
    const app = Vue.createSSRApp(rendered, props);
    app.config.globalProperties.$t = (key, params) => (params ? `${key}(${Object.values(params).join(',')})` : key);
    app.config.globalProperties.$route = { params: {}, query: {} };
    app.config.globalProperties.$store = { getters, dispatch: () => Promise.resolve({ data: { data: [] } }) };
    app.component('RouterLink', {
        props: ['to'],
        setup: (p, { slots }) => () => Vue.h('a', { href: p.to && p.to.name ? p.to.name : '#' }, slots.default ? slots.default() : []),
    });
    const context = {};
    const html = await renderer.renderToString(app, context);
    // The success card is teleported to <body>.
    return html + Object.values(context.teleports || {}).join('');
}

const successStubs = {
    '/orderBridge': { isShown: () => false, release() {} },
    '/paymentStatusEnum': paymentStatusEnum,
    // The cash-due line is now for cash on delivery only (see
    // tests/js/orderCashDue.test.js), so the card needs the gateway ids too.
    '/paymentTypeEnum': paymentTypeEnum,
};

const order = (extra = {}) => ({
    id: 11,
    order_serial_no: '100045',
    total_currency_price: '৳1,295',
    payment_method_name: 'Cash On Delivery',
    // The gateway, not just its name: the cash-due line is for cash on
    // delivery only now, so an order left unpaid by bKash or Credit does not
    // tell the customer to hold cash for the rider (2026-11-12).
    payment_method: paymentTypeEnum.CASH_ON_DELIVERY,
    payment_status: paymentStatusEnum.UNPAID,
    ...extra,
});

// ---- ux-funnel-11: the success card ----------------------------------------

test('the order success card says what happens next', async () => {
    const success = await loadSfc('frontend/account/orderDetails/OrderSuccessComponent.vue', successStubs);
    const html = await render(success, { props: { open: true, order: order(), name: 'Rima' } });

    assert.match(html, /label\.what_happens_next/);
    assert.match(html, /message\.next_keep_phone_on/);
    // The next-steps block sits above the two buttons, where it is read.
    assert.ok(html.indexOf('label.what_happens_next') < html.indexOf('button.see_your_order_details'));
});

test('an unpaid order says how much to have ready', async () => {
    const success = await loadSfc('frontend/account/orderDetails/OrderSuccessComponent.vue', successStubs);
    const html = await render(success, { props: { open: true, order: order(), name: 'Rima' } });

    assert.match(html, /message\.amount_due_on_delivery\(৳1,295\)/);
});

test('an order already paid online is not asked for cash', async () => {
    const success = await loadSfc('frontend/account/orderDetails/OrderSuccessComponent.vue', successStubs);
    const html = await render(success, {
        props: { open: true, order: order({ payment_status: paymentStatusEnum.PAID, payment_method_name: 'bKash' }), name: 'Rima' },
    });

    assert.doesNotMatch(html, /message\.amount_due_on_delivery/);
    assert.match(html, /message\.next_keep_phone_on/, 'the rest of the block stays');
});

test('the next-steps block claims no delivery window of its own', async () => {
    // No hour or day count anywhere: the shop\'s own policy text owns those
    // figures, and the card has no access to them.
    const success = await loadSfc('frontend/account/orderDetails/OrderSuccessComponent.vue', successStubs);
    const html = await render(success, { props: { open: true, order: order(), name: 'Rima' } });
    const block = html.slice(html.indexOf('label.what_happens_next'), html.indexOf('button.see_your_order_details'));

    assert.doesNotMatch(block, /\b\d+\s*(hour|hours|day|days|ঘণ্টা|দিন)\b/i, block);
});

test('an order still on its way does not show the block before the order has loaded', async () => {
    const success = await loadSfc('frontend/account/orderDetails/OrderSuccessComponent.vue', successStubs);
    const html = await render(success, { props: { open: true, order: {}, name: '' } });

    assert.doesNotMatch(html, /message\.amount_due_on_delivery/, 'no amount before the order answers');
});

test('the order page carries the shop\'s help panel', async () => {
    const details = await loadSfc('frontend/account/orderDetails/OrderDetailsComponent.vue', {
        '/appService': { currencyFormat: (amount) => String(amount), dateTimeFormat: () => '' },
        '/alertService': { error() {}, success() {} },
        '/targetService': { showTarget() {}, hideTarget() {} },
        '/pixelService': { purchase() {} },
        '/orderBridge': { isShown: () => false, release() {} },
        '/phoneService': { display: (phone) => String(phone), dial: (phone) => `tel:${phone}` },
        'vue-router': { useRoute: () => ({ params: {}, query: {} }) },
    });

    assert.ok(details.component.components.OrderHelpComponent, 'the help panel is registered on the order page');
    assert.match(details.descriptor.template.content, /<OrderHelpComponent/);
});

// ---- the order-history empty state (overflow note in the findings) ---------

test('an account with no orders yet gets a friendly line and a way to shop', async () => {
    const history = await loadSfc('frontend/account/orderHistory/OrderHistoryComponent.vue', {
        '/appService': { currencyFormat: (amount) => String(amount), orderStatusClass: () => '' },
        '/alertService': { error() {} },
        '/targetService': { showTarget() {}, hideTarget() {} },
    });
    const html = await render(history, {
        data: { loading: { isActive: false } },
        computed: { setting: () => ({ not_found: '/not-found.png' }), orders: () => [], pagination: () => ({}), paginationPage: () => 1 },
    });

    assert.match(html, /message\.no_orders_yet/);
    assert.doesNotMatch(html, /message\.no_data_found/, '"No Data Found!" is developer language');
    assert.match(html, /<a href="frontend\.product"[^>]*>[^<]*button\.continue_shopping/s);
    // Bootstrap's d-block has no CSS in this project: on a span it does nothing.
    assert.doesNotMatch(html, /class="[^"]*\bd-block\b/);
});

test('an account with orders shows the table, not the empty state', async () => {
    const history = await loadSfc('frontend/account/orderHistory/OrderHistoryComponent.vue', {
        '/appService': { currencyFormat: (amount) => String(amount), orderStatusClass: () => '' },
        '/alertService': { error() {} },
        '/targetService': { showTarget() {}, hideTarget() {} },
    });
    const html = await render(history, {
        data: { loading: { isActive: false } },
        computed: {
            setting: () => ({ not_found: '/not-found.png' }),
            orders: () => [{ id: 1, order_serial_no: '100045', order_datetime: 'today', order_items: 2, status: 5, payment_status: paymentStatusEnum.UNPAID, total_currency_price: '1295' }],
            pagination: () => ({}),
            paginationPage: () => 1,
        },
    });

    assert.ok(html.includes('100045'));
    assert.doesNotMatch(html, /message\.no_orders_yet/);
});

test('every new key on these screens has real Bangla and Arabic', async () => {
    const [bn, ar] = await Promise.all([
        fs.readFile(new URL('../../resources/js/languages/bn.json', import.meta.url), 'utf8').then(JSON.parse),
        fs.readFile(new URL('../../resources/js/languages/ar.json', import.meta.url), 'utf8').then(JSON.parse),
    ]);
    for (const key of ['label.what_happens_next', 'message.next_keep_phone_on', 'message.amount_due_on_delivery', 'message.no_orders_yet']) {
        const [section, name] = key.split('.');
        for (const [locale, bundle] of [['bn', bn], ['ar', ar]]) {
            assert.ok(bundle[section] && typeof bundle[section][name] === 'string' && bundle[section][name].trim() !== '', `${key} missing in ${locale}`);
        }
    }
});
