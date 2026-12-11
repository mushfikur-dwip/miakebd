import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as renderer from 'vue/server-renderer';
import activityEnum from '../../resources/js/enums/modules/activityEnum.js';

// The product page is where the buy decision is made. Three things were
// missing right there: what the shop promises (cash on delivery, delivery,
// returns - all of it buried in the fourth tab), why the buy buttons are grey
// on a shade product, and a way into the reviews from the rating line.
const file = new URL('../../resources/js/components/frontend/product/ProductDetailsComponent.vue', import.meta.url);
const { descriptor } = parse(await fs.readFile(file, 'utf8'));
const script = { exports: {} };
vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs' })).code, {
    module: script,
    exports: script.exports,
    require(name) {
        if (name === 'vue') return Vue;
        if (name.endsWith('/activityEnum')) return activityEnum;
        if (name === '@vueuse/head') return { useHead: () => {} };
        if (name.endsWith('/quantityControl')) return { normalizeQuantity: (n) => n, quantityAtLimit: () => false };
        if (name.endsWith('/storefrontStockLine')) return { stockLine: (stock) => ({ kind: Number(stock) > 0 ? 'count' : 'out', count: stock }) };
        if (name.endsWith('/appService')) return { currencyFormat: (amount) => `Tk ${amount}`, onlyNumber: () => true };
        if (name === 'swiper/modules') return { FreeMode: {}, Navigation: {}, Thumbs: {} };
        return {};
    },
});
const component = script.exports.default;
const compiled = compileTemplate({ filename: file.pathname, id: 'details', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
assert.deepEqual(compiled.errors, []);

const product = (extra = {}) => ({
    id: 7, name: 'Hyaluronic serum', slug: 'serum', image: '/serum.jpg', unit: 'pcs', stock: 10,
    is_offer: false, rating_star: 48, rating_star_count: 12, details: '<p>Nice</p>', shipping_and_return: '',
    faqs: [], facts: [], about: null, wishlist: false, ...extra,
});

async function renderPage({
    setting = { site_cash_on_delivery: activityEnum.ENABLE },
    variations = [],
    data = {},
    item = product(),
} = {}) {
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
        setup: () => ({ seoHead: {} }),
        mounted() {},
        unmounted() {},
        watch: {},
        data: () => ({ ...component.data(), ...data }),
    };
    const app = Vue.createSSRApp(rendered);
    app.config.globalProperties.$t = (key, params) => (params ? `${key}(${Object.values(params).join(',')})` : key);
    app.config.globalProperties.$route = { params: { slug: item.slug }, query: {} };
    app.config.globalProperties.$store = {
        getters: {
            'frontendSetting/lists': setting,
            'frontendProductCategory/ancestorsAndSelf': [],
            'frontendProduct/show': item,
            'frontendProduct/showImages': [],
            'frontendProduct/showVideos': [],
            'frontendProduct/showReviews': [],
            'frontendProduct/relatedProducts': [],
            'frontendProductVariation/initialVariation': variations,
            'frontendProductVariation/initialVariationProductId': item.id,
        },
    };
    app.component('RouterLink', {
        props: ['to'],
        setup: (props, { slots }) => () => Vue.h('a', {}, slots.default ? slots.default() : []),
    });
    const context = {};
    return renderer.renderToString(app, context);
}

/** Objects built inside the component sandbox belong to another realm. */
const plain = (value) => JSON.parse(JSON.stringify(value));

const shade = (extra = {}) => ({ id: 3, name: 'Shade', stock: 5, price: 900, old_price: 1000, sku: 'S-1', maximum_purchase_quantity: 5, ...extra });

// ---- ux-funnel-1: the facts strip -------------------------------------------

test('the shop promise sits with the buy buttons, not in the fourth tab', async () => {
    const html = await renderPage();

    assert.match(html, /message\.fact_cash_on_delivery/, 'cash on delivery, where the decision is made');
    assert.match(html, /message\.fact_home_delivery/);
    assert.match(html, /label\.delivery_and_return_details/, 'a way into the full policy');

    // Above the order-by-chat block, i.e. still in the buy column.
    const buyRow = html.indexOf('button.buy_now');
    assert.ok(buyRow > 0);
    assert.ok(html.indexOf('message.fact_cash_on_delivery') > buyRow, 'under the buttons, not above them');
});

test('the strip states no charge and no day count of its own', async () => {
    // commit d48c228 removed the price and delivery-charge rows from the fact
    // table on purpose: a figure here would be a promise the shop has not made.
    const html = await renderPage();
    const strip = html.slice(html.indexOf('message.fact_cash_on_delivery') - 600, html.indexOf('label.delivery_and_return_details') + 200);

    assert.doesNotMatch(strip, /\b\d+\s*(Tk|৳|hour|hours|day|days)\b/i, strip);
});

test('the cash-on-delivery line follows the shop setting', async () => {
    const off = await renderPage({ setting: { site_cash_on_delivery: activityEnum.DISABLE } });
    assert.doesNotMatch(off, /message\.fact_cash_on_delivery/);
    assert.match(off, /message\.fact_home_delivery/, 'the rest of the strip stays');

    const missing = await renderPage({ setting: {} });
    assert.doesNotMatch(missing, /message\.fact_cash_on_delivery/, 'nothing is promised on an install without the setting');
});

// ---- ux-funnel-5: a reason for the grey buttons ------------------------------

test('a shade product says why the buy buttons are grey and brings the picker up', async () => {
    const html = await renderPage({ variations: [shade()] });

    assert.match(html, /message\.choose_an_option_first/);

    const ctx = { ...component.data(), ...component.methods, initialVariations: [shade()], selectedVariation: null, cartButtonsElement: null };
    ctx.needsOption = component.computed.needsOption.call(ctx);
    assert.equal(ctx.needsOption, true);

    let scrolledTo = null;
    ctx.cartButtonsElement = { scrollIntoView: (options) => { scrolledTo = options; } };
    ctx.scrollToCartButtons();
    assert.deepEqual(plain(scrolledTo), { behavior: 'smooth', block: 'center' }, 'the same move the phone sticky bar already makes');
});

test('the buy buttons of a shade product are tappable, so the hint can be acted on', async () => {
    const html = await renderPage({ variations: [shade()] });
    const buttons = html.match(/<button\b[^>]*>(?:(?!<\/button>).)*button\.(add_to_cart|buy_now)(?:(?!<\/button>).)*<\/button>/gs) || [];
    assert.ok(buttons.length >= 2, `both buy buttons render: ${buttons.length}`);

    for (const button of buttons) {
        assert.doesNotMatch(button, / disabled(?=[\s>])/, 'not hard-disabled: a tap must reach the picker');
        assert.match(button, /aria-disabled="true"/, 'still announced as not yet usable');
        assert.match(button, /opacity-50/, 'and still greyed');
    }
});

test('an out-of-stock product with no shades keeps its buttons really disabled', async () => {
    // enableAddToCardButton is also true when a plain product has no stock;
    // that must stay a refusal, not a scroll to a picker that does not exist.
    const html = await renderPage({ item: product({ stock: 0 }), data: { enableAddToCardButton: true } });
    const buttons = html.match(/<button\b[^>]*>(?:(?!<\/button>).)*button\.(add_to_cart|buy_now)(?:(?!<\/button>).)*<\/button>/gs) || [];
    assert.ok(buttons.length >= 2);
    for (const button of buttons) {
        assert.match(button, / disabled(?=[\s>])/);
    }
    assert.doesNotMatch(html, /message\.choose_an_option_first/, 'no shade to pick, so no hint');
});

test('no hint once a shade is picked', async () => {
    const html = await renderPage({ variations: [shade()], data: { selectedVariation: shade(), enableAddToCardButton: false } });
    assert.doesNotMatch(html, /message\.choose_an_option_first/);
});

// ---- ux-funnel-4: "(12 reviews)" opens the reviews ---------------------------

test('the rating count is a button that opens and scrolls to the reviews tab', async () => {
    const html = await renderPage();

    // "(12 reviews)" beside the stars - not the tab button further down, which
    // also carries label.reviews.
    const count = html.match(/<button\b[^>]*>(?:(?!<\/button>).)*12(?:(?!<\/button>).)*label\.reviews(?:(?!<\/button>).)*<\/button>/s);
    assert.ok(count, 'the count renders as a real button');

    assert.match(descriptor.template.content, /ref="reviewsTab"/, 'the reviews tab carries the ref the handler needs');

    const clicks = [];
    const scrolls = [];
    const tab = { click: () => clicks.push(true), scrollIntoView: (options) => scrolls.push(options) };
    const ctx = { ...component.methods, $refs: { reviewsTab: tab } };
    ctx.openReviews();
    assert.deepEqual(clicks, [true], 'the tab button is clicked, which reuses the existing tab handler');
    assert.deepEqual(plain(scrolls), [{ behavior: 'smooth', block: 'start' }]);

    // A page where the tabs have not rendered must not throw.
    const bare = { ...component.methods, $refs: {} };
    bare.openReviews();
});

test('the facts strip link opens the shipping and return tab', async () => {
    assert.match(descriptor.template.content, /ref="shippingTab"/);
    const clicks = [];
    const tab = { click: () => clicks.push(true), scrollIntoView: () => {} };
    const ctx = { ...component.methods, $refs: { shippingTab: tab } };
    ctx.openShippingAndReturn();
    assert.deepEqual(clicks, [true]);
    const bare = { ...component.methods, $refs: {} };
    bare.openShippingAndReturn();
});

test('every icon class on the product page exists in the icon font', async () => {
    const font = await fs.readFile(new URL('../../public/themes/default/fonts/iconly/iconly.css', import.meta.url), 'utf8');
    const markup = descriptor.template.content.replace(/<!--[\s\S]*?-->/g, '');
    const icons = new Set(markup.match(/\blab-[a-z-]+/g));
    assert.ok(icons.size > 0);
    for (const icon of icons) {
        assert.ok(font.includes(`.${icon}:before`), `${icon} is not in iconly.css`);
    }
});
