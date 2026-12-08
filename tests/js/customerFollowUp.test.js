import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as renderer from 'vue/server-renderer';
import askEnum from '../../resources/js/enums/modules/askEnum.js';

// Task 5: the Customer Follow-up admin page (store module, route, page,
// note modal). The owner uses this daily to call lapsed customers; see
// .superpowers/sdd/2026-10-24-customer-follow-up/task-5-brief.md.
const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');

test('the follow-up page compiles and wires calls, WhatsApp, the four groups and the SMS hand-off', async () => {
    const file = 'resources/js/components/admin/customerFollowUp/CustomerFollowUpComponent.vue';
    const source = await read(file);
    const { descriptor } = parse(source);
    const compiled = compileTemplate({ filename: file, id: 'customer-follow-up', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
    assert.deepEqual(compiled.errors, []);

    // tel: and wa.me links are built only from row.dial, never the raw phone.
    assert.match(source, /'tel:\+'\s*\+\s*row\.dial/);
    assert.match(source, /'https:\/\/wa\.me\/'\s*\+\s*row\.dial/);

    // The four groups the owner's rule defines, plus the SMS hand-off.
    for (const token of ['lapsed_7', 'lapsed_14', 'lapsed_30', 'regular', 'admin.customerMessage', 'audience']) {
        assert.ok(source.includes(token), `missing "${token}"`);
    }

    // The sort choice (owner, 2026-10-29: "most spent to low spent") rides on
    // the same search object the list and the Excel export send, so both
    // follow it. The API refuses anything but these values.
    assert.match(source, /v-model="props\.search\.sort"/);
    for (const value of ['value="spent"', 'value="purchases"']) {
        assert.ok(source.includes(value), `missing sort option ${value}`);
    }
});

test('the note modal compiles and offers the four channels', async () => {
    const file = 'resources/js/components/admin/customerFollowUp/FollowUpNoteModal.vue';
    const source = await read(file);
    const { descriptor } = parse(source);
    const compiled = compileTemplate({ filename: file, id: 'follow-up-note', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
    assert.deepEqual(compiled.errors, []);

    for (const token of ['channel_call', 'channel_whatsapp', 'channel_sms', 'channel_other']) {
        assert.ok(source.includes(token), `missing "${token}"`);
    }
});

test('the route and store are registered', async () => {
    const router = await read('resources/js/router/index.js');
    assert.ok(router.includes('customerFollowUpRoutes'), 'router/index.js registers customerFollowUpRoutes');

    // Admin store modules are registered in adminModules.js (see smsCampaign),
    // not store/index.js - the storefront bundle never downloads them.
    const adminModules = await read('resources/js/store/adminModules.js');
    assert.ok(adminModules.includes('customerFollowUp'), 'store/adminModules.js registers customerFollowUp');
});

// The page and the modal's <script>, run for real in a vm with browser-only
// imports stubbed. A local loader rather than helpers/loadVueComponent.js:
// these tests must see what reaches alertService, and that helper's stub
// swallows it.
const pageFile = 'resources/js/components/admin/customerFollowUp/CustomerFollowUpComponent.vue';
const modalFile = 'resources/js/components/admin/customerFollowUp/FollowUpNoteModal.vue';

function spyAlerts() {
    const calls = [];
    const record = name => (...args) => { calls.push({ name, args }); };
    return { calls, alerts: { error: record('error'), downloadError: record('downloadError') } };
}

async function loadScript(file, alerts) {
    const { descriptor } = parse(await read(file));
    const module = { exports: {} };
    vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs', loader: 'js' })).code, {
        module,
        exports: module.exports,
        require(path) {
            if (path.endsWith('/alertService')) return alerts;
            if (path.endsWith('/askEnum')) return { __esModule: true, default: askEnum };
            if (path.endsWith('/appService')) return { textShortener: text => text };
            if (path.endsWith('/env')) return { API_URL: '' };
            // Every other import is a child component: render nothing.
            return { render: () => null };
        },
    });
    return module.exports.default;
}

// Lets a rejected dispatch run its .catch() handler before asserting.
const settle = () => new Promise(resolve => setImmediate(resolve));

async function renderPage(rows) {
    const { descriptor } = parse(await read(pageFile));
    const page = await loadScript(pageFile, spyAlerts().alerts);
    const compiled = compileTemplate({ filename: pageFile, id: 'customer-follow-up-ssr', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
    assert.deepEqual(compiled.errors, []);
    const template = { exports: {} };
    vm.runInNewContext((await transform(compiled.code, { format: 'cjs' })).code, {
        module: template,
        exports: template.exports,
        require: name => name === 'vue' ? Vue : renderer,
    });

    const app = Vue.createSSRApp({ ...page, ssrRender: template.exports.ssrRender });
    app.config.globalProperties.$t = key => key;
    app.config.globalProperties.$store = {
        getters: {
            'customerFollowUp/lists': rows,
            'customerFollowUp/pagination': {},
            'customerFollowUp/page': {},
            'customerFollowUp/summary': {},
        },
    };
    app.component('router-link', { render: () => null });
    return renderer.renderToString(app);
}

function row(id, isGuest) {
    return {
        id, name: `Customer ${id}`, phone: '1711100001', country_code: '+880', dial: '8801711100001',
        is_guest: isGuest, last_purchase_at: '01-10-2026', days_since: 23, purchase_count: 1,
        purchase_total: '500.00', last_note: null, last_sms_at: null,
    };
}

// is_guest is the Ask enum (YES 5, NO 10), so both values are truthy: a
// bare v-if="row.is_guest" put the Guest badge on every row.
test('the guest badge shows only for is_guest YES, not for every row', async () => {
    const html = await renderPage([row(1, askEnum.NO), row(2, askEnum.YES), row(3, askEnum.NO)]);
    assert.equal(html.split('label.guest').length - 1, 1, 'exactly one of three rows is a guest');

    const source = await read(pageFile);
    assert.match(source, /row\.is_guest\s*===\s*enums\.askEnum\.YES/, 'compared with askEnum.YES, not truthiness');
    assert.match(source, /import askEnum from "\.\.\/\.\.\/\.\.\/enums\/modules\/askEnum"/);
});

test('a failed list load tells the owner instead of leaving an empty table', async () => {
    const { calls, alerts } = spyAlerts();
    const page = await loadScript(pageFile, alerts);
    const network = new Error('Network Error');
    const context = {
        ...page.methods,
        loading: { isActive: false },
        props: { search: { paginate: 1, page: 1, per_page: 10, group: 'lapsed_7', search: '' } },
        $store: { dispatch: () => Promise.reject(network) },
    };

    context.list();
    await settle();

    assert.equal(context.loading.isActive, false);
    assert.equal(calls.length, 1, 'one error toast');
    assert.equal(calls[0].args[0], network);
});

function modalContext(modal, failure) {
    return {
        ...modal.methods,
        saving: true,
        errors: {},
        form: { channel: 1, note: 'called' },
        history: [],
        customer: { id: 9, name: 'K', country_code: '+880', phone: '1711100001' },
        loading: { isActive: false },
        $emit: () => {},
        $t: key => key,
        $store: { dispatch: () => Promise.reject(failure) },
    };
}

test('a note save that fails without a response (network down) shows a toast instead of throwing', async () => {
    const { calls, alerts } = spyAlerts();
    const modal = await loadScript(modalFile, alerts);

    for (const failure of [new Error('Network Error'), Object.assign(new Error('Bad Gateway'), { response: {} })]) {
        calls.length = 0;
        const context = modalContext(modal, failure);

        context.submit();
        await settle();

        assert.equal(context.saving, false);
        assert.equal(calls.length, 1, `one error toast for "${failure.message}"`);
        assert.equal(calls[0].args[0], failure);
    }
});

test('a note save refused by validation shows the field errors and no toast', async () => {
    const { calls, alerts } = spyAlerts();
    const modal = await loadScript(modalFile, alerts);
    const context = modalContext(modal, { response: { data: { errors: { note: ['The note field is required.'] } } } });

    context.submit();
    await settle();

    assert.equal(context.saving, false);
    assert.equal(context.errors.note[0], 'The note field is required.');
    assert.equal(calls.length, 0);
});
