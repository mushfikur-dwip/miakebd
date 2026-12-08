import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { compileTemplate, parse } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as serverRenderer from 'vue/server-renderer';
import { createMemoryHistory, createRouter, RouterView } from 'vue-router';
import statusEnum from '../../resources/js/enums/modules/statusEnum.js';

const emptyComponent = { render: () => null };

// Compile the production templates as well as their component options. Only
// unrelated child widgets are replaced; router-links use the real Vue router.
async function loadRenderedComponent(path) {
    const url = new URL(path, import.meta.url);
    const { descriptor } = parse(await fs.readFile(url, 'utf8'));
    const script = await transform(descriptor.script.content, { format: 'cjs' });
    const options = { exports: {} };
    vm.runInNewContext(script.code, {
        module: options,
        exports: options.exports,
        require: name => name.endsWith('/statusEnum') ? statusEnum : {},
    });
    const component = options.exports.default;
    const template = compileTemplate({
        filename: url.pathname,
        id: component.name,
        source: descriptor.template.content,
        ssr: true,
        ssrCssVars: [],
    });
    assert.deepEqual(template.errors, []);
    const { code } = await transform(template.code, { format: 'cjs' });
    const module = { exports: {} };
    vm.runInNewContext(code, {
        module,
        exports: module.exports,
        require: (name) => name === 'vue' ? Vue : serverRenderer,
    });
    return {
        ...component,
        components: Object.fromEntries(Object.keys(component.components).map(name => [name, emptyComponent])),
        ssrRender: module.exports.ssrRender,
    };
}

const brandComponent = await loadRenderedComponent('../../resources/js/components/frontend/home/ProductBrandComponent.vue');
const productComponent = await loadRenderedComponent('../../resources/js/components/frontend/product/ProductComponent.vue');

async function routerFor(path) {
    // Lower lazy imports so the actual route table can run in Node without
    // importing browser widgets or requiring a .vue loader.
    const source = await fs.readFile(new URL('../../resources/js/router/modules/frontendRoutes.js', import.meta.url), 'utf8');
    const { code } = await transform(source, { format: 'cjs', supported: { 'dynamic-import': false } });
    const module = { exports: {} };
    vm.runInNewContext(code, {
        module,
        exports: module.exports,
        require(name) {
            if (name.endsWith('/home/ProductBrandComponent')) return brandComponent;
            if (name.endsWith('/product/ProductComponent')) return productComponent;
            return emptyComponent;
        },
    });
    const router = createRouter({ history: createMemoryHistory(), routes: module.exports.default });
    await router.push(path);
    await router.isReady();
    return router;
}

const brands = Array.from({ length: 22 }, (_, index) => ({
    id: index + 1,
    name: `Brand ${String(index + 1).padStart(2, '0')}`,
    slug: `brand-${index + 1}`,
    cover: '/images/default/product.png',
}));
brands[0].name = 'Dot & Key';
brands[16].name = 'CeraVe';
brands[17].name = 'CeraVe Baby';
brands[21] = { ...brands[21], name: 'Legacy Brand', slug: null };

function storeFor(records, pageBrand = null) {
    return {
        getters: {
            'frontendProductBrand/lists': records,
            'frontendProduct/categoryWiseBrand': pageBrand,
            'frontendProduct/categoryWiseProductPagination': {},
            'frontendProduct/categoryWiseProducts': [],
            'frontendProduct/categoryWiseBands': [],
            'frontendProduct/categoryWiseVariations': {},
            'frontendProductCategory/ancestorsAndSelf': [],
        },
    };
}

async function render(router, { records = brands, homepage = false, search, pageBrand = null, state = {} } = {}) {
    const app = Vue.createSSRApp({
        render: () => homepage ? Vue.h(brandComponent) : Vue.h(RouterView),
    });
    app.use(router);
    app.config.globalProperties.$store = storeFor(records, pageBrand);
    app.config.globalProperties.$t = key => ({
        'label.shop_by_brand': 'Shop By Brand',
        'label.show_more': 'Show More',
        'label.all_brands': 'All brands',
    }[key] || key);
    app.directive('reveal', { getSSRProps: () => ({}) });
    app.mixin({
        created() {
            if (this.$options.name === brandComponent.name) {
                Object.assign(this, state);
                if (search !== undefined) this.search = search;
            }
        },
    });
    return serverRenderer.renderToString(app);
}

function links(html) {
    return [...html.matchAll(/<a\b([^>]*)>([\s\S]*?)<\/a>/g)].map(([, attributes, content]) => ({
        href: attributes.match(/\bhref="([^"]*)"/)?.[1].replaceAll('&amp;', '&'),
        text: content.replace(/<[^>]*>/g, ' ').replaceAll('&amp;', '&').replace(/\s+/g, ' ').trim(),
    }));
}

const brandLinks = html => links(html).filter(link => link.href?.startsWith('/brand/') || link.href?.startsWith('/product?brand='));

