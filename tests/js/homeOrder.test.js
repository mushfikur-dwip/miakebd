import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as renderer from 'vue/server-renderer';

// The home page shows its sections in page order: a section appears only once
// it and every section above it have their answers from the shop. Before this
// each section appeared the moment its own answer came and pushed down what
// was already on the screen - the questions block was painted under the
// welcome strip and then shoved 3,200px down as the banner, the categories and
// the product rows arrived (measured 2026-11-11 on a phone: CLS 0.2 to 0.7,
// PageSpeed "Agentic Browsing" 2/3 for that reason alone).

const folder = new URL('../../resources/js/components/frontend/home/', import.meta.url);

// What the wrapper of a waiting section carries: no room and nothing to see,
// but still laid out - the category carousel measures its slides while it
// waits, which display:none ("hidden") would not allow.
const HELD = 'h-0 overflow-hidden invisible';

const timers = [];
const cleared = [];
const clock = {
    setTimeout: (callback, delay) => timers.push({ callback, delay }),
    clearTimeout: id => cleared.push(id),
};

async function load(name, modules) {
    const file = new URL(name, folder);
    const { descriptor } = parse(await fs.readFile(file, 'utf8'));
    const script = { exports: {} };
    vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs' })).code, {
        module: script, exports: script.exports, require: modules, ...clock,
    });
    return { file, descriptor, component: script.exports.default };
}

const turn = () => new Promise(resolve => setImmediate(resolve));

// ---------------------------------------------------------------- the page

// Stand-ins for the sections. Each keeps what the page handed it to say
// "my answers are in", so a test can say it on the section's behalf.
const announce = {};
const standIns = {};
const standIn = name => standIns[name] ??= {
    name,
    created() { announce[name] = this.$attrs.onSettled; },
    render() { return Vue.h('i', { 'data-section': name }, this.$slots.default?.()); },
};

const home = await load('HomeComponent.vue', request => standIn(request.split('/').pop().replace('.vue', '')));
const compiled = compileTemplate({
    filename: home.file.pathname, id: home.component.name, source: home.descriptor.template.content, ssr: true, ssrCssVars: [],
});
assert.deepEqual(compiled.errors, []);
const template = { exports: {} };
vm.runInNewContext((await transform(compiled.code, { format: 'cjs' })).code, {
    module: template, exports: template.exports,
    require: name => name === 'vue' ? Vue : renderer,
});
const page = { ...home.component, ssrRender: template.exports.ssrRender };

// The sections that ask the shop for something, top to bottom.
const sectionsInOrder = [
    'HomeBannerComponent', 'MobileSectionComponent', 'CategoryComponent', 'PromotionComponent', 'ProductSectionComponent',
    'MostPopularComponent', 'FlashSaleComponent', 'ProductBrandComponent', 'BenefitComponent',
];
const everythingBelowTheWelcome = [...sectionsInOrder, 'HomepageFaqComponent'];

async function render(state) {
    const app = Vue.createSSRApp(page);
    let instance;
    app.config.globalProperties.$t = key => key;
    app.config.globalProperties.$store = { getters: { 'frontendSetting/lists': {} } };
    app.component('router-link', { render() { return Vue.h('a', this.$slots.default?.()); } });
    app.mixin({
        created() {
            if (this.$options.name !== home.component.name) return;
            instance = this;
            if (state) Object.assign(this.$data, state);
        },
    });
    return { html: await renderer.renderToString(app), instance };
}

const stateOf = instance => JSON.parse(JSON.stringify(instance.$data));

// The page as it looks after the named sections said their answers are in.
async function after(...answered) {
    const { instance } = await render();
    for (const name of answered) {
        assert.equal(typeof announce[name], 'function', `${name} has no way to tell the page its answers are in`);
        announce[name]();
    }
    return (await render(stateOf(instance))).html;
}

const names = html => [...html.matchAll(/data-section="(\w+)"/g)].map(match => match[1]);

// The class on the element that wraps a section: HELD while it waits, empty
// once it shows, null when nothing wraps it.
function holder(html, name) {
    const found = html.match(new RegExp(`<(?:div|i)[^>]*\\sclass="([^"]*)"[^>]*>(?:<!--[^>]*-->)*<i data-section="${name}"`));
    return found ? found[1] : null;
}

test('the page opens with the hero and the welcome strip, and holds every section that still waits for the shop', async () => {
    const { html } = await render();

    assert.deepEqual(names(html), [
        'SliderComponent', 'HomeBannerComponent', 'MobileSectionComponent', 'CategoryComponent',
        'LazyRenderComponent', 'PromotionComponent', 'LazyRenderComponent', 'ProductSectionComponent',
        'LazyRenderComponent', 'MostPopularComponent', 'LazyRenderComponent', 'FlashSaleComponent',
        'LazyRenderComponent', 'ProductBrandComponent', 'LazyRenderComponent', 'BenefitComponent',
        'HomepageFaqComponent',
    ]);
    assert.equal(holder(html, 'SliderComponent'), null);
    assert.ok(html.includes('id="storefront-heading"'));
    assert.ok(html.indexOf('id="storefront-heading"') < html.indexOf(HELD), 'the welcome strip is not held');
    for (const name of everythingBelowTheWelcome) {
        assert.equal(holder(html, name), HELD, name);
    }
});

