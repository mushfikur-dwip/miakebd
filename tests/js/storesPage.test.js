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
    title: 'Cosmetics & Korean Skincare Shop in Rangpur — Suglow (2 Outlets)',
    description: 'Two cosmetics shops in Rangpur City.',
    heading: 'Suglow — cosmetics and Korean skincare shops in Rangpur',
    crumb: 'Stores in Rangpur',
    intro: ['Looking for authentic Korean cosmetics in Rangpur? Suglow runs two outlets.'],
    stores: [
        { id: 'ramc', name: 'Suglow — RAMC Shopping Complex Outlet', short: 'RAMC Shopping Complex', street: 'Shop No. 52, Level 1, RAMC Shopping Complex', landmark: 'Level 1 of the RAMC Shopping Complex, Rangpur City', locality: 'Rangpur', postal_code: '5400', hours_text: 'Tuesday to Sunday, 10:00 AM – 10:00 PM; closed on Monday', hours_bn: 'মঙ্গলবার থেকে রবিবার সকাল ১০টা – রাত ১০টা, সোমবার বন্ধ', maps_url: 'https://maps.app.goo.gl/ncvBDqJCiZWCJb7J8', place_url: 'https://www.google.com/maps?cid=11244613786555417374', embed_url: 'https://www.google.com/maps/embed?pb=!1m18!1sRAMC', directions_url: 'https://www.google.com/maps/dir/?api=1&destination=Suglow%2C%20RAMC&destination_place_id=ChIJD6ps0mox4zkRHoMYkKnkDJw', review_url: 'https://search.google.com/local/writereview?placeid=ChIJD6ps0mox4zkRHoMYkKnkDJw', phone: '+8801709786330', phone_text: '01709786330' },
        { id: 'prime', name: 'Suglow — Prime Medical College Gate Outlet', short: 'Prime Medical College Gate', street: 'Prime Medical College Gate, Badarganj Road', landmark: 'At the gate of Prime Medical College', locality: 'Rangpur', postal_code: '5400', hours_text: 'Every day, 10:00 AM – 11:00 PM', hours_bn: 'প্রতিদিন সকাল ১০টা – রাত ১১টা', maps_url: 'https://maps.app.goo.gl/emHbzJryL8esYD6M7', place_url: 'https://www.google.com/maps?cid=7834870936447791510', embed_url: 'https://www.google.com/maps/embed?pb=!1m18!1sPRIME', directions_url: 'https://www.google.com/maps/dir/?api=1&destination=Suglow%2C%20Prime&destination_place_id=ChIJhesIZwAz4zkRlrEAFJsNu2w', review_url: 'https://search.google.com/local/writereview?placeid=ChIJhesIZwAz4zkRlrEAFJsNu2w', phone: '+8801709786330', phone_text: '01709786330' },
    ],
    brands_heading: 'Korean skincare brands in our Rangpur stores',
    brands: [{ name: 'Cosrx', path: '/brand/cosrx', count: 2 }],
    korean_path: '/korean-skincare',
    japanese_heading: 'Japanese skincare brands in our Rangpur stores',
    japanese_brands: [{ name: 'Skin Aqua', path: '/brand/skin-aqua', count: 3 }],
    japanese_path: '/japanese-skincare',
    categories: [{ name: 'Skin Care', path: '/product-category/skin-care' }],
    faqs: [{ question: 'Which is the best place to buy Korean cosmetics in Rangpur?', answer: "Suglow's two outlets in Rangpur City." }],
    bangla: {
        heading: 'রংপুরে Suglow-এর কসমেটিকস শপ',
        intro: 'রংপুর শহরে Suglow-এর দুটি শোরুম আছে।',
        faqs: [{ question: 'রংপুরে সেরা কসমেটিকস শপ কোনটি?', answer: 'রংপুর শহরে Suglow-এর দুটি শোরুম আছে।' }],
    },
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

    assert.match(html, /<h1[^>]*>\s*Suglow — cosmetics and Korean skincare shops in Rangpur\s*<\/h1>/);
    assert.match(html, /Shop No\. 52, Level 1, RAMC Shopping Complex/);
    assert.match(html, /Prime Medical College Gate, Badarganj Road/);
    // The outlet's own Google listing: the owner's share link, directions
    // to it, its live map and its review form.
    assert.match(html, /href="https:\/\/maps\.app\.goo\.gl\/ncvBDqJCiZWCJb7J8"/);
    assert.match(html, /href="https:\/\/www\.google\.com\/maps\/dir\/\?api=1&amp;destination=Suglow%2C%20RAMC&amp;destination_place_id=ChIJD6ps0mox4zkRHoMYkKnkDJw"/);
    assert.match(html, /<iframe[^>]+src="https:\/\/www\.google\.com\/maps\/embed\?pb=!1m18!1sRAMC"[^>]*>/);
    assert.match(html, /<iframe[^>]+src="https:\/\/www\.google\.com\/maps\/embed\?pb=!1m18!1sPRIME"[^>]*>/);
    assert.equal((html.match(/<iframe[^>]+loading="lazy"/g) || []).length, 2, 'both maps wait until the shopper scrolls near them');
    assert.match(html, /href="https:\/\/search\.google\.com\/local\/writereview\?placeid=ChIJhesIZwAz4zkRlrEAFJsNu2w"[^>]*rel="noopener nofollow"/);
    assert.match(html, /Opening hours:<\/span>\s*Tuesday to Sunday, 10:00 AM – 10:00 PM; closed on Monday/);
    assert.match(html, /Every day, 10:00 AM – 11:00 PM/);
    assert.match(html, /প্রতিদিন সকাল ১০টা – রাত ১১টা/);
    // The trail keeps its short name; the heading is a sentence now.
    assert.match(html, /<span>Stores in Rangpur<\/span>/);
    // The Bangla block, marked as Bangla.
    assert.match(html, /<section[^>]+lang="bn"[^>]*>[\s\S]*রংপুরে Suglow-এর কসমেটিকস শপ[\s\S]*রংপুরে সেরা কসমেটিকস শপ কোনটি\?/);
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
    assert.equal(context.page.heading, 'Suglow — cosmetics and Korean skincare shops in Rangpur');
    assert.equal(context.seoHead.title, 'Cosmetics & Korean Skincare Shop in Rangpur — Suglow (2 Outlets)');
    assert.equal(context.seoHead.meta[0].content, 'Two cosmetics shops in Rangpur City.');
});
