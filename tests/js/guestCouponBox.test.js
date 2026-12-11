import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as renderer from 'vue/server-renderer';
import askEnum from '../../resources/js/enums/modules/askEnum.js';
import couponHold from '../../resources/js/composables/couponHold.js';

// The ads promise a first-purchase code, and most of that traffic arrives with
// no session at all. The coupon box was hidden from exactly those visitors on
// the cart step (v-if="authStatus") and the address step (v-if="!guestMode"),
// so there was nowhere to type the code until the payment step.
// The shop's rule stands: guests SEE the codes, they are USED from an account.

async function loadSfc(path, stubs = {}) {
    const url = new URL('../../resources/js/components/' + path, import.meta.url);
    const { descriptor } = parse(await fs.readFile(url, 'utf8'));
    const script = { exports: {} };
    vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs' })).code, {
        module: script,
        exports: script.exports,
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

function render({ component, ssrRender }, { getters = {}, stubs = {}, data = {}, computed = {} } = {}) {
    // A stand-in that still renders whatever was passed into its slots, so a
    // panel handed to SummeryComponent's #promo slot really appears.
    const marker = (name) => ({
        inheritAttrs: false,
        setup: (props, { slots }) => () => Vue.h('div', { 'data-component': name }, Object.values(slots).map((slot) => slot())),
    });
    const rendered = {
        ...component,
        ssrRender,
        components: Object.fromEntries(Object.keys(component.components || {}).map((name) => [name, stubs[name] || marker(name)])),
        computed: { ...component.computed, ...computed },
        mounted() {},
        unmounted() {},
        watch: {},
        data: component.data ? function () { return { ...component.data.call(this), ...data }; } : undefined,
    };
    const app = Vue.createSSRApp(rendered);
    app.config.globalProperties.$t = (key, params) => (params ? `${key}(${Object.values(params).join(',')})` : key);
    app.config.globalProperties.$route = { params: {}, query: {} };
    app.config.globalProperties.$store = { getters, dispatch: () => Promise.resolve({ data: { data: [] } }) };
    app.component('RouterLink', {
        props: ['to'],
        setup: (props, { slots }) => () => Vue.h('a', { href: props.to && props.to.name ? props.to.name : '#' }, slots.default ? slots.default() : []),
    });
    return renderer.renderToString(app);
}

// The real couponHold (a plain in-memory module): ExtraComponent now keeps a
// visitor's typed code there, because this panel is destroyed between the cart
// step and the address step. No assertion of this file changed - the stub is
// what lets the component's methods run at all.
const extraStubs = {
    '/alertService': { success() {}, error() {} },
    '/askEnum': askEnum,
    '/couponHold': { __esModule: true, default: couponHold },
};

// ---- the coupon panel itself -------------------------------------------------

test('a visitor with no session sees the coupon field and the shop\'s codes', async () => {
    const extra = await loadSfc('frontend/checkout/ExtraComponent.vue', extraStubs);
    const html = await render(extra, {
        getters: {
            authStatus: false,
            authInfo: null,
            'frontendCoupon/lists': [{ id: 1, code: 'FIRST100', description: 'Tk 100 off your first order' }],
            'frontendCart/coupon': {},
            'frontendCart/subtotal': 1500,
        },
    });

    assert.match(html, /label\.enter_coupon_code/, 'the field is there to type the code into');
    assert.ok(html.includes('FIRST100'), 'the shop\'s own codes are shown');
});

test('a visitor with no session who applies a code keeps it and is told how', async () => {
    const extra = await loadSfc('frontend/checkout/ExtraComponent.vue', extraStubs);
    const dispatched = [];
    const ctx = {
        ...extra.component.data(),
        ...extra.component.methods,
        $t: (key) => key,
        $nextTick: (fn) => fn(),
        $refs: {},
        $store: {
            getters: { authStatus: false, authInfo: null },
            dispatch: (action) => { dispatched.push(action); return Promise.resolve({ data: { data: {} } }); },
        },
    };
    ctx.isGuest = extra.component.computed.isGuest.call(ctx);
    ctx.needsAccount = extra.component.computed.needsAccount.call(ctx);
    assert.equal(ctx.needsAccount, true, 'no session: the code cannot be used yet');

    ctx.code = 'FIRST100';
    ctx.applyCoupon();

    assert.equal(ctx.pendingCode, 'FIRST100', 'the typed code is held, not thrown away');
    assert.deepEqual(dispatched, [], 'coupon-checking is not called for someone who cannot use it');
    assert.equal(ctx.couponError, '');
});

test('a signed-in customer still has the code checked by the server', async () => {
    const extra = await loadSfc('frontend/checkout/ExtraComponent.vue', extraStubs);
    const dispatched = [];
    const ctx = {
        ...extra.component.data(),
        ...extra.component.methods,
        $t: (key) => key,
        $store: {
            getters: { authStatus: true, authInfo: { is_guest: askEnum.NO } },
            dispatch: (action) => { dispatched.push(action); return Promise.resolve({ data: { data: { currency_discount: '100' } } }); },
        },
    };
    ctx.isGuest = extra.component.computed.isGuest.call(ctx);
    ctx.needsAccount = extra.component.computed.needsAccount.call(ctx);
    ctx.subtotal = 1500;
    assert.equal(ctx.needsAccount, false);

    ctx.code = 'FIRST100';
    ctx.applyCoupon();

    assert.deepEqual(dispatched, ['frontendCoupon/checking']);
    assert.equal(ctx.pendingCode, null);
});

test('the held-code note is shown to anyone who has to make an account first', async () => {
    const extra = await loadSfc('frontend/checkout/ExtraComponent.vue', extraStubs);
    const html = await render(extra, {
        data: { pendingCode: 'FIRST100' },
        getters: {
            authStatus: false,
            authInfo: null,
            'frontendCoupon/lists': [],
            'frontendCart/coupon': {},
            'frontendCart/subtotal': 1500,
        },
    });

    assert.match(html, /message\.coupon_after_account\(FIRST100\)/, 'the existing message key, with the code');
    assert.doesNotMatch(html, /data-component="GuestAccountComponent"/, 'the one-click panel needs a session to exist');
});

test('a guest session still gets the one-click account panel', async () => {
    const extra = await loadSfc('frontend/checkout/ExtraComponent.vue', extraStubs);
    const html = await render(extra, {
        getters: {
            authStatus: true,
            authInfo: { is_guest: askEnum.YES },
            'frontendCoupon/lists': [],
            'frontendCart/coupon': {},
            'frontendCart/subtotal': 1500,
        },
    });

    assert.match(html, /data-component="GuestAccountComponent"/);
});

// ---- the two steps that hid it ----------------------------------------------

test('the cart step shows the coupon panel with no session', async () => {
    const cart = await loadSfc('frontend/checkout/cartList/CartListComponent.vue', {
        '/appService': { currencyFormat: (amount) => String(amount), onlyNumber: () => true },
        '/alertService': { error() {} },
        '/quantityControl': { normalizeQuantity: (value) => value, quantityAtLimit: () => false },
    });
    const line = { name: 'Night cream', slug: 'night-cream', image: '/cream.jpg', product_id: 7, variation_id: 0, price: 1200, old_price: 1200, discount: 0, quantity: 1, total: 1200 };
    const html = await render(cart, {
        computed: { setting: () => ({}), authStatus: () => false, carts: () => [line], total: () => 1200 },
    });

    assert.match(html, /data-component="ExtraComponent"/);
});

test('the address step shows the coupon panel to a visitor still on the guest form', async () => {
    const checkout = await loadSfc('frontend/checkout/checkout/CheckoutComponent.vue', {
        '/appService': { currencyFormat: (amount) => String(amount), onlyNumber: () => true },
        '/alertService': { error() {}, success() {} },
        '/pixelService': { beginCheckout() {} },
    });
    const html = await render(checkout, {
        computed: {
            authStatus: () => false,
            setting: () => ({}),
            checkoutNotice: () => 'Please keep your phone on.',
            orderType: () => 5,
            getShippingAddress: () => ({}),
            getBillingAddress: () => ({}),
        },
        getters: { authStatus: false },
    });

    assert.match(html, /data-component="GuestGateComponent"/, 'the guest form is still the way in');
    assert.match(html, /data-component="ExtraComponent"/, 'and the coupon panel is beside it');
});

// ---- ux-funnel-7: the checkout notice icon ----------------------------------

test('the checkout notice draws a real icon', async () => {
    // lab-line-info has no :before rule in iconly.css, so the shop's policy
    // statement opened with an empty box at the moment of paying.
    const font = await fs.readFile(new URL('../../public/themes/default/fonts/iconly/iconly.css', import.meta.url), 'utf8');
    const { descriptor } = await loadSfc('frontend/checkout/checkout/CheckoutComponent.vue', {
        '/appService': { currencyFormat: () => '', onlyNumber: () => true },
        '/alertService': { error() {}, success() {} },
        '/pixelService': { beginCheckout() {} },
    });
    const markup = descriptor.template.content.replace(/<!--[\s\S]*?-->/g, '');
    for (const icon of new Set(markup.match(/\blab-[a-z-]+/g) || [])) {
        assert.ok(font.includes(`.${icon}:before`), `${icon} is not in iconly.css`);
    }
});

// ---- optional item from the storefront lane's needs-other-lane -------------

test('stepping on to the address or payment step with an emptied cart goes back to the cart', async () => {
    // mounted() checks the cart only when the wrapper first appears.
    const wrapper = await loadSfc('frontend/checkout/CheckoutComponent.vue', {
        '/router': { go() {} },
    });
    const pushed = [];
    const ctx = {
        ...wrapper.component.data.call({ $route: { path: '/checkout' } }),
        ...wrapper.component.methods,
        cartEmpty: true,
        $route: { name: 'frontend.checkout.checkout', path: '/checkout' },
        $router: { push: (to) => pushed.push(to.name) },
        $store: { dispatch: () => Promise.resolve({ status: true }) },
    };
    const onRoute = wrapper.component.watch.$route.bind(ctx);

    onRoute({ name: 'frontend.checkout.checkout', path: '/checkout' }, {});
    assert.deepEqual(pushed, ['frontend.checkout.cartList']);

    pushed.length = 0;
    onRoute({ name: 'frontend.checkout.payment', path: '/payment' }, {});
    assert.deepEqual(pushed, ['frontend.checkout.cartList']);
});

test('leaving checkout for the order page is not hijacked by the empty cart', async () => {
    // A placed order clears the cart, and the SPA then routes to the order
    // page: sending that to the cart step would lose the order confirmation.
    const wrapper = await loadSfc('frontend/checkout/CheckoutComponent.vue', { '/router': { go() {} } });
    const pushed = [];
    const ctx = {
        ...wrapper.component.data.call({ $route: { path: '/payment' } }),
        ...wrapper.component.methods,
        cartEmpty: true,
        $route: { name: 'frontend.account.orderDetails', path: '/account/order-details/11' },
        $router: { push: (to) => pushed.push(to.name) },
        $store: { dispatch: () => Promise.resolve({ status: true }) },
    };

    wrapper.component.watch.$route.call(ctx, { name: 'frontend.account.orderDetails', path: '/account/order-details/11' }, {});
    assert.deepEqual(pushed, []);
});

test('a cart with something in it is left alone on every step', async () => {
    const wrapper = await loadSfc('frontend/checkout/CheckoutComponent.vue', { '/router': { go() {} } });
    const pushed = [];
    const ctx = {
        ...wrapper.component.data.call({ $route: { path: '/checkout' } }),
        ...wrapper.component.methods,
        cartEmpty: false,
        $route: { name: 'frontend.checkout.payment', path: '/payment' },
        $router: { push: (to) => pushed.push(to.name) },
        $store: { dispatch: () => Promise.resolve({ status: true }) },
    };

    wrapper.component.watch.$route.call(ctx, { name: 'frontend.checkout.payment', path: '/payment' }, {});
    assert.deepEqual(pushed, []);
});
