import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';
import { build, transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as renderer from 'vue/server-renderer';
import { cookiePopupOn, showCookiePopup } from '../../resources/js/services/cookiePopup.js';

// The cookie pop-up's On/Off switch (Settings -> Cookies, 2026-11-10). The
// owner wanted the pop-up gone at once and a switch to bring it back. The
// server sends cookies_popup_status as 5 (on) or 10 (off), and a store that
// never saved the switch sends 10; anything else must also read as off.

const SUMMARY = 'We use cookies to keep your cart, remember your preferences, and understand how you use suglow.com.';
const ON = { cookies_popup_status: 5, cookies_details_page_id: 3, cookies_summary: SUMMARY };
const OFF = { cookies_popup_status: 10, cookies_details_page_id: 3, cookies_summary: SUMMARY };
const NEVER_SAVED = { cookies_details_page_id: 3, cookies_summary: SUMMARY };

test('the pop-up shows only while switched on, for a visitor who has not answered it', () => {
    const cases = [
        ['on, unanswered', ON, null, true],
        ['on as text, unanswered', { ...ON, cookies_popup_status: '5' }, null, true],
        ['off', OFF, null, false],
        ['off as text', { ...OFF, cookies_popup_status: '10' }, null, false],
        ['never saved', NEVER_SAVED, null, false],
        ['settings not loaded yet', [], null, false],
        ['no settings at all', undefined, null, false],
        ['on, but no summary to show', { ...ON, cookies_summary: '' }, null, false],
        ['on, already answered', ON, '1', false],
    ];
    for (const [name, setting, answered, expected] of cases) {
        assert.equal(showCookiePopup(setting, answered), expected, name);
    }
});

test('only the on value counts as on', () => {
    assert.equal(cookiePopupOn(ON), true);
    assert.equal(cookiePopupOn(OFF), false);
    assert.equal(cookiePopupOn(NEVER_SAVED), false);
    assert.equal(cookiePopupOn({ cookies_popup_status: 1 }), false);
    assert.equal(cookiePopupOn({ cookies_popup_status: null }), false);
});

// The real component scripts, bundled with their real imports. Only what
// reaches the network, the toast or another .vue file is substituted.
const root = new URL('../../', import.meta.url);

async function bundleComponent(file, stubs) {
    const source = await fs.readFile(new URL(file, root), 'utf8');
    const { descriptor } = parse(source, { filename: file });
    const result = await build({
        stdin: {
            contents: descriptor.script.content,
            resolveDir: path.dirname(fileURLToPath(new URL(file, root))),
            sourcefile: file,
            loader: 'js',
        },
        bundle: true,
        platform: 'node',
        format: 'cjs',
        write: false,
        logLevel: 'silent',
        plugins: [{
            name: 'component-test-stubs',
            setup(builder) {
                builder.onResolve({ filter: new RegExp(`(?:^|/)(?:${Object.keys(stubs).join('|')})$`) }, (args) => ({
                    path: args.path.split('/').pop(),
                    namespace: 'stub',
                }));
                builder.onLoad({ filter: /.*/, namespace: 'stub' }, (args) => ({
                    contents: `export default globalThis.stubs[${JSON.stringify(args.path)}];`,
                    loader: 'js',
                }));
            },
        }],
    });
    return { code: result.outputFiles[0].text, descriptor };
}

function load(code, globals) {
    const module = { exports: {} };
    vm.runInNewContext(code, { module, exports: module.exports, ...globals });
    return module.exports.default;
}

const settle = () => new Promise((resolve) => setImmediate(resolve));

const storefront = await bundleComponent('resources/js/components/layouts/frontend/FrontendCookiesComponent.vue', { axios: true });

/** Mount the storefront pop-up: the 3-second wait runs at once, axios records. */
async function visit(setting, answered = null) {
    const requests = [];
    const pages = [];
    const component = load(storefront.code, {
        window: { setTimeout: (callback) => callback() },
        stubs: {
            axios: {
                get(url) {
                    requests.push(url);
                    return Promise.resolve({ data: { data: { cookies_notification: answered, user_cookie_consent: answered === null ? null : '' } } });
                },
                post(url) {
                    requests.push(`POST ${url}`);
                    return Promise.resolve({ data: { data: {} } });
                },
            },
        },
    });
    const popup = {
        ...component.data(),
        $store: {
            getters: { 'frontendSetting/lists': setting },
            dispatch(name, id) {
                pages.push([name, id]);
                return Promise.resolve({ data: { data: { slug: 'legal' } } });
            },
        },
    };
    component.mounted.call(popup);
    await settle();
    return { popup, requests, pages };
}

test('switched off, the pop-up never opens and the server is not even asked', async () => {
    for (const setting of [OFF, NEVER_SAVED, []]) {
        const { popup, requests, pages } = await visit(setting);
        assert.equal(popup.status, false);
        assert.deepEqual(requests, []);
        assert.deepEqual(pages, []);
    }
});

test('switched on, a new visitor gets the pop-up with its details link, as before', async () => {
    const { popup, requests, pages } = await visit(ON);
    assert.deepEqual(requests, ['frontend/cookies']);
    assert.equal(popup.status, true);
    assert.equal(popup.activeClass, 'active');
    assert.equal(popup.setting.cookies_summary, SUMMARY);
    assert.deepEqual(pages, [['frontendPage/pageInfo', 3]]);
    assert.equal(popup.slug, 'legal');
});

test('switched on, a visitor who already answered is not asked again', async () => {
    const { popup, requests, pages } = await visit(ON, '1');
    assert.deepEqual(requests, ['frontend/cookies']);
    assert.equal(popup.status, false);
    assert.deepEqual(pages, []);
});

// Admin -> Settings -> Cookies: the switch sits beside the card title.
const adminFile = 'resources/js/components/admin/settings/Cookies/CookiesComponent.vue';
const admin = await bundleComponent(adminFile, { LoadingComponent: true, alertService: true });
const adminTemplate = compileTemplate({ filename: adminFile, id: 'cookies', source: admin.descriptor.template.content, ssr: true, ssrCssVars: [] });
assert.deepEqual(adminTemplate.errors, []);
const adminRender = { exports: {} };
vm.runInNewContext((await transform(adminTemplate.code, { format: 'cjs' })).code, {
    module: adminRender,
    exports: adminRender.exports,
    require: (name) => (name === 'vue' ? Vue : renderer),
});

function adminCard(toasts = []) {
    return load(admin.code, {
        stubs: {
            LoadingComponent: { render: () => null },
            alertService: {
                successFlip: (status, message) => toasts.push(['success', status, message]),
                error: (message) => toasts.push(['error', message]),
            },
        },
    });
}

async function renderCard(form) {
    const component = adminCard();
    const app = Vue.createSSRApp({
        ...component,
        ssrRender: adminRender.exports.ssrRender,
        data() {
            const data = component.data.call(this);
            return { ...data, form: { ...data.form, ...form } };
        },
    });
    app.config.globalProperties.$t = (key) => key;
    app.config.globalProperties.$store = { getters: { 'page/lists': [] } };
    app.component('vue-select', { render: () => null });
    return renderer.renderToString(app);
}

function header(html) {
    return html.slice(html.indexOf('db-card-header'), html.indexOf('db-card-body'));
}

test('the card title carries the switch, showing what is saved', async () => {
    const on = header(await renderCard(ON));
    assert.match(on, /<input[^>]*id="cookies_popup_status"[^>]*checked/);
    assert.match(on, />label\.on</);

    for (const form of [OFF, { cookies_popup_status: null }]) {
        const off = header(await renderCard(form));
        assert.match(off, /<input[^>]*id="cookies_popup_status"/);
        assert.doesNotMatch(off, /<input[^>]*id="cookies_popup_status"[^>]*checked/);
        assert.match(off, />label\.off</);
    }
});

test('the page and summary are marked required only while the pop-up is on', async () => {
    const required = (html) => [...html.matchAll(/<label([^>]*)>/g)]
        .map(([, attrs]) => [attrs.match(/for="([^"]*)"/)?.[1], /class="[^"]*\brequired\b/.test(attrs)])
        .filter(([field]) => field === 'cookies_details_page_id' || field === 'cookies_summary');

    assert.deepEqual(required(await renderCard(ON)), [['cookies_details_page_id', true], ['cookies_summary', true]]);
    assert.deepEqual(required(await renderCard(OFF)), [['cookies_details_page_id', false], ['cookies_summary', false]]);
});

/** The card's script with a store that answers each save from `replies`. */
function card(replies, toasts) {
    const component = adminCard(toasts);
    const saves = [];
    const page = {
        ...component.data(),
        $t: (key) => key,
        $store: {
            dispatch(name, payload) {
                saves.push([name, { ...payload }]);
                return replies.shift()();
            },
        },
    };
    for (const [name, method] of Object.entries(component.methods)) page[name] = method.bind(page);
    Object.defineProperty(page, 'popupOn', { get: () => component.computed.popupOn.call(page) });
    return { page, saves };
}

const saved = () => Promise.resolve({ config: { method: 'put' }, data: { data: {} } });
const refused = (errors) => () => Promise.reject({ response: { status: 422, data: { message: 'The given data was invalid.', errors } } });

test('flipping the switch saves it at once', async () => {
    const toasts = [];
    const { page, saves } = card([saved, saved], toasts);
    page.form = { ...OFF };

    await page.switchPopup(true);
    assert.deepEqual(saves, [['cookies/save', { ...ON }]]);
    assert.equal(page.popupOn, true);

    await page.switchPopup(false);
    assert.deepEqual(saves[1], ['cookies/save', { ...OFF }]);
    assert.equal(page.popupOn, false);
    assert.deepEqual(toasts, [['success', true, 'menu.cookies'], ['success', true, 'menu.cookies']]);
});

test('a refused switch flips back and shows why', async () => {
    const errors = { cookies_summary: ['Write the cookies summary before turning the pop-up on.'] };
    const toasts = [];
    const { page, saves } = card([refused(errors)], toasts);
    page.form = { ...OFF, cookies_summary: '' };

    await page.switchPopup(true);
    assert.equal(saves.length, 1);
    assert.equal(saves[0][1].cookies_popup_status, 5);
    assert.equal(page.popupOn, false);
    assert.equal(page.form.cookies_popup_status, 10);
    assert.deepEqual(page.errors, errors);
    assert.equal(page.loading.isActive, false);
    assert.deepEqual(toasts, []);
});

test('a failed save with no field errors says so', async () => {
    const toasts = [];
    const { page } = card([() => Promise.reject({ response: { status: 500, data: { message: 'Server Error' } } })], toasts);
    page.form = { ...ON };

    await page.switchPopup(false);
    assert.equal(page.popupOn, true);
    assert.deepEqual(toasts, [['error', 'Server Error']]);
});
