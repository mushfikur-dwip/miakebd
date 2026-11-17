import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { compileTemplate, parse } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as serverRenderer from 'vue/server-renderer';
import { createMemoryHistory, createRouter } from 'vue-router';
import statusEnum from '../../resources/js/enums/modules/statusEnum.js';
import menuSectionEnum from '../../resources/js/enums/modules/menuSectionEnum.js';
import phoneService from '../../resources/js/services/phoneService.js';

// /product-type/:typeSlug and /concern/:concernSlug: the listing component
// reads the slug, asks the API for that collection, and shows its intro and
// questions; the footer links the biggest types.
const emptyComponent = { render: () => null };
const axiosCalls = [];
// The published origin pages (/korean-skincare ...); empty until a test fills it.
const originPages = [];
const fakeAxios = {
    get(url) {
        axiosCalls.push(url);
        if (url === 'frontend/collection/origin') {
            return Promise.resolve({ data: { data: originPages.slice() } });
        }
        if (url === 'frontend/collection/type') {
            return Promise.resolve({ data: { data: [
                { name: 'Serum', path: '/product-type/serum', count: 41 },
                { name: 'Face Wash', path: '/product-type/face-wash', count: 30 },
            ] } });
        }
        return Promise.resolve({ data: { data: [] } });
    },
};

async function loadRenderedComponent(path, stubs = {}) {
    const url = new URL(path, import.meta.url);
    const { descriptor } = parse(await fs.readFile(url, 'utf8'));
    const script = await transform(descriptor.script.content, { format: 'cjs' });
    const options = { exports: {} };
    vm.runInNewContext(script.code, {
        module: options,
        exports: options.exports,
        require(name) {
            if (name === 'axios') return fakeAxios;
            if (name === 'lodash' || name === 'lodash/forEach') return (list, fn) => (list || []).forEach(fn);
            if (name.endsWith('/statusEnum')) return statusEnum;
            if (name.endsWith('/menuSectionEnum')) return menuSectionEnum;
            if (name.endsWith('/phoneService')) return phoneService;
            return stubs[name] || {};
        },
    });
    const component = options.exports.default;
    const template = compileTemplate({ filename: url.pathname, id: component.name, source: descriptor.template.content, ssr: true, ssrCssVars: [] });
    assert.deepEqual(template.errors, []);
    const { code } = await transform(template.code, { format: 'cjs' });
    const module = { exports: {} };
    vm.runInNewContext(code, { module, exports: module.exports, require: name => name === 'vue' ? Vue : serverRenderer });
    return {
        ...component,
        components: Object.fromEntries(Object.keys(component.components || {}).map(name => [name, emptyComponent])),
        ssrRender: module.exports.ssrRender,
    };
}

const productComponent = await loadRenderedComponent('../../resources/js/components/frontend/product/ProductComponent.vue');
const footerComponent = await loadRenderedComponent('../../resources/js/components/layouts/frontend/FrontendFooterComponent.vue');

async function routerFor(path) {
    const source = await fs.readFile(new URL('../../resources/js/router/modules/frontendRoutes.js', import.meta.url), 'utf8');
    const { code } = await transform(source, { format: 'cjs', supported: { 'dynamic-import': false } });
    const module = { exports: {} };
    vm.runInNewContext(code, {
        module, exports: module.exports,
        require: name => name.endsWith('/product/ProductComponent') ? productComponent : emptyComponent,
    });
    const router = createRouter({ history: createMemoryHistory(), routes: module.exports.default });
    await router.push(path);
    await router.isReady();
    return router;
}

function listingContext(router) {
    const requests = [];
    const context = {
        ...productComponent.data(),
        ...productComponent.methods,
        $route: router.currentRoute.value,
        $store: {
            getters: { 'frontendProductCategory/ancestorsAndSelf': [] },
            dispatch(action, payload) {
                requests.push({ action, payload: structuredClone(payload) });
                return Promise.resolve({ data: { data: { max_price: 500 } } });
            },
        },
    };
    for (const [name, getter] of Object.entries(productComponent.computed)) {
        Object.defineProperty(context, name, { get: () => getter.call(context) });
    }
    productComponent.mounted.call(context);
    return { context, requests };
}

test('the router knows the type and concern pages and the listing asks for that collection', async () => {
    const type = await routerFor('/product-type/serum');
    assert.equal(type.currentRoute.value.name, 'frontend.productType');
    assert.equal(type.currentRoute.value.matched.at(-1).components.default, productComponent);
    const serum = listingContext(type);
    assert.equal(serum.context.seoType, 'type');
    assert.equal(serum.context.seoSlug, 'serum');
    const listing = serum.requests.find(request => request.action === 'frontendProduct/categoryWiseProducts');
    assert.equal(listing.payload.type, 'serum');
    assert.equal(listing.payload.concern, null);
    assert.equal(listing.payload.brand_slug, null);

    const concern = await routerFor('/concern/acne');
    assert.equal(concern.currentRoute.value.name, 'frontend.concern');
    const acne = listingContext(concern);
    assert.equal(acne.context.seoType, 'concern');
    assert.equal(acne.context.seoSlug, 'acne');
    assert.equal(acne.requests.find(request => request.action === 'frontendProduct/categoryWiseProducts').payload.concern, 'acne');

    const brand = listingContext(await routerFor('/brand/cerave'));
    assert.equal(brand.context.seoType, 'brand');
    assert.equal(brand.requests.find(request => request.action === 'frontendProduct/categoryWiseProducts').payload.type, null);
});

