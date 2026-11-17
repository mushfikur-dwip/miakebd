import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { compileTemplate, parse } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as serverRenderer from 'vue/server-renderer';
import { createMemoryHistory, createRouter } from 'vue-router';

// /fashion: the fashion department's front page - a shop inside the shop.
// The app draws it from GET frontend/fashion (banner, the three picture
// buttons Women / Men / Bags, one tile per category under each, the
// questions) and GET frontend/fashion/products (new arrivals, best sellers,
// offers), the same words the server's crawler block and markup carry.
const page = {
    title: 'Fashion for Women & Men in Bangladesh — Shop Online | Suglow',
    description: 'Shop Jewellery, Saree and more at Suglow Fashion.',
    eyebrow: 'Suglow Fashion',
    name: 'Fashion',
    heading: 'Fashion for Women & Men',
    intro: ['Suglow Fashion is the fashion section of Suglow, with 6 items for women and men.', 'Every item can be ordered online with cash on delivery.'],
    banner: null,
    departments: [
        {
            id: 2, name: "Women's Fashion", audience: 'women', label: 'Women', slug: 'womens-fashion', image: 'https://suglow.com/storage/9/women-cover.jpg', count: 5,
            categories: [
                { id: 5, name: 'Jewellery', slug: 'jewellery', image: 'https://suglow.com/storage/7/jewellery-thumb.jpg', count: 3 },
                { id: 6, name: 'Saree', slug: 'saree', image: null, count: 2 },
                { id: 8, name: 'Kurti', slug: 'kurti', image: null, count: 0 },
            ],
        },
        { id: 3, name: "Men's Fashion", audience: 'men', label: 'Men', slug: 'mens-fashion', image: null, count: 0, categories: [] },
        { id: 4, name: 'Bags', audience: null, label: 'Bags', slug: 'bags', image: null, count: 1, categories: [] },
    ],
    count: 6,
    price_range: '৳70–৳4,500',
    faqs: [{ question: 'What can I buy at Suglow Fashion?', answer: 'Suglow Fashion has 6 items.' }],
};

const products = {
    new_arrivals: [{ id: 11, name: 'Premium Vanity Bag', slug: 'item-6' }, { id: 10, name: 'Silk Saree Red', slug: 'item-5' }],
    best_sellers: [],
    offers: [{ id: 10, name: 'Silk Saree Red', slug: 'item-5' }],
};

const axiosCalls = [];
const fakeAxios = {
    get(url) {
        axiosCalls.push(url);
        return Promise.resolve({ data: { data: url === 'frontend/fashion' ? page : products } });
    },
};
const heads = [];

// The shop's product card, its placeholder and the benefit strip have tests
// of their own: here each is a marker that shows what it was handed.
const stubs = {
    'ProductListComponent.vue': { name: 'ProductListComponent', props: ['products'], render() { return Vue.h('div', { class: 'cards' }, (this.products || []).map(product => product.name).join('|')); } },
    'ProductCardSkeleton.vue': { name: 'ProductCardSkeleton', render: () => Vue.h('div', { class: 'skeleton' }) },
    'BenefitComponent.vue': { name: 'BenefitComponent', render: () => Vue.h('div', { class: 'benefits' }) },
};