test('a section shows once it and every section above it have their answers', async () => {
    for (let answered = 1; answered <= sectionsInOrder.length; answered++) {
        const html = await after(...sectionsInOrder.slice(0, answered));
        sectionsInOrder.forEach((name, index) => {
            assert.equal(holder(html, name), index < answered ? '' : HELD, `${name} after ${answered} answers`);
        });
    }
});

test('a section that answers early still waits for the ones above it', async () => {
    const early = await after('CategoryComponent', 'ProductBrandComponent', 'HomeBannerComponent');
    assert.equal(holder(early, 'HomeBannerComponent'), '');
    assert.equal(holder(early, 'MobileSectionComponent'), HELD);
    assert.equal(holder(early, 'CategoryComponent'), HELD);
    assert.equal(holder(early, 'ProductBrandComponent'), HELD);

    // The phone buttons answer: everything down to the next silent section shows at once.
    const next = await after('CategoryComponent', 'ProductBrandComponent', 'HomeBannerComponent', 'MobileSectionComponent');
    assert.equal(holder(next, 'MobileSectionComponent'), '');
    assert.equal(holder(next, 'CategoryComponent'), '');
    assert.equal(holder(next, 'PromotionComponent'), HELD);
    assert.equal(holder(next, 'ProductBrandComponent'), HELD);
});

test('the questions, which ask the shop nothing, show only when every section above them has answered', async () => {
    assert.equal(holder(await after(...sectionsInOrder.slice(0, -1)), 'HomepageFaqComponent'), HELD);
    assert.equal(holder(await after(...sectionsInOrder), 'HomepageFaqComponent'), '');
});

test('a section that never answers stops holding the page after ten seconds', async () => {
    const { instance } = await render();
    const before = timers.length;
    home.component.mounted.call(instance);
    assert.equal(timers.length, before + 1);
    assert.equal(timers.at(-1).delay, 10000);

    timers.at(-1).callback();
    const { html } = await render(stateOf(instance));
    for (const name of everythingBelowTheWelcome) {
        assert.equal(holder(html, name), '', name);
    }
});

test('leaving the page cancels that wait', async () => {
    const { instance } = await render();
    home.component.mounted.call(instance);
    const timer = timers.length;
    home.component.beforeUnmount.call(instance);
    assert.equal(cleared.at(-1), timer);
});

// ------------------------------------------------------------ the sections

// `requests` is how many answers a section needs before it is complete.
const sections = [
    { file: 'HomeBannerComponent.vue', requests: 2 },
    { file: 'MobileSectionComponent.vue', requests: 1, answer: { buttons: [], background: null } },
    { file: 'CategoryComponent.vue', requests: 1 },
    { file: 'PromotionComponent.vue', requests: 1 },
    { file: 'ProductSectionComponent.vue', requests: 2 },
    { file: 'MostPopularComponent.vue', requests: 1 },
    { file: 'FlashSaleComponent.vue', requests: 1 },
    { file: 'ProductBrandComponent.vue', requests: 1 },
    { file: 'BenefitComponent.vue', requests: 1 },
];

const http = { get: null };

for (const section of sections) {
    const { component } = await load(section.file, request => request === 'axios' ? http : {});
    const answer = { data: { data: section.answer ?? [] } };

    // Mounts the section against requests the test answers by hand.
    const mount = () => {
        const requests = [];
        const said = [];
        const ask = () => new Promise((resolve, reject) => requests.push({ resolve, reject }));
        http.get = ask;
        const self = {
            ...component.data(), ...component.methods, showAll: false,
            $store: { dispatch: ask },
            $emit: name => said.push(name),
        };
        component.mounted.call(self);
        return { requests, said };
    };

    test(`${component.name} tells the page when its answers are in, and not before`, async () => {
        const { requests, said } = mount();
        assert.equal(requests.length, section.requests);

        requests.slice(0, -1).forEach(request => request.resolve(answer));
        await turn();
        assert.deepEqual(said, []);

        requests.at(-1).resolve(answer);
        await turn();
        assert.deepEqual(said, ['settled']);
        assert.ok(component.emits.includes('settled'), 'the event is declared, so it is not passed on to the section\'s markup');
    });

    test(`${component.name} tells the page too when the shop does not answer`, async () => {
        const { requests, said } = mount();
        requests.forEach(request => request.reject(new Error('offline')));
        await turn();
        assert.deepEqual(said, ['settled']);
    });
}
