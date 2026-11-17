import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as renderer from 'vue/server-renderer';

// The three panels the phone bottom bar opens: the "Shop" category sheet, the
// search sheet and the cart drawer. Each one was a dead end of its own - an
// English-only sheet with a 32 px close button, an empty grey box when the
// suggester missed, and an empty cart with nowhere to go.

async function loadSfc(path, stubs = {}, globals = {}) {
    const url = new URL('../../resources/js/components/' + path, import.meta.url);
    const { descriptor } = parse(await fs.readFile(url, 'utf8'));
    const script = { exports: {} };
    vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs' })).code, {
        module: script,
        exports: script.exports,
        window: { clearTimeout() {}, setTimeout() { return 1; } },
        ...globals,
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

function render({ component, ssrRender }, { getters = {}, data = {}, computed = {}, setup } = {}) {
    const empty = { render: () => null };
    const rendered = {
        ...component,
        ssrRender,
        mixins: [],
        setup: setup || (() => ({ openCanvas: () => {}, closeCanvas: () => {}, closeBackdrop: () => {}, bump: false })),
        components: Object.fromEntries(Object.keys(component.components || {}).map((name) => [name, empty])),
        computed: { ...component.computed, ...computed },
        mounted() {},
        unmounted() {},
        beforeUnmount() {},
        watch: {},
        data: component.data ? function () { return { ...component.data.call(this), ...data }; } : undefined,
    };
    const app = Vue.createSSRApp(rendered);
    app.config.globalProperties.$t = (key, params) => (params ? `${key}(${Object.values(params).join(',')})` : key);
    app.config.globalProperties.$route = { params: {}, query: {}, path: '/' };
    app.config.globalProperties.$store = { getters, dispatch: () => Promise.resolve({ data: { data: [] } }) };
    app.component('RouterLink', {
        props: ['to'],
        setup: (props, { slots }) => () => Vue.h('a', { href: props.to && props.to.name ? props.to.name : '#' }, slots.default ? slots.default() : []),
    });
    return renderer.renderToString(app);
}

const category = (id, name, slug) => ({ id, name, slug, image: null, children: [] });
const iconFont = await fs.readFile(new URL('../../public/themes/default/fonts/iconly/iconly.css', import.meta.url), 'utf8');

// ---- ux-funnel-8: the phone "Shop" sheet ------------------------------------

const sheetStubs = { '/targetService': { showTarget() {}, hideTarget() {} }, '/lazyPanel': {} };

test('the phone Shop sheet speaks the shopper\'s language', async () => {
    const sheet = await loadSfc('layouts/frontend/FrontendMobileCategoryComponent.vue', sheetStubs);
    const html = await render(sheet, {
        data: { panelReady: true },
        computed: { setting: () => ({}), categories: () => Array.from({ length: 14 }, (unused, index) => category(index + 1, `Category ${index + 1}`, `c-${index + 1}`)) },
    });

    for (const english of ['>Shop<', '>Categories<', 'View All Categories', 'Best Selling', 'New Arrivals', 'My Wishlist', 'Special Offers']) {
        assert.ok(!html.includes(english), `"${english}" is hardcoded English in the shop's main phone navigation`);
    }
    for (const key of ['label.shop', 'label.categories', 'button.view_all_categories', 'label.best_selling', 'label.new_arrivals', 'label.wishlist', 'label.offers']) {
        assert.ok(html.includes(key), `${key} is used`);
    }
});

test('every label the phone Shop sheet uses resolves in Bangla', async () => {
    const sheet = await loadSfc('layouts/frontend/FrontendMobileCategoryComponent.vue', sheetStubs);
    const html = await render(sheet, {
        data: { panelReady: true },
        computed: { setting: () => ({}), categories: () => [category(1, 'Skin care', 'skin-care')] },
    });
    const bn = JSON.parse(await fs.readFile(new URL('../../resources/js/languages/bn.json', import.meta.url), 'utf8'));

    const used = new Set(html.match(/\b(label|button|message)\.[a-z_]+/g) || []);
    assert.ok(used.size >= 4);
    for (const key of used) {
        const [section, name] = key.split('.');
        assert.ok(bn[section] && typeof bn[section][name] === 'string' && bn[section][name] !== '', `${key} has no Bangla`);
    }
});

test('the phone Shop sheet closes with a thumb-sized button', async () => {
    const sheet = await loadSfc('layouts/frontend/FrontendMobileCategoryComponent.vue', sheetStubs);
    const html = await render(sheet, { data: { panelReady: true }, computed: { setting: () => ({}), categories: () => [] } });
    const close = html.match(/<button[^>]*>\s*<i class="lab-line-circle-cross/);
    assert.ok(close, 'the close button is there');
    assert.match(close[0], /\bw-11 h-11\b/);
});

test('no category in the phone Shop sheet is given an icon the font cannot draw', async () => {
    // A class the font does not define renders as an empty circle; most of the
    // old map (tshirt, palette, utensils, ...) is not in iconly.css at all.
    const sheet = await loadSfc('layouts/frontend/FrontendMobileCategoryComponent.vue', sheetStubs);
    const ctx = { ...sheet.component.methods };
    for (const name of ['Beauty', 'Cosmetics', 'Skin Care', 'Fashion', 'Electronics', 'Health', 'Home', 'Books', 'Anything else']) {
        const icon = ctx.getCategoryIcon(name);
        assert.ok(iconFont.includes(`.${icon}:before`), `${name} -> ${icon} is not in iconly.css`);
    }
});

// ---- ux-funnel-9: the phone search sheet ------------------------------------

const navStubs = {
    '/targetService': { showTarget() {}, hideTarget() {} },
    '/appService': { requestHandler: () => '', currencyFormat: (amount) => String(amount) },
    '/phoneService': { display: (phone) => String(phone), dial: (phone) => `tel:${phone}` },
    'lodash/forEach': (list, fn) => (list || []).forEach(fn),
    '/i18n': { loadLocale: () => {} },
    '/whenPanelNeeded': () => () => {},
    '/canvas': { useCanvas: () => ({ openCanvas: () => {}, closeCanvas: () => {} }) },
    '/cartBump': {},
};

async function searchSheet(data, computed = {}) {
    const nav = await loadSfc('layouts/frontend/FrontendNavBarComponent.vue', navStubs);
    const html = await render(nav, {
        data: { searchReady: true, searchOpen: true, ...data },
        computed: {
            logged: () => false,
            authDefaultPermission: () => [],
            profile: () => null,
            setting: () => ({ theme_logo: '/logo.png' }),
            language: () => ({}),
            languages: () => [],
            navSections: () => [],
            helplineNumber: () => '01709786330',
            helplineDial: () => 'tel:+8801709786330',
            communityLink: () => null,
            wishlists: () => [],
            carts: () => [],
            defaultMenu: () => [],
            categories: () => [category(1, 'Skin care', 'skin-care'), category(2, 'Makeup', 'makeup'), category(3, 'Hair care', 'hair-care'), category(4, 'Fragrance', 'fragrance')],
            ...computed,
        },
        getters: { authStatus: false, authInfo: null, authPermission: [], 'frontendCart/lists': [], 'frontendCart/count': 0 },
    });
    return { html, nav };
}

test('a phone search with no suggestion still offers the real search and some categories', async () => {
    const { html } = await searchSheet({ searchProduct: 'kiko', searchProductLists: [], searchNoMatch: true });

    assert.match(html, /button\.search_for\(kiko\)/, 'a row that runs the listing search she cannot otherwise reach');
    assert.match(html, /message\.no_suggestion_yet/);
    assert.ok(html.includes('Skin care') && html.includes('Makeup'), 'a few categories to fall back on');
});

test('an untouched search sheet shows no fallback row', async () => {
    const { html } = await searchSheet({ searchProduct: '', searchProductLists: [] });

    assert.doesNotMatch(html, /button\.search_for/);
    assert.doesNotMatch(html, /message\.no_suggestion_yet/);
});

test('the "no suggestion" line waits for the lookup instead of flashing', async () => {
    const { html } = await searchSheet({ searchProduct: 'kik', searchProductLists: [], searchNoMatch: false });

    assert.match(html, /button\.search_for\(kik\)/, 'the full-search row is useful straight away');
    assert.doesNotMatch(html, /message\.no_suggestion_yet/, 'nothing is claimed before the lookup answers');
});

test('suggestions, when there are any, replace the fallback', async () => {
    const { html } = await searchSheet({ searchProduct: 'serum', searchProductLists: [{ name: 'Vitamin C serum', slug: 'vitamin-c-serum' }] });

    assert.ok(html.includes('Vitamin C serum'));
    assert.doesNotMatch(html, /button\.search_for/);
});

test('a lookup that comes back empty marks the query as unmatched, and typing again clears it', async () => {
    const timers = [];
    const nav = await loadSfc('layouts/frontend/FrontendNavBarComponent.vue', {
        ...navStubs,
        axios: { get: () => Promise.resolve({ data: { data: [] } }) },
    }, {
        window: { clearTimeout() {}, setTimeout: (fn) => { timers.push(fn); return timers.length; } },
    });
    const ctx = {
        ...nav.component.data.call({ $store: { getters: {} } }),
        ...nav.component.methods,
        searchOpen: true,
    };

    ctx.searchProduct = 'kiko';
    ctx.searchNoMatch = true;
    ctx.searchElement();
    assert.equal(ctx.searchNoMatch, false, 'typing drops the previous verdict');
    assert.equal(timers.length, 1);
    timers[0]();
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(ctx.searchNoMatch, true, 'the shop really has no suggestion for this one');

    // Two letters never reach the suggester at all, so nothing is claimed.
    ctx.searchProduct = 'ki';
    ctx.searchElement();
    assert.equal(ctx.searchNoMatch, false);
    assert.equal(timers.length, 1, 'no request for a two-letter query');
});

// ---- ux-funnel-10: the cart drawer's empty state ----------------------------

test('the empty cart drawer offers a way back into the shop', async () => {
    const drawer = await loadSfc('layouts/frontend/FrontendCartComponent.vue', {
        '/targetService': { hideTarget() {} },
        '/appService': { currencyFormat: (amount) => String(amount) },
        '/canvas': { useCanvas: () => ({ closeCanvas: () => {}, closeBackdrop: () => {} }) },
        '/lazyPanel': {},
        '/quantityControl': { normalizeQuantity: (value) => value, quantityAtLimit: () => false },
    });
    const html = await render(drawer, {
        data: { panelReady: true },
        computed: { setting: () => ({ image_cart: '/empty.png' }), carts: () => [], total: () => 0, subTotal: () => 0 },
    });

    assert.match(html, /message\.empty_cart/, 'the existing empty-cart line stays');
    assert.match(html, /<a href="frontend\.product"[^>]*>[^<]*button\.continue_shopping/s, 'and a link into the listing');
});

test('a drawer with something in it shows no continue-shopping link', async () => {
    const drawer = await loadSfc('layouts/frontend/FrontendCartComponent.vue', {
        '/targetService': { hideTarget() {} },
        '/appService': { currencyFormat: (amount) => String(amount) },
        '/canvas': { useCanvas: () => ({ closeCanvas: () => {}, closeBackdrop: () => {} }) },
        '/lazyPanel': {},
        '/quantityControl': { normalizeQuantity: (value) => value, quantityAtLimit: () => false },
    });
    const line = { name: 'Night cream', slug: 'night-cream', image: '/cream.jpg', product_id: 7, variation_id: 0, price: 1200, old_price: 1200, discount: 0, quantity: 1, total: 1200 };
    const html = await render(drawer, {
        data: { panelReady: true },
        computed: { setting: () => ({ image_cart: '/empty.png' }), carts: () => [line], total: () => 1200, subTotal: () => 1200 },
    });

    assert.doesNotMatch(html, /button\.continue_shopping/);
});

// ---- ux-funnel-7 class: no blank icon in the header or the cart drawer -------

test('every icon class in the header and the cart drawer exists in the icon font', async () => {
    // Same defect as lab-line-info and lab-line-arrow-left: a lab-* class the
    // font never defines renders as an empty 18 px box. lab-font-size-NN is
    // iconly's own sizing utility, not a glyph.
    for (const path of ['layouts/frontend/FrontendNavBarComponent.vue', 'layouts/frontend/FrontendCartComponent.vue']) {
        const source = await fs.readFile(new URL('../../resources/js/components/' + path, import.meta.url), 'utf8');
        const { descriptor } = parse(source);
        const markup = descriptor.template.content.replace(/<!--[\s\S]*?-->/g, '');
        const icons = [...new Set(markup.match(/\blab-[a-z-]+/g) || [])].filter((icon) => icon !== 'lab-font-size-');

        assert.ok(icons.length > 0, `${path} uses icons`);
        for (const icon of icons) {
            assert.ok(iconFont.includes(`.${icon}:before`), `${icon} in ${path} is not in iconly.css`);
        }
    }
});
