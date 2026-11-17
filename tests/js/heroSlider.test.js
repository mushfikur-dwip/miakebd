import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as renderer from 'vue/server-renderer';
import linkService from '../../resources/js/services/linkService.js';

const file = new URL('../../resources/js/components/frontend/home/SliderComponent.vue', import.meta.url);
const { descriptor } = parse(await fs.readFile(file, 'utf8'));
const instances = [];
const callbacks = [];
class Swiper {
    constructor(element, options) {
        this.element = element;
        this.options = options;
        this.destroyed = false;
        this.log = [];
        // As Swiper does: a configured autoplay is running once it is set up.
        let running = Boolean(options.autoplay);
        this.autoplay = {
            get running() { return running; },
            start: () => { running = true; this.log.push('start'); },
            stop: () => { running = false; this.log.push('stop'); },
        };
        instances.push(this);
    }
    destroy() { this.destroyed = true; }
}
const visitors = [];
function whenVisitorIsHere(callback) {
    const wait = { cancelled: false, arrive() { if (!this.cancelled) callback(); } };
    visitors.push(wait);
    return () => { wait.cancelled = true; };
}
function afterPaint(callback) {
    const task = { cancelled: false, run() { if (!this.cancelled) callback(); } };
    callbacks.push(task);
    return () => { task.cancelled = true; };
}

const script = { exports: {} };
vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs' })).code, {
    module: script, exports: script.exports,
    require(name) {
        if (name === 'swiper') return Swiper;
        if (name.endsWith('/afterPaint')) return afterPaint;
        if (name.endsWith('/visitorHere')) return whenVisitorIsHere;
        if (name.endsWith('/linkService')) return linkService;
        if (name.endsWith('/LoadingComponent')) return { render: () => null };
        return {};
    },
});
const component = script.exports.default;
const compiled = compileTemplate({ filename: file.pathname, id: component.name, source: descriptor.template.content, ssr: true, ssrCssVars: [] });
assert.deepEqual(compiled.errors, []);
const template = { exports: {} };
vm.runInNewContext((await transform(compiled.code, { format: 'cjs' })).code, {
    module: template, exports: template.exports,
    require: name => name === 'vue' ? Vue : renderer,
});
const rendered = { ...component, ssrRender: template.exports.ssrRender };

const slide = (id, extra = {}) => ({ id, title: '', image: `/banner-${id}.jpg`, mobile_image: null, link: '/products', ...extra });
async function render(slides, fetched = true) {
    const app = Vue.createSSRApp(rendered);
    app.config.globalProperties.$t = key => key;
    app.config.globalProperties.$store = { getters: { 'frontendSlider/lists': slides } };
    app.mixin({ created() { if (this.$options.name === component.name) this.fetched = fetched; } });
    return renderer.renderToString(app);
}

function context(slides) {
    return {
        ...component.methods,
        sliders: slides,
        $refs: { hero: {}, heroPrev: {}, heroNext: {}, heroPagination: {} },
        $nextTick: callback => Promise.resolve().then(callback),
    };
}

test('the first banner is present before Swiper starts, with eager loading and a safe link', async () => {
    const html = await render([slide(1), slide(2, { link: 'javascript:alert(1)' })]);
    assert.match(html, /<a[^>]+href="\/products"/);
    assert.match(html, /src="\/banner-1.jpg"[^>]+loading="eager"[^>]+fetchpriority="high"/);
    assert.match(html, /src="\/banner-2.jpg"[^>]+loading="lazy"/);
    assert.equal((html.match(/<img /g) || []).length, 2);
    assert.ok(!html.includes('javascript:'));
    assert.ok(!html.includes('swiper-initialized'));
});

test('a single banner has no dead navigation controls', async () => {
    const html = await render([slide(1)]);
    assert.ok(html.includes('/banner-1.jpg'));
    assert.ok(!html.includes('swiper-button-prev'));
    assert.ok(!html.includes('swiper-button-next'));
    assert.ok(!html.includes('swiper-pagination'));
});

test('an empty loading hero reserves space, but a finished empty request leaves no blank section', async () => {
    const loading = await render([], false);
    assert.ok(loading.includes('aria-hidden="true"'));
    assert.ok(loading.includes('animate-pulse'));
    const empty = await render([], true);
    assert.ok(!empty.includes('<section'));
    assert.ok(!empty.includes('hero-box'));
});