function productRequests(router) {
    const requests = [];
    const context = {
        ...productComponent.data(),
        ...productComponent.methods,
        $route: router.currentRoute.value,
        $store: {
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

test('homepage Show More opens the full brand directory before any product listing', async () => {
    const router = await routerFor('/');
    const homepage = await render(router, { homepage: true });
    assert.equal(brandLinks(homepage).length, 16);
    assert.ok(!homepage.includes('CeraVe Baby'));
    const showMore = links(homepage).find(link => link.text === 'Show More');
    assert.equal(showMore?.href, '/brands');

    await router.push(showMore.href);
    assert.equal(router.currentRoute.value.name, 'frontend.brands');
    const directory = await render(router);
    assert.match(directory, /<h1\b[^>]*>\s*All brands\s*<\/h1>/);
    assert.equal(brandLinks(directory).length, brands.length);
    assert.ok(directory.includes('CeraVe Baby'));
    assert.ok(directory.includes('Legacy Brand'));
    assert.ok(!links(directory).some(link => link.text === 'Show More'));
});

test('brand directory search matches names regardless of case and surrounding spaces', async () => {
    const router = await routerFor('/brands');
    const directory = await render(router, { search: '  CeRaVe  ' });
    assert.deepEqual(brandLinks(directory).map(link => link.href), ['/brand/brand-17', '/brand/brand-18']);
    assert.match(directory, /<input\b[^>]*type="search"/);
});

test('directory still offers a single available brand and stays visible for an empty search result', async () => {
    const router = await routerFor('/brands');
    assert.equal(brandLinks(await render(router, { records: [brands[21]] })).length, 1);
    const empty = await render(router, { records: [] });
    assert.match(empty, /role="status"[^>]*>\s*message.no_brands_available\s*<\/p>/);
    const noMatches = await render(router, { search: 'not-an-existing-brand' });
    assert.equal(brandLinks(noMatches).length, 0);
    assert.match(noMatches, /<h1\b[^>]*>\s*All brands\s*<\/h1>/);
    assert.match(noMatches, /<input\b[^>]*type="search"/);
    assert.match(noMatches, /role="status"[^>]*>\s*message.no_brands_found\s*<\/p>/);
});

test('failed brand requests show a retry control and a successful retry restores the directory', async () => {
    const router = await routerFor('/brands');
    const requests = [];
    let finishRetry;
    const context = {
        ...brandComponent.data(),
        showAll: true,
        ...brandComponent.methods,
        $store: {
            dispatch(action, payload) {
                requests.push({ action, payload });
                return requests.length === 1
                    ? Promise.reject(new Error('Temporary network failure'))
                    : new Promise(resolve => { finishRetry = resolve; });
            },
        },
    };
    await context.loadBrands();
    assert.equal(context.failed, true);
    assert.equal(context.loading.isActive, false);
    const failure = await render(router, { state: { failed: context.failed, loading: context.loading } });
    assert.match(failure, /role="alert"/);
    assert.match(failure, /message.brand_list_load_error/);
    assert.match(failure, /<button\b[^>]*>\s*button.try_again\s*<\/button>/);
    assert.equal(brandLinks(failure).length, 0);

    const retry = context.loadBrands();
    assert.equal(context.failed, false);
    assert.equal(context.loading.isActive, true);
    finishRetry();
    await retry;
    assert.equal(context.failed, false);
    assert.equal(context.loading.isActive, false);
    for (const request of requests) {
        assert.equal(request.action, 'frontendProductBrand/lists');
        assert.equal(request.payload.paginate, 0);
        assert.equal(request.payload.order_column, 'name');
        assert.equal(request.payload.status, statusEnum.ACTIVE);
    }
    const restored = await render(router, { state: { failed: context.failed, loading: context.loading } });
    assert.equal(brandLinks(restored).length, brands.length);
    assert.ok(!restored.includes('role="alert"'));
});

test('choosing a directory brand requests only that brand and offers a return to all brands', async () => {
    const router = await routerFor('/brands');
    const card = brandLinks(await render(router)).find(link => link.href === '/brand/brand-17');
    assert.ok(card?.text.includes('CeraVe'));
    await router.push(card.href);
    assert.equal(router.currentRoute.value.name, 'frontend.brand');
    assert.equal(router.currentRoute.value.matched.at(-1).components.default, productComponent);

    const { context, requests } = productRequests(router);
    assert.equal(requests[0].action, 'frontendProduct/categoryWiseProducts');
    assert.equal(requests[0].payload.brand_slug, 'brand-17');
    assert.equal(requests[0].payload.category, null);
    await context.products(2);
    assert.equal(requests[1].payload.brand_slug, 'brand-17');
    assert.equal(requests[1].payload.page, 2);

    const page = await render(router, { pageBrand: brands[16] });
    const allBrands = links(page).find(link => link.text === 'All brands');
    assert.equal(allBrands?.href, '/brands');
    await router.push(allBrands.href);
    assert.equal(brandLinks(await render(router)).length, brands.length);
});

test('directory brands without a slug retain their numeric product filter', async () => {
    const router = await routerFor('/brands');
    const legacy = brandLinks(await render(router)).find(link => link.text.includes('Legacy Brand'));
    assert.equal(legacy?.href, '/product?brand=22');
    await router.push(legacy.href);
    assert.equal(router.currentRoute.value.name, 'frontend.product');
    const { requests } = productRequests(router);
    assert.equal(requests[0].payload.brand_slug, null);
    assert.deepEqual(JSON.parse(requests[0].payload.brand), ['22']);
});
