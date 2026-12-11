import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';
import { transform } from 'esbuild';
import { parse } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as adviserGate from '../../resources/js/services/adviser/adviserGate.js';
import * as adviserArt from '../../resources/js/services/adviser/adviserArt.js';
import * as adviserWords from '../../resources/js/services/adviser/adviserWords.js';
import { adviserName, adviserGreeting } from '../../resources/js/services/adviser/adviserWords.js';

// The mascot's launcher (2026-12-05): the small round button every shop page
// carries once she is switched on. It is in the bundle every shopper
// downloads, so it must stay tiny: her chat panel, her clips and the code
// that drives them arrive only after the first tap.

const root = fileURLToPath(new URL('../../', import.meta.url));
const read = (file) => fs.readFileSync(root + file, 'utf8');

const source = read('resources/js/components/frontend/adviser/AdviserLauncherComponent.vue');
const { descriptor } = parse(source);
const template = descriptor.template.content;
const styles = descriptor.styles.map((style) => style.content).join('\n');
const languages = Object.fromEntries(['en', 'bn', 'ar'].map((code) => [code, JSON.parse(read(`resources/js/languages/${code}.json`))]));

test('the chat panel is fetched only when asked for', () => {
    const imports = [...descriptor.script.content.matchAll(/^import .* from ["']([^"']+)["'];?$/gm)].map((match) => match[1]);
    const dynamic = [...descriptor.script.content.matchAll(/import\(\s*["']([^"']+)["']\s*\)/g)].map((match) => match[1]);

    assert.ok(imports.length >= 4, 'the launcher\'s imports were read');
    assert.ok(!imports.some((name) => /AdviserPanel|AdviserPortrait|AdviserProductCard/.test(name)), 'no static import of the panel');
    assert.deepEqual(dynamic, ['./AdviserPanelComponent.vue']);
});

test('panel-only code stays out of the launcher', () => {
    assert.doesNotMatch(source, /\.mp4/);
    assert.doesNotMatch(source, /adviserMoods|adviserQuiz|adviserContact|cardCartLine|pixelService/);
    assert.doesNotMatch(source, /\bCLIPS\b|clipUrl/);
});

test('the shop shell carries the launcher, after the cookie pop-up', () => {
    const shell = read('resources/js/components/DefaultComponent.vue');
    const frontend = shell.slice(shell.indexOf(`v-if="theme === 'frontend'"`), shell.indexOf(`v-if="theme === 'backend'"`));

    assert.match(shell, /^import AdviserLauncherComponent from "\.\/frontend\/adviser\/AdviserLauncherComponent(\.vue)?";$/m);
    assert.match(shell, /^\s*AdviserLauncherComponent,?$/m, 'registered');
    assert.match(frontend, /<FrontendCookiesComponent \/>\s*<AdviserLauncherComponent \/>/);
    assert.equal(shell.split('<AdviserLauncherComponent').length - 1, 1, 'mounted once, on the storefront only');
});

test('every language has the same panel labels', () => {
    const keys = Object.keys(languages.en.adviser).sort();

    assert.ok(keys.length >= 60, 'the launcher\'s and the panel\'s labels are there');
    for (const code of ['bn', 'ar']) {
        assert.deepEqual(Object.keys(languages[code].adviser).sort(), keys, `${code} labels`);
    }
});

test('the Bangla labels are in Bangla', () => {
    const latinOnly = Object.entries(languages.bn.adviser).filter(([, value]) => !/[ঀ-৿]/.test(value)).map(([key]) => key);

    // "AI" is written as it is everywhere.
    assert.deepEqual(latinOnly, ['ai_label']);
});

test('she is never titled a doctor: the word appears only where she says she is not one', () => {
    for (const code of ['en', 'bn', 'ar']) {
        for (const [key, value] of Object.entries(languages[code].adviser)) {
            // The two honesty lines: without the AI, and with it (2026-12-06).
            if (key === 'honesty' || key === 'ai_honesty') {
                continue;
            }
            assert.doesNotMatch(value, /doctor|dermatolog|physician|ডাক্তার|চিকিৎসক|ডার্মাটোলজিস্ট|\bDr\b|ডা\./i, `${code}.adviser.${key}`);
        }
    }

    assert.match(languages.en.adviser.honesty, /AI adviser/);
    assert.match(languages.en.adviser.honesty, /not a doctor/);
    assert.match(languages.en.adviser.honesty, /saved/);
    assert.match(languages.bn.adviser.honesty, /AI/);
    assert.match(languages.bn.adviser.honesty, /ডাক্তার নই/);
    assert.match(languages.bn.adviser.honesty, /সংরক্ষ/);

    assert.match(languages.en.adviser.ai_honesty, /AI adviser/);
    assert.match(languages.en.adviser.ai_honesty, /not a doctor/);
    assert.match(languages.bn.adviser.ai_honesty, /AI/);
    assert.match(languages.bn.adviser.ai_honesty, /ডাক্তার নই/);
});