test('the router knows the origin pages and the listing asks for that origin', async () => {
    const korean = await routerFor('/korean-skincare');
    assert.equal(korean.currentRoute.value.name, 'frontend.origin.korean-skincare');
    assert.equal(korean.currentRoute.value.matched.at(-1).components.default, productComponent);
    const listing = listingContext(korean);
    assert.equal(listing.context.seoType, 'origin');
    assert.equal(listing.context.seoSlug, 'korean-skincare');
    const request = listing.requests.find(request => request.action === 'frontendProduct/categoryWiseProducts');
    assert.equal(request.payload.origin, 'korean-skincare');
    assert.equal(request.payload.type, null);
    assert.equal(request.payload.brand_slug, null);

    const japanese = await routerFor('/japanese-skincare');
    assert.equal(listingContext(japanese).context.seoSlug, 'japanese-skincare');

    // The plain listing and a type page send no origin.
    const serum = listingContext(await routerFor('/product-type/serum'));
    assert.equal(serum.context.seoType, 'type');
    assert.equal(serum.requests.find(request => request.action === 'frontendProduct/categoryWiseProducts').payload.origin, null);
});

test('the router knows the /best pages and the listing asks for that collection', async () => {
    const best = await routerFor('/best/sunscreen-for-oil-control');
    assert.equal(best.currentRoute.value.name, 'frontend.best');
    const listing = listingContext(best);

    // Without this the intro was never fetched and the h1 read "Explore All
    // Products" on a page titled "Best Sunscreen for Oil Control".
    assert.equal(listing.context.seoType, 'best');
    assert.equal(listing.context.seoSlug, 'sunscreen-for-oil-control');

    const request = listing.requests.find(request => request.action === 'frontendProduct/categoryWiseProducts');
    assert.equal(request.payload.type, 'sunscreen');
    assert.equal(request.payload.concern, 'oil-control');

    // The loaded collection heads the page, as on a type or concern page.
    listing.context.onCollectionLoaded({ name: 'Best Sunscreen for Oil Control' });
    assert.equal(listing.context.collectionName, 'Best Sunscreen for Oil Control');

    // A category listing still heads itself.
    const category = listingContext(await routerFor('/product-category/skin-care'));
    assert.equal(category.context.seoType, 'category');
    category.context.onCollectionLoaded({ name: 'Skin Care' });
    assert.equal(category.context.collectionName, null);
});

test('the footer renders a Shop by type column from the collection API', async () => {
    const router = await routerFor('/');
    const app = Vue.createSSRApp({ render: () => Vue.h(footerComponent) });
    app.use(router);
    app.config.globalProperties.$store = { getters: { 'frontendProductSection/lists': [], 'frontendSetting/lists': {} }, dispatch: () => Promise.resolve({ data: { data: [] } }) };
    app.config.globalProperties.$t = key => key;
    app.directive('reveal', { getSSRProps: () => ({}) });
    app.mixin({
        created() {
            if (this.$options.name === footerComponent.name) {
                this.shopByTypes = [
                    { name: 'Serum', path: '/product-type/serum', count: 41 },
                    { name: 'Face Wash', path: '/product-type/face-wash', count: 30 },
                ];
            }
        },
    });
    const html = await serverRenderer.renderToString(app);
    assert.match(html, /label\.shop_by_type/);
    assert.match(html, /<a[^>]+href="\/product-type\/serum"[^>]*>\s*Serum\s*<\/a>/);
    assert.match(html, /<a[^>]+href="\/product-type\/face-wash"[^>]*>\s*Face Wash\s*<\/a>/);
});

test('the footer loads the biggest twelve types when it mounts', async () => {
    axiosCalls.length = 0;
    const context = {
        ...footerComponent.data(),
        ...footerComponent.methods,
        $store: { dispatch: () => Promise.resolve({ data: { data: [] } }), getters: {} },
    };
    for (const [name, getter] of Object.entries(footerComponent.computed || {})) {
        Object.defineProperty(context, name, { get: () => getter.call(context) });
    }
    footerComponent.mounted.call(context);
    await new Promise(resolve => setImmediate(resolve));
    assert.ok(axiosCalls.includes('frontend/collection/type'), axiosCalls.join(', '));
    assert.deepEqual(Array.from(context.shopByTypes, type => type.path), ['/product-type/serum', '/product-type/face-wash']);
    assert.ok(context.shopByTypes.length <= 12);
});

test('the footer puts the published origin pages first in Shop by type', async () => {
    originPages.push({ name: 'Korean Skincare', path: '/korean-skincare', count: 78 });
    try {
        axiosCalls.length = 0;
        const context = {
            ...footerComponent.data(),
            ...footerComponent.methods,
            $store: { dispatch: () => Promise.resolve({ data: { data: [] } }), getters: {} },
        };
        for (const [name, getter] of Object.entries(footerComponent.computed || {})) {
            Object.defineProperty(context, name, { get: () => getter.call(context) });
        }
        footerComponent.mounted.call(context);
        await new Promise(resolve => setImmediate(resolve));
        await new Promise(resolve => setImmediate(resolve));
        assert.ok(axiosCalls.includes('frontend/collection/origin'), axiosCalls.join(', '));
        assert.deepEqual(Array.from(context.shopByTypes, type => type.path), ['/korean-skincare', '/product-type/serum', '/product-type/face-wash']);
    } finally {
        originPages.length = 0;
    }
});
