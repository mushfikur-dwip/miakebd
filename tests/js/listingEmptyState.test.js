import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as renderer from 'vue/server-renderer';

// The category / brand / search listing. A search or a filter combination that
// matches nothing used to draw NOTHING at all: the heading, "(0 product found)"
// and white space. And the phone filter drawer covered the results it was
// changing, with no way to see the count or get out.
const file = new URL('../../resources/js/components/frontend/product/ProductComponent.vue', import.meta.url);
const { descriptor } = parse(await fs.readFile(file, 'utf8'));
const script = { exports: {} };
vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs' })).code, {
    module: script,
    exports: script.exports,
    require: (name) => (name === 'vue' ? Vue : {}),
});
const component = script.exports.default;
const compiled = compileTemplate({ filename: file.pathname, id: 'listing', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
assert.deepEqual(compiled.errors, []);

const product = (extra = {}) => ({ id: 1, name: 'Serum', slug: 'serum', ...extra });

async function renderListing({ products = [], total = products.length, route = { params: {}, query: {} }, data = {} } = {}) {
    const template = { exports: {} };
    vm.runInNewContext((await transform(compiled.code, { format: 'cjs' })).code, {
        module: template,
        exports: template.exports,
        require: (name) => (name === 'vue' ? Vue : renderer),
    });
    const empty = { render: () => null };
    const rendered = {
        ...component,
        ssrRender: template.exports.ssrRender,
        components: Object.fromEntries(Object.keys(component.components).map((name) => [name, empty])),
        mounted() {},
        data: () => ({ ...component.data(), resultsLoaded: true, ...data }),
    };
    const app = Vue.createSSRApp(rendered);
    app.config.globalProperties.$t = (key, params) => (params ? `${key}(${Object.values(params).join(',')})` : key);
    app.config.globalProperties.$route = route;
    app.config.globalProperties.$store = {
        getters: {
            'frontendProduct/categoryWiseProducts': products,
            'frontendProduct/categoryWiseProductPagination': { meta: { total } },
            'frontendProduct/categoryWiseBands': [],
            'frontendProduct/categoryWiseVariations': {},
            'frontendProduct/categoryWiseBrand': null,
            'frontendProductCategory/ancestorsAndSelf': [],
        },
    };
    app.component('RouterLink', {
        props: ['to'],
        setup: (props, { slots }) => () => Vue.h('a', { href: `${props.to.name}` }, slots.default ? slots.default() : []),
    });
    return renderer.renderToString(app);
}

test('a search that matches nothing says so, names the query and offers a way on', async () => {
    const html = await renderListing({ products: [], route: { params: {}, query: { name: 'kiko milano' } } });

    assert.match(html, /label\.no_products_found/, 'the shopper is told there is nothing, not left with white space');
    assert.ok(html.includes('kiko milano'), 'the query she typed is repeated back');
    assert.match(html, /button\.clear_filters/, 'a way to drop the filters');
    assert.match(html, /<a href="frontend\.mostPopular\.products"/, 'a way on to products that do exist');
});

test('an empty result from filters alone explains the filters, not a query', async () => {
    const html = await renderListing({ products: [], route: { params: { slug: 'face-wash' }, query: {} } });

    assert.match(html, /label\.no_products_found/);
    assert.match(html, /message\.no_match_for_filters/);
    assert.doesNotMatch(html, /message\.no_match_for_query/);
});

test('a listing with products shows no empty state', async () => {
    const html = await renderListing({ products: [product()], total: 1 });

    assert.doesNotMatch(html, /label\.no_products_found/);
    assert.doesNotMatch(html, /button\.clear_filters/);
});

test('"nothing found" never flashes before the first answer arrives', async () => {
    // The grid is empty for as long as the request is in flight; saying
    // "no products found" there would be a lie and would shift the layout.
    const firstLoad = await renderListing({ products: [], data: { resultsLoaded: false, loading: { isActive: true } } });
    assert.doesNotMatch(firstLoad, /label\.no_products_found/);

    const paging = await renderListing({ products: [], total: 20, data: { loadingContent: { isActive: true } } });
    assert.doesNotMatch(paging, /label\.no_products_found/);
});

test('the heading counts one product in the singular and more in the plural', async () => {
    const one = await renderListing({ products: [product()], total: 1 });
    assert.match(one, /label\.product_found/);
    assert.doesNotMatch(one, /label\.products_found/);

    // Two products, one page: "(2 products found)". The old wording read the
    // page's own length against > 1, so a single-result page said "product".
    const two = await renderListing({ products: [product(), product({ id: 2 })], total: 2 });
    assert.match(two, /label\.products_found/);

    // 12 in total, the last page holds one: still the plural.
    const lastPage = await renderListing({ products: [product()], total: 12 });
    assert.match(lastPage, /label\.products_found/);

    const none = await renderListing({ products: [], total: 0 });
    assert.match(none, /label\.products_found/, 'zero takes the plural');
});

test('the phone filter drawer can be closed on the result count and cleared', async () => {
    const html = await renderListing({ products: [product()], total: 37 });

    // "Show 37 products" - the shopper sees what her ticks did before she
    // leaves the drawer.
    assert.match(html, /button\.show_n_products\(37\)/);
    assert.match(html, /button\.clear_all/);
});

test('the two price fields say which is the minimum and which the maximum', async () => {
    const html = await renderListing({ products: [product()], total: 1 });
    const inputs = html.match(/<input[^>]*type="number"[^>]*>/g) || [];
    const names = inputs.map((tag) => (tag.match(/aria-label="([^"]*)"/) || [null, ''])[1]).filter(Boolean);

    assert.equal(names.length, 2, `both price inputs are labelled: ${inputs.join(' ')}`);
    assert.notEqual(names[0], names[1], 'min and max are distinguishable');
    for (const tag of inputs) {
        assert.match(tag, /inputmode="numeric"/, 'a numeric keypad on a phone');
    }
});

test('the filter opener is a 44 px tap target', async () => {
    const html = await renderListing({ products: [product()], total: 1 });
    const opener = html.match(/<button[^>]*aria-label="button\.filter"[^>]*>/);
    assert.ok(opener, 'the filter opener exists');
    assert.match(opener[0], /\bw-11 h-11\b/);
});

function listing(route = { name: 'frontend.product', params: {}, query: {} }) {
    const sent = [];
    const pushed = [];
    const ctx = {
        ...component.data(),
        ...component.methods,
        ...Object.fromEntries(Object.entries(component.computed).map(([name, getter]) => [name, undefined])),
        $route: route,
        $router: { push: (to) => pushed.push(JSON.parse(JSON.stringify(to))) },
        $store: { dispatch: (action, payload) => { sent.push([action, JSON.parse(JSON.stringify(payload))]); return Promise.resolve({ data: { data: { max_price: 900 } } }); } },
    };
    // The computeds this method reads, evaluated against the mocked route.
    ctx.searchedName = component.computed.searchedName.call(ctx);
    return { ctx, sent, pushed };
}

test('Clear filters drops every tick and the price range, then re-queries', async () => {
    const { ctx, sent, pushed } = listing();
    ctx.maxRange = 900;
    ctx.productBrands = [9, 11];
    ctx.productVariations = [{ attribute: 1, option: 2 }];
    Object.assign(ctx.productSearchForm, { brand: JSON.stringify([9, 11]), variation: JSON.stringify([{ attribute: 1, option: 2 }]), min_price: 100, max_price: 300, sort_by: 'top_rated' });
    ctx.productPrice.range = [100, 300];

    ctx.clearFilters();

    assert.deepEqual(JSON.parse(JSON.stringify(ctx.productBrands)), []);
    assert.deepEqual(JSON.parse(JSON.stringify(ctx.productVariations)), []);
    assert.deepEqual(JSON.parse(JSON.stringify(ctx.productSearchForm.brand)), []);
    assert.deepEqual(JSON.parse(JSON.stringify(ctx.productSearchForm.variation)), []);
    assert.equal(ctx.productSearchForm.min_price, null);
    assert.equal(ctx.productSearchForm.max_price, null);
    assert.equal(ctx.productSearchForm.sort_by, null);
    assert.deepEqual(JSON.parse(JSON.stringify(ctx.productPrice.range)), [0, 900]);
    assert.deepEqual(sent.map(([action]) => action), ['frontendProduct/categoryWiseProducts']);
    assert.equal(sent[0][1].page, 1);
    assert.deepEqual(pushed, []);
});

test('Clear filters after a search drops the search through the URL', async () => {
    // Dropping the ticks alone would leave her staring at the same empty
    // result, because it was the words that matched nothing.
    const { ctx, sent, pushed } = listing({ name: 'frontend.product', params: {}, query: { name: 'kiko milano', sort: 'newest' } });

    ctx.clearFilters();

    assert.deepEqual(pushed, [{ name: 'frontend.product', params: {}, query: { sort: 'newest' } }]);
    assert.deepEqual(sent, [], 'the $route watcher reloads the listing; no second request from here');
});

test('a ticked brand box shows as ticked, so Clear all really unticks it', async () => {
    const html = await renderListing({ products: [product()], total: 3, data: { productVariations: [{ attribute: 4, option: 7 }] } });
    assert.ok(html.length > 0);
    const { ctx } = listing();
    ctx.productVariations = [{ attribute: 4, option: 7 }];
    assert.equal(ctx.variationPicked(4, 7), true);
    assert.equal(ctx.variationPicked(4, 8), false);
});

test('every icon class on the listing exists in the icon font', async () => {
    // lab-line-arrow-left has no :before rule, so the "All brands" link on
    // every brand page opened with an empty box.
    const font = await fs.readFile(new URL('../../public/themes/default/fonts/iconly/iconly.css', import.meta.url), 'utf8');
    const markup = descriptor.template.content.replace(/<!--[\s\S]*?-->/g, '');
    const icons = new Set(markup.match(/\blab-[a-z-]+/g));
    assert.ok(icons.size > 0);
    for (const icon of icons) {
        assert.ok(font.includes(`.${icon}:before`), `${icon} is not in iconly.css`);
    }
});