test('phone pictures are used only when all banners have the matching phone shape', async () => {
    const all = await render([slide(1, { mobile_image: '/phone-1.jpg' }), slide(2, { mobile_image: '/phone-2.jpg' })]);
    assert.equal((all.match(/<source /g) || []).length, 2);
    assert.ok(all.includes('media="(max-width: 639px)"'));
    assert.ok(all.includes('hero-box--phone'));
    const mixed = await render([slide(1, { mobile_image: '/phone-1.jpg' }), slide(2)]);
    assert.ok(!mixed.includes('<source '));
    assert.ok(!mixed.includes('hero-box--phone'));
});

test('carousel enhancement waits for paint and does not inject a second arrow', () => {
    const ctx = context([slide(1), slide(2)]);
    const before = instances.length;
    ctx.scheduleHero();
    assert.equal(instances.length, before);
    callbacks.at(-1).run();
    assert.equal(instances.length, before + 1);
    assert.equal(ctx.heroSwiper.options.navigation.addIcons, false);
    assert.equal(ctx.heroSwiper.options.navigation.prevEl, ctx.$refs.heroPrev);
    assert.equal(ctx.heroSwiper.options.navigation.nextEl, ctx.$refs.heroNext);
    assert.equal(ctx.heroSwiper.options.loop, true);
});

test('replacing looping slides destroys their old DOM owner before the next enhancement', async () => {
    const ctx = context([slide(1), slide(2)]);
    ctx.initHero();
    const old = ctx.heroSwiper;
    ctx.sliders = [slide(3)];
    component.watch.sliders.call(ctx);
    assert.equal(old.destroyed, true);
    await Promise.resolve();
    callbacks.at(-1).run();
    assert.equal(ctx.heroSwiper.options.loop, false);
    assert.equal(ctx.heroSwiper.options.navigation, false);
    assert.equal(ctx.heroSwiper.options.autoplay, false);
});

test('unmount cancels pending enhancement and a removed hero cannot start Swiper', () => {
    const ctx = context([slide(1)]);
    ctx.scheduleHero();
    const before = instances.length;
    const pending = callbacks.at(-1);
    component.beforeUnmount.call(ctx);
    pending.run();
    assert.equal(instances.length, before);
    ctx.$refs.hero = undefined;
    ctx.initHero();
    assert.equal(instances.length, before);
});

// 2026-11-12: a banner that turned every 2.5 s while the page was still
// loading kept the screen changing for PageSpeed's whole recording - most of
// the home page's Speed Index (5.6 s). It turns by itself once the visitor is
// here (a touch, scroll, key or mouse movement, or ten seconds); the arrows
// and dots work from the start.

test('several banners: set up to turn, but held still until the visitor is here', () => {
    const ctx = context([slide(1), slide(2), slide(3)]);
    const waiting = visitors.length;
    ctx.initHero();

    assert.equal(JSON.stringify(ctx.heroSwiper.options.autoplay), JSON.stringify({ delay: 2500 }));
    assert.equal(ctx.heroSwiper.autoplay.running, false, 'not turning while the page loads');
    assert.equal(visitors.length, waiting + 1, 'waits for the visitor');

    visitors.at(-1).arrive();
    assert.equal(ctx.heroSwiper.autoplay.running, true, 'turns once the visitor is here');
});

test('one banner has nothing to turn and waits for nobody', () => {
    const ctx = context([slide(1)]);
    const waiting = visitors.length;
    ctx.initHero();

    assert.equal(ctx.heroSwiper.options.autoplay, false);
    assert.equal(visitors.length, waiting);
});

test('a carousel that is removed is never started by a visitor who arrives later', () => {
    const ctx = context([slide(1), slide(2)]);
    ctx.initHero();
    const old = ctx.heroSwiper;
    const oldWait = visitors.at(-1);

    component.beforeUnmount.call(ctx);
    oldWait.arrive();

    assert.equal(old.destroyed, true);
    assert.equal(old.log.includes('start'), false, 'the destroyed one stays still');
});

test('a visitor already here when new banners arrive sees them turn at once', () => {
    const ctx = context([slide(1), slide(2)]);
    ctx.initHero();
    visitors.at(-1).arrive();

    ctx.destroyHero();
    ctx.sliders = [slide(4), slide(5)];
    const waiting = visitors.length;
    ctx.initHero();
    assert.equal(ctx.heroSwiper.autoplay.running, true);
    assert.equal(visitors.length, waiting, 'no second wait');
});
