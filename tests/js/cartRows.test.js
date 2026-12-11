import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as renderer from 'vue/server-renderer';

// The cart step. Three things it has to get right: a shopper can get back to a
// product from its row, an empty cart offers no way into checkout (it mints a
// guest account and ends in a developer error), and a line the shop can no
// longer sell says so on the row instead of failing at Confirm Order.
const file = new URL('../../resources/js/components/frontend/checkout/cartList/CartListComponent.vue', import.meta.url);
const source = await fs.readFile(file, 'utf8');
const { descriptor } = parse(source);
const script = { exports: {} };
vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs' })).code, {
    module: script, exports: script.exports,
    require(name) {
        if (name.endsWith('/appService')) return { currencyFormat: (amount) => String(amount), onlyNumber: () => true };
        if (name.endsWith('/alertService')) return { error() {} };
        if (name.endsWith('/quantityControl')) return { normalizeQuantity: (value) => value, quantityAtLimit: () => false };
        return {};
    },
});
const component = script.exports.default;

const line = (overrides = {}) => ({
    name: 'Night cream',
    slug: 'night-cream',
    image: '/cream.jpg',
    product_id: 7,
    variation_id: 0,
    price: 1200,
    old_price: 1200,
    discount: 0,
    quantity: 1,
    total: 1200,
    ...overrides,
});

async function renderCart(carts) {
    const compiled = compileTemplate({ filename: file.pathname, id: 'cart', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
    assert.deepEqual(compiled.errors, []);
    const template = { exports: {} };
    vm.runInNewContext((await transform(compiled.code, { format: 'cjs' })).code, {
        module: template, exports: template.exports,
        require: (name) => name === 'vue' ? Vue : renderer,
    });
    const empty = { render: () => null };
    const rendered = {
        ...component,
        ssrRender: template.exports.ssrRender,
        components: Object.fromEntries(Object.keys(component.components).map((name) => [name, empty])),
        // The store is read through computed properties; the component's own
        // mounted() re-pricing does not run under server rendering.
        computed: { ...component.computed, setting: () => ({}), authStatus: () => false, carts: () => carts, total: () => 1200 },
        mounted() {},
    };
    const app = Vue.createSSRApp(rendered);
    app.config.globalProperties.$t = (key) => key;
    app.component('RouterLink', {
        props: ['to'],
        setup: (props, { slots }) => () => Vue.h('a', { href: `${props.to.name}:${props.to.params ? props.to.params.slug : ''}` }, slots.default ? slots.default() : []),
    });

    return renderer.renderToString(app);
}

test('every cart row links back to its product', async () => {
    const html = await renderCart([line()]);

    assert.match(html, /<a href="frontend\.product\.details:night-cream"/);
});

test('a line saved before the slug existed still renders, without a link', async () => {
    const html = await renderCart([line({ slug: null, name: 'Old line' })]);

    assert.match(html, /Old line/);
    assert.doesNotMatch(html, /frontend\.product\.details/);
});

test('an empty cart offers no way into checkout', async () => {
    const empty = await renderCart([]);
    assert.doesNotMatch(empty, /frontend\.checkout\.checkout/);

    const filled = await renderCart([line()]);
    assert.match(filled, /frontend\.checkout\.checkout/);
});

test('the summary panel offers checkout only with something in the cart', () => {
    const action = descriptor.template.content.match(/<template #action>[\s\S]*?<\/template>/);
    assert.ok(action, 'the summary still has an action slot');
    assert.match(action[0], /carts\.length > 0/);
});

test('a line the shop can no longer sell says so on the row', async () => {
    const html = await renderCart([line({ unavailable: true })]);

    assert.match(html, /label\.stock_out/);
    assert.doesNotMatch(await renderCart([line()]), /label\.stock_out/);
});

// The header drawer draws the same lines; it has to offer the same way back.
test('the cart drawer rows link back to their product', async () => {
    const drawer = new URL('../../resources/js/components/layouts/frontend/FrontendCartComponent.vue', import.meta.url);
    const parsed = parse(await fs.readFile(drawer, 'utf8'));
    assert.deepEqual(parsed.errors, []);
    const compiled = compileTemplate({ filename: drawer.pathname, id: 'drawer', source: parsed.descriptor.template.content, ssr: true, ssrCssVars: [] });
    assert.deepEqual(compiled.errors, []);
    assert.match(
        parsed.descriptor.template.content,
        /<router-link v-if="cart\.slug" :to="\{ name: 'frontend\.product\.details', params: \{ slug: cart\.slug \} \}"/,
    );
});
