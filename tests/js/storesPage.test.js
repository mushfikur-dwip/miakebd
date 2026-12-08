import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { compileTemplate, parse } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as serverRenderer from 'vue/server-renderer';
import { createMemoryHistory, createRouter } from 'vue-router';

// /stores: the Rangpur store page the app renders from GET frontend/stores -
// both outlets with address, map link and phone, the Korean brands in stock,
// and the questions, so what the shopper sees is what the server's crawler
// block and FAQPage markup already said.
const payload = {
    title: 'Suglow Stores in Rangpur — Authentic Korean & Imported Cosmetics',
    description: 'Two cosmetics shops in Rangpur City.',
    heading: 'Suglow stores in Rangpur',
    intro: ['Looking for authentic Korean cosmetics in Rangpur? Suglow runs two outlets.'],
    stores: [
        { id: 'ramc', name: 'Suglow — RAMC Shopping Complex Outlet', short: 'RAMC Shopping Complex', street: 'Shop No. 52, Level 1, RAMC Shopping Complex', landmark: 'Level 1 of the RAMC Shopping Complex, Rangpur City', locality: 'Rangpur', postal_code: '5400', maps_url: 'https://www.google.com/maps/search/?api=1&query=Suglow%2C%20RAMC', phone: '+8801709786330', phone_text: '01709786330' },
        { id: 'prime', name: 'Suglow — Prime Medical College Gate Outlet', short: 'Prime Medical College Gate', street: 'Prime Medical College Gate, Badarganj Road', landmark: 'At the gate of Prime Medical College', locality: 'Rangpur', postal_code: '5400', maps_url: 'https://www.google.com/maps/search/?api=1&query=Suglow%2C%20Prime', phone: '+8801709786330', phone_text: '01709786330' },
    ],
    brands_heading: 'Korean skincare brands in our Rangpur stores',
    brands: [{ name: 'Cosrx', path: '/brand/cosrx', count: 2 }],
    korean_path: '/korean-skincare',
    japanese_heading: 'Japanese skincare brands in our Rangpur stores',
    japanese_brands: [{ name: 'Skin Aqua', path: '/brand/skin-aqua', count: 3 }],
    japanese_path: '/japanese-skincare',
    categories: [{ name: 'Skin Care', path: '/product-category/skin-care' }],
    faqs: [{ question: 'Which is the best place to buy Korean cosmetics in Rangpur?', answer: "Suglow's two outlets in Rangpur City." }],
};

const axiosCalls = [];
const fakeAxios = {
    get(url) {
        axiosCalls.push(url);
        return Promise.resolve({ data: { data: payload } });
    },
};
const heads = [];

async function loadRenderedComponent(path) {
    const url = new URL(path, import.meta.url);
    const { descriptor } = parse(await fs.readFile(url, 'utf8'));
    const script = await transform(descriptor.script.content, { format: 'cjs' });
    const options = { exports: {} };
    vm.runInNewContext(script.code, {
        module: options,
        exports: options.exports,
        require(name) {
            if (name === 'axios') return fakeAxios;
            if (name === 'vue') return Vue;
            if (name === '@vueuse/head') return { useHead: head => heads.push(head) };
            return {};
        },
    });
    const component = options.exports.default;
    const template = compileTemplate({ filename: url.pathname, id: component.name, source: descriptor.template.content, ssr: true, ssrCssVars: [] });
    assert.deepEqual(template.errors, []);
    const { code } = await transform(template.code, { format: 'cjs' });
    const module = { exports: {} };
    vm.runInNewContext(code, { module, exports: module.exports, require: name => name === 'vue' ? Vue : serverRenderer });
    return { ...component, ssrRender: module.exports.ssrRender };
}

const storesComponent = await loadRenderedComponent('../../resources/js/components/frontend/stores/StoresComponent.vue');

async function routerFor(path) {
    const source = await fs.readFile(new URL('../../resources/js/router/modules/frontendRoutes.js', import.meta.url), 'utf8');
    const { code } = await transform(source, { format: 'cjs', supported: { 'dynamic-import': false } });
    const module = { exports: {} };
    vm.runInNewContext(code, {
        module, exports: module.exports,
        require: name => name.endsWith('/stores/StoresComponent') ? storesComponent : { render: () => null },
    });
    const router = createRouter({ history: createMemoryHistory(), routes: module.exports.default });
    await router.push(path);
    await router.isReady();
    return router;
}

test('the router serves /stores with the stores component', async () => {
    const router = await routerFor('/stores');
    assert.equal(router.currentRoute.value.name, 'frontend.stores');
    assert.equal(router.currentRoute.value.matched.at(-1).components.default, storesComponent);
});

test('the page renders both outlets, the brands, the Korean page link and the questions from the API', async () => {
    axiosCalls.length = 0;
    const router = await routerFor('/stores');
    const app = Vue.createSSRApp({ render: () => Vue.h(storesComponent) });
    app.use(router);
    app.config.globalProperties.$t = key => key;
    app.mixin({
        created() {
            if (this.$options.name === storesComponent.name) {
                this.page = payload;
            }
        },
    });
    const html = await serverRenderer.renderToString(app);

    assert.match(html, /<h1[^>]*>\s*Suglow stores in Rangpur\s*<\/h1>/);
    assert.match(html, /Shop No\. 52, Level 1, RAMC Shopping Complex/);
    assert.match(html, /Prime Medical College Gate, Badarganj Road/);
    assert.match(html, /href="https:\/\/www\.google\.com\/maps\/search\/\?api=1&amp;query=Suglow%2C%20RAMC"/);
    assert.match(html, /href="tel:\+8801709786330"/);
    assert.match(html, /<a[^>]+href="\/brand\/cosrx"[^>]*>/);
    assert.match(html, /<a[^>]+href="\/korean-skincare"[^>]*>/);
    assert.match(html, /Japanese skincare brands in our Rangpur stores/);
    assert.match(html, /<a[^>]+href="\/brand\/skin-aqua"[^>]*>/);
    assert.match(html, /<a[^>]+href="\/japanese-skincare"[^>]*>/);
    assert.match(html, /<a[^>]+href="\/product-category\/skin-care"[^>]*>/);
    assert.match(html, /Which is the best place to buy Korean cosmetics in Rangpur\?/);
});

test('mounting asks the API once and sets the tab title from the answer', async () => {
    axiosCalls.length = 0;
    heads.length = 0;
    const context = {
        ...storesComponent.data(),
        ...storesComponent.methods,
        seoHead: null,
    };
    for (const [name, getter] of Object.entries(storesComponent.computed || {})) {
        Object.defineProperty(context, name, { get: () => getter.call(context) });
    }
    storesComponent.mounted.call(context);
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(axiosCalls, ['frontend/stores']);
    assert.equal(context.page.heading, 'Suglow stores in Rangpur');
    assert.equal(context.seoHead.title, 'Suglow Stores in Rangpur — Authentic Korean & Imported Cosmetics');
    assert.equal(context.seoHead.meta[0].content, 'Two cosmetics shops in Rangpur City.');
});