test('every label the launcher uses exists', () => {
    const used = [...source.matchAll(/\$t\(\s*["']adviser\.([a-z0-9_-]+)["']/g)].map((match) => match[1]);

    assert.ok(used.length >= 3);
    for (const key of used) {
        assert.ok(key in languages.en.adviser, `adviser.${key} is missing`);
    }
});

test('her picture has its size written on it, in a box that never changes size', () => {
    const image = template.match(/<img\b[^>]*>/);

    assert.ok(image, 'the launcher has a picture');
    assert.match(image[0], /\bwidth="64"/);
    assert.match(image[0], /\bheight="64"/);
    assert.match(image[0], /\balt=""/, 'the button is named by its label, not by the picture');
    assert.match(template, /w-14 h-14 lg:w-16 lg:h-16/);
});

test('she sits above the phone bar and under the drawers and the cookie pop-up', () => {
    assert.match(template, /\bz-20\b/);
    assert.match(styles, /bottom:\s*calc\(84px \+ env\(safe-area-inset-bottom\)\)/);
    assert.match(template, /ltr:right-\d+ rtl:left-\d+/, 'mirrored in right-to-left');
});

test('her movement is CSS only and stops for reduced motion', () => {
    assert.match(styles, /@media \(prefers-reduced-motion: reduce\)/);
    assert.doesNotMatch(descriptor.script.content, /requestAnimationFrame|setInterval/);
});

test('her name follows the site language, with the starting name as the fallback', () => {
    const setting = { adviser_name_bn: 'মিতা', adviser_name_en: 'Mita', adviser_greeting_bn: 'হ্যালো', adviser_greeting_en: 'Hello' };

    assert.equal(adviserName(setting, 'bn'), 'মিতা');
    assert.equal(adviserName(setting, 'en'), 'Mita');
    assert.equal(adviserName(setting, 'ar'), 'Mita');
    assert.equal(adviserGreeting(setting, 'bn'), 'হ্যালো');
    assert.equal(adviserGreeting(setting, 'en'), 'Hello');

    assert.equal(adviserName(undefined, 'bn'), 'আভা');
    assert.equal(adviserName({ adviser_name_en: '  ' }, 'en'), 'Abha');
    assert.match(adviserGreeting(undefined, 'en'), /AI skincare adviser/);
    assert.match(adviserGreeting({}, 'bn'), /AI স্কিনকেয়ার অ্যাডভাইজার/);
});

test('the fallback words are the server\'s starting words', () => {
    const settings = read('app/Support/Adviser/AdviserSettings.php');

    for (const locale of ['bn', 'en']) {
        assert.ok(settings.includes(`'${adviserName(undefined, locale)}'`), `name ${locale}`);
        assert.ok(settings.includes(adviserGreeting(undefined, locale)), `greeting ${locale}`);
    }
});

// ---------------------------------------------------------------------------
// The component's own behaviour, with the browser stood in for.

async function launcher({ setting = { adviser_status: 5 }, route, pathname = '/', due = true, loaded = true } = {}) {
    const events = [];
    const required = [];
    const timers = [];
    const listeners = {};
    const memory = { due, shown: 0, teaserDue: () => memory.due, teaserShown: () => { memory.shown += 1; memory.due = false; } };
    let arrive = null;

    const window = {
        location: { pathname },
        addEventListener: (name, callback) => { listeners[name] = callback; },
        removeEventListener: (name) => { delete listeners[name]; },
        setTimeout: (callback, ms) => { timers.push({ callback, ms }); return timers.length; },
        clearTimeout: (id) => { if (timers[id - 1]) timers[id - 1].callback = () => {}; },
    };
    const script = { exports: {} };

    // 'dynamic-import': false turns import() into a require() the stub below
    // can see, so the test knows when the panel's chunk is asked for.
    vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs', supported: { 'dynamic-import': false } })).code, {
        module: script, exports: script.exports,
        window, document: { readyState: loaded ? 'complete' : 'loading' },
        require(name) {
            required.push(name);
            if (name === 'vue') return Vue;
            if (name.endsWith('/adviserGate.js')) return adviserGate;
            if (name.endsWith('/adviserArt.js')) return adviserArt;
            if (name.endsWith('/adviserWords.js')) return adviserWords;
            if (name.endsWith('/adviserMemory.js')) return { createMemory: () => memory, browserStorage: () => null };
            if (name.endsWith('/adviserApi.js')) return { __esModule: true, default: { event: (event) => { events.push(event); return Promise.resolve(true); } } };
            if (name.endsWith('/visitorHere.js')) return { __esModule: true, default: (callback) => { arrive = callback; return () => { arrive = null; }; } };
            if (name.endsWith('/alertService')) return { __esModule: true, default: { error: (message) => events.push(['error', message]) } };
            if (name.endsWith('AdviserPanelComponent.vue')) return { __esModule: true, default: { name: 'AdviserPanelComponent' } };
            return {};
        },
    });

    const component = script.exports.default;
    // What Vue gives a component: its data, its methods bound to it, and its
    // computed values read like properties.
    const ctx = {
        ...component.data(),
        $t: (key) => key,
        $i18n: { locale: 'bn' },
        $nextTick: (callback) => callback && callback(),
        $refs: {},
        $route: route || { name: 'frontend.home', path: '/', matched: [{}], meta: { isFrontend: true } },
        $store: { getters: { 'frontendSetting/lists': setting } },
    };
    for (const [name, method] of Object.entries(component.methods)) {
        ctx[name] = method.bind(ctx);
    }
    for (const [name, getter] of Object.entries(component.computed)) {
        Object.defineProperty(ctx, name, { get: () => getter.call(ctx) });
    }
    const computed = (name) => ctx[name];

    component.created?.call(ctx);
    component.mounted.call(ctx);

    return {
        component, ctx, computed, events, required, timers, listeners, memory,
        arrive: () => arrive && arrive(),
        load: () => listeners.load && listeners.load(),
        panelRequested: () => required.some((name) => name.endsWith('AdviserPanelComponent.vue')),
    };
}

test('she does not appear until the page has loaded and the visitor is here', async () => {
    const page = await launcher({ loaded: false });

    assert.equal(page.computed('visible'), false);
    page.arrive();
    assert.equal(page.computed('visible'), false, 'a touch before the load is not waited on');

    page.load();
    assert.equal(page.computed('visible'), false, 'loaded, nobody here yet');

    page.arrive();
    assert.equal(page.computed('visible'), true);
});

test('switched off, she never appears', async () => {
    const page = await launcher({ setting: { adviser_status: 10 } });

    page.arrive();
    assert.equal(page.computed('visible'), false);
});

test('she stays out of checkout, by route and by address', async () => {
    const checkout = await launcher({ route: { name: 'frontend.checkout.checkout', path: '/checkout/checkout', matched: [{}], meta: { isFrontend: true } } });
    checkout.arrive();
    assert.equal(checkout.computed('visible'), false);

    const firstTick = await launcher({ route: { name: undefined, path: '/', matched: [], meta: {} }, pathname: '/checkout/payment' });
    firstTick.arrive();
    assert.equal(firstTick.computed('visible'), false);
});

test('nothing of the panel is fetched before the first tap or touch', async () => {
    const page = await launcher();

    page.arrive();
    assert.equal(page.panelRequested(), false);
    assert.deepEqual(page.events, []);

    page.ctx.prefetch();
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(page.panelRequested(), true, 'a touch or hover starts the download');
    assert.equal(page.ctx.opened, false, 'and opens nothing');
});

test('a tap opens the panel and counts one opening', async () => {
    const page = await launcher();

    page.arrive();
    await page.ctx.open();

    assert.equal(page.ctx.wanted, true);
    assert.equal(page.ctx.opened, true);
    assert.deepEqual(page.events, ['panel_opened']);

    // Tapping again while it is open counts nothing.
    await page.ctx.open();
    assert.deepEqual(page.events, ['panel_opened']);

    page.ctx.close();
    assert.equal(page.ctx.opened, false);
    assert.equal(page.ctx.wanted, true, 'the panel stays loaded, with its chat');
});

test('the teaser shows once a day, and can be dismissed', async () => {
    const page = await launcher({ due: true });

    page.arrive();
    assert.equal(page.ctx.teaser, false, 'not at the same moment as the button');
    page.timers[0].callback();
    assert.equal(page.ctx.teaser, true);
    assert.equal(page.memory.shown, 1);

    page.ctx.dismissTeaser();
    assert.equal(page.ctx.teaser, false);

    const later = await launcher({ due: false });
    later.arrive();
    assert.equal(later.timers.length, 0, 'already shown today');
    assert.equal(later.ctx.teaser, false);
});

test('opening the panel puts the teaser away', async () => {
    const page = await launcher({ due: true });

    page.arrive();
    page.timers[0].callback();
    await page.ctx.open();

    assert.equal(page.ctx.teaser, false);
});

test('walking into checkout with the panel open closes it', async () => {
    const page = await launcher();

    page.arrive();
    await page.ctx.open();
    page.component.watch.allowed.call(page.ctx, false);

    assert.equal(page.ctx.opened, false);
});