async function loadRenderedComponent(path) {
    const url = new URL(path, import.meta.url);
    const { descriptor } = parse(await fs.readFile(url, 'utf8'));
    const script = await transform(descriptor.script.content, { format: 'cjs' });
    const options = { exports: {} };
    vm.runInNewContext(script.code, {
        module: options,
        exports: options.exports,
        console: { error() {} },
        require(name) {
            if (name === 'axios') return fakeAxios;
            if (name === 'vue') return Vue;
            if (name === '@vueuse/head') return { useHead: head => heads.push(head) };
            return stubs[name.split('/').pop()] || {};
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

const fashionComponent = await loadRenderedComponent('../../resources/js/components/frontend/fashion/FashionComponent.vue');

async function routerFor(path) {
    const source = await fs.readFile(new URL('../../resources/js/router/modules/frontendRoutes.js', import.meta.url), 'utf8');
    const { code } = await transform(source, { format: 'cjs', supported: { 'dynamic-import': false } });
    const module = { exports: {} };
    vm.runInNewContext(code, {
        module, exports: module.exports,
        require: name => name.endsWith('/fashion/FashionComponent') ? fashionComponent : { render: () => null },
    });
    const router = createRouter({ history: createMemoryHistory(), routes: module.exports.default });
    await router.push(path);
    await router.isReady();
    return router;
}

async function render(state) {
    const router = await routerFor('/fashion');
    const app = Vue.createSSRApp({ render: () => Vue.h(fashionComponent) });
    app.use(router);
    app.config.globalProperties.$t = key => key;
    app.mixin({
        created() {
            if (this.$options.name === fashionComponent.name) {
                Object.assign(this, state);
            }
        },
    });
    return serverRenderer.renderToString(app);
}

function computed(name, state) {
    return fashionComponent.computed[name].call(state);
}

test('the router serves /fashion, and the fashion category address leads there', async () => {
    const router = await routerFor('/fashion');
    assert.equal(router.currentRoute.value.name, 'frontend.fashion');
    assert.equal(router.currentRoute.value.matched.at(-1).components.default, fashionComponent);

    // Menus, tiles and breadcrumbs link the root as a category.
    const viaCategory = await routerFor('/product-category/fashion');
    assert.equal(viaCategory.currentRoute.value.fullPath, '/fashion');

    // Any other category is still a category page.
    const saree = await routerFor('/product-category/saree');
    assert.equal(saree.currentRoute.value.name, 'frontend.productCategory');
});

test('the page shows the heading and three picture buttons in the owner\'s order', async () => {
    const html = await render({ page, products });

    assert.match(html, /<h1[^>]*>Fashion for Women &amp; Men<\/h1>/);
    assert.match(html, /Suglow Fashion is the fashion section of Suglow, with 6 items/);

    const buttons = [...html.matchAll(/<a[^>]+href="\/product-category\/(womens-fashion|mens-fashion|bags)"[^>]*class="[^"]*aspect-\[3\/4\][^"]*"/g)].map(match => match[1]);
    assert.deepEqual(buttons, ['womens-fashion', 'mens-fashion', 'bags']);
    // Side by side, three across, even on a phone.
    assert.match(html, /class="grid-cols-3 grid gap-3 sm:gap-6 mb-8 sm:mb-12"/);

    // A department with a picture shows it; one without gets a tinted block
    // with its name, never the grey placeholder.
    assert.match(html, /<img[^>]+src="https:\/\/suglow\.com\/storage\/9\/women-cover\.jpg"/);
    assert.match(html, /bg-cream-deep/);
    assert.doesNotMatch(html, /images\/default/);
    assert.match(html, />Women<\/span><span[^>]*>5 items<\/span>/);
    assert.match(html, />Men<\/span><span[^>]*>Coming soon<\/span>/);
    assert.match(html, />Bags<\/span><span[^>]*>1 item<\/span>/);
});

test('each department with categories gets a row of tiles, one per category', async () => {
    const html = await render({ page, products });

    assert.match(html, /<h2[^>]*id="fashion-shelf-2"[^>]*>\s*label\.shop Women\s*<\/h2>/);
    // Men and Bags have no categories of their own yet: no empty rows.
    assert.doesNotMatch(html, /fashion-shelf-3/);
    assert.doesNotMatch(html, /fashion-shelf-4/);

    for (const slug of ['jewellery', 'saree', 'kurti']) {
        assert.match(html, new RegExp(`<a[^>]+href="/product-category/${slug}"[^>]*class="storefront-category-card`));
    }
    // An empty alt (the renderer prints it bare): the name is in the link already.
    assert.match(html, /<img src="https:\/\/suglow\.com\/storage\/7\/jewellery-thumb\.jpg" alt loading="lazy"/);
    // Saree has no picture: its first letter on a tinted tile.
    assert.match(html, /bg-primary-light text-primary-dark"[^>]*>\s*S\s*<\/span>/);
    // A category the owner has just added, still empty, is shown and marked.
    assert.match(html, /Kurti\s*<\/span><span[^>]*>\s*Coming soon\s*<\/span>/);
});

test('the product rows are drawn only when they hold something', async () => {
    const html = await render({ page, products });

    assert.match(html, /<h2[^>]*id="fashion-row-new"[^>]*>label\.new_arrivals<\/h2>/);
    assert.match(html, /<div class="cards">Premium Vanity Bag\|Silk Saree Red<\/div>/);
    assert.match(html, /<h2[^>]*id="fashion-row-offers"[^>]*>Fashion label\.offers<\/h2>/);
    // Nothing has sold yet: no row may be headed "best selling".
    assert.doesNotMatch(html, /fashion-row-best/);
    assert.doesNotMatch(html, /New styles are on the way/);
    assert.match(html, /class="benefits"/);
    assert.match(html, /What can I buy at Suglow Fashion\?/);
});

test('before the rows answer the page holds their place, and says "on the way" only once they came back empty', async () => {
    const waiting = await render({ page, products: null });
    assert.match(waiting, /class="skeleton"/);
    assert.doesNotMatch(waiting, /New styles are on the way/);

    const empty = await render({ page, products: { new_arrivals: [], best_sellers: [], offers: [] } });
    assert.doesNotMatch(empty, /class="skeleton"/);
    assert.match(empty, /New styles are on the way/);
    assert.match(empty, /label\.explore_all_products/);
});

test('the owner\'s banner is shown whole and is not lazy', async () => {
    assert.doesNotMatch(await render({ page, products }), /fetchpriority/);

    const html = await render({ page: { ...page, banner: 'https://suglow.com/storage/12/fashion-banner.jpg' }, products });
    const banner = html.match(/<img[^>]+src="https:\/\/suglow\.com\/storage\/12\/fashion-banner\.jpg"[^>]*>/)[0];
    assert.match(banner, /width="1689"/);
    assert.match(banner, /height="600"/);
    assert.match(banner, /fetchpriority="high"/);
    assert.match(banner, /class="w-full h-auto/);
    assert.doesNotMatch(banner, /loading="lazy"/);
});

test('two departments sit two across, four wrap on a phone', () => {
    const departments = count => ({ departments: Array.from({ length: count }, (_, id) => ({ id })) });

    assert.equal(computed('departmentColumns', departments(2)), 'grid-cols-2');
    assert.equal(computed('departmentColumns', departments(3)), 'grid-cols-3');
    assert.equal(computed('departmentColumns', departments(4)), 'grid-cols-2 lg:grid-cols-4');
});

test('mounting asks the API for the page and its rows, and sets the tab title', async () => {
    axiosCalls.length = 0;
    const context = { ...fashionComponent.data(), ...fashionComponent.methods, seoHead: null };
    fashionComponent.mounted.call(context);
    await new Promise(resolve => setImmediate(resolve));

    assert.deepEqual(axiosCalls, ['frontend/fashion', 'frontend/fashion/products']);
    assert.equal(context.page.heading, 'Fashion for Women & Men');
    assert.equal(context.products.new_arrivals.length, 2);
    assert.equal(context.seoHead.title, 'Fashion for Women & Men in Bangladesh — Shop Online | Suglow');
    assert.equal(context.seoHead.meta[0].content, 'Shop Jewellery, Saree and more at Suglow Fashion.');
});

test('the server prints the answers under the exact addresses the page asks for', async () => {
    // window.__BOOT_API__ is matched by exact URL (services/bootApi.js): a
    // different spelling on either side silently costs a round trip.
    const controller = await fs.readFile(new URL('../../app/Http/Controllers/Frontend/RootController.php', import.meta.url), 'utf8');
    const component = await fs.readFile(new URL('../../resources/js/components/frontend/fashion/FashionComponent.vue', import.meta.url), 'utf8');

    for (const address of ['frontend/fashion', 'frontend/fashion/products']) {
        assert.ok(controller.includes(`bootAnswer('${address}'`), `RootController inlines ${address}`);
        assert.ok(component.includes(`axios.get("${address}")`), `FashionComponent asks for ${address}`);
    }
});

test('the header, the phone menu and the footer link the page only once the department exists', async () => {
    for (const file of ['FrontendNavBarComponent', 'FrontendMobileSideBarComponent', 'FrontendFooterComponent']) {
        const source = await fs.readFile(new URL(`../../resources/js/components/layouts/frontend/${file}.vue`, import.meta.url), 'utf8');

        assert.match(source, /v-if="hasFashion"[^>]*>\s*(<router-link[^>]*)?[^>]*name: 'frontend\.fashion'|<router-link v-if="hasFashion"[^>]*name: 'frontend\.fashion'/s, `${file} links /fashion behind hasFashion`);
        assert.match(source, /hasFashion: function \(\) \{[^}]*slug === 'fashion'/s, `${file} reads the department from the category tree`);
    }
});

test('a category page shows a tile for each category under it', async () => {
    const source = await fs.readFile(new URL('../../resources/js/components/frontend/product/ProductComponent.vue', import.meta.url), 'utf8');
    const { descriptor } = parse(source);
    const script = await transform(descriptor.script.content, { format: 'cjs' });
    const options = { exports: {} };
    vm.runInNewContext(script.code, { module: options, exports: options.exports, require: () => ({ ACTIVE: 5, default: { ACTIVE: 5 } }) });
    const component = options.exports.default;

    const tree = [{
        slug: 'fashion', children: [{
            slug: 'womens-fashion', children: [
                { id: 5, slug: 'jewellery', status: 5, children: [] },
                { id: 6, slug: 'saree', status: 5, children: [] },
                { id: 7, slug: 'old-range', status: 10, children: [] },
            ],
        }],
    }];
    const state = slug => ({ categorySlug: slug, $store: { getters: { 'frontendProductCategory/trees': tree } } });

    assert.deepEqual(component.computed.subCategories.call(state('womens-fashion')).map(child => child.slug), ['jewellery', 'saree']);
    // (Lengths, not deepEqual: an array made inside the vm is another realm's.)
    assert.equal(component.computed.subCategories.call(state('saree')).length, 0);
    assert.equal(component.computed.subCategories.call(state(null)).length, 0);
    assert.equal(component.computed.subCategories.call({ categorySlug: 'saree', $store: { getters: {} } }).length, 0);

    // The grey default is not a picture of the category.
    assert.equal(component.methods.hasOwnPicture({ cover: 'https://suglow.com/storage/7/saree-cover.jpg' }), true);
    assert.equal(component.methods.hasOwnPicture({ cover: 'https://suglow.com/images/default/category/cover.png' }), false);

    assert.match(descriptor.template.content, /v-if="subCategories\.length > 0"/);
    assert.match(descriptor.template.content, /v-if="categoryBanner"/);
});
