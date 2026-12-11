import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse } from '@vue/compiler-sfc';
import * as leadSmsModule from '../../resources/js/services/leadSms.js';

// Task 5 of the Incomplete Orders feature: the admin worklist for abandoned
// checkouts. The API (Task 4) is already live at admin/incomplete-orders; this
// page is the first thing to call it. See task-5-brief.md for the exact
// labels/copy and the ambiguity resolutions this file encodes as assertions.

const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');

const COMPONENT = 'resources/js/components/admin/incompleteOrders/IncompleteOrdersComponent.vue';
const ROUTE_MODULE = 'resources/js/router/modules/incompleteOrderRoutes.js';

// Every label the component is expected to call through $t. Keeping this list
// explicit (rather than only scraping the source) means a key typo in the
// component shows up as a mismatch against this list too.
const REQUIRED_KEYS = [
    'menu.incomplete_orders',
    'label.search',
    'label.lead_tab_open',
    'label.lead_tab_ordered',
    'label.lead_tab_closed',
    'label.lead_tab_all',
    'label.customer',
    'label.guest',
    'label.whatsapp',
    'label.address',
    'label.basket',
    'label.no_items',
    'label.total',
    'label.lead_step_1',
    'label.lead_step_2',
    'label.lead_step_3',
    'label.lead_step_4',
    'label.status',
    'label.lead_status_1',
    'label.lead_status_2',
    'label.lead_status_3',
    'label.lead_status_4',
    'label.note',
    'label.lead_saved',
    'label.lead_sms_sent',
    'label.lead_sms_opened',
    'label.lead_sms_failed',
    'label.lead_sms_summary',
    'message.no_data_found',
    'courier.ago_now',
    'courier.ago_minutes',
    'courier.ago_hours',
    'courier.ago_days',
];

/** The component's script block, run with its imports stubbed. */
async function loadScript(file, axios) {
    const { descriptor } = parse(await read(file));
    const code = (await transform(descriptor.script.content, { format: 'cjs', loader: 'js' })).code;
    const module = { exports: {} };
    vm.runInNewContext(code, {
        module,
        exports: module.exports,
        setTimeout, clearTimeout,
        require(path) {
            const name = path.split('/').pop().replace(/\.(js|vue|css)$/, '');
            if (name === 'axios') return { __esModule: true, default: axios };
            if (name === 'alertService') return { __esModule: true, default: { error() {}, success() {}, downloadError() {} } };
            if (name === 'steadfastCourier') {
                return {
                    __esModule: true,
                    timeAgo(iso) {
                        if (!iso) return null;
                        const minutes = Math.max(0, Math.floor((Date.parse('2026-11-23T12:00:00Z') - Date.parse(iso)) / 60000));
                        if (minutes < 1) return ['courier.ago_now', {}];
                        if (minutes < 60) return ['courier.ago_minutes', { n: minutes }];
                        const hours = Math.floor(minutes / 60);
                        if (hours < 24) return ['courier.ago_hours', { n: hours }];
                        return ['courier.ago_days', { n: Math.floor(hours / 24) }];
                    },
                };
            }
            // The real tag rules (tests/js/leadSms.test.js covers them alone).
            if (name === 'leadSms') return leadSmsModule;
            return { __esModule: true, default: { render: () => null } };
        },
    });
    return module.exports.default;
}

/** A component instance without Vue: data, methods and live computed getters. */
function instance(component, props = {}) {
    const ctx = { $t: (key, params) => (params ? key + JSON.stringify(params) : key), $emit() {}, $nextTick: fn => fn() };
    Object.assign(ctx, props);
    Object.assign(ctx, component.data ? component.data.call(ctx) : {});
    Object.assign(ctx, component.methods || {});
    for (const [name, fn] of Object.entries(component.computed || {})) {
        Object.defineProperty(ctx, name, { get: () => fn.call(ctx), configurable: true });
    }
    return ctx;
}

const flush = () => new Promise(resolve => setTimeout(resolve, 0));

// Values built inside the vm realm have a different Array/Object prototype
// than this file's, so assert/strict's deepEqual calls them unequal even when
// every value matches. A JSON round trip drops the foreign prototype.
const plain = value => JSON.parse(JSON.stringify(value));

function fakeAxios(responses = {}) {
    const calls = [];
    return {
        calls,
        get(url, config) {
            calls.push({ method: 'GET', url, config });
            return Promise.resolve(responses.get || { data: { data: [], meta: {}, links: {} } });
        },
        patch(url, body) {
            calls.push({ method: 'PATCH', url, body });
            return Promise.resolve(responses.patch || { data: { data: {} } });
        },
    };
}

test('the route declares the admin path, name and permission', async () => {
    const source = await read(ROUTE_MODULE);
    assert.match(source, /path:\s*"\/admin\/incomplete-orders"/);
    assert.match(source, /name:\s*"admin\.incompleteOrders"/);
    assert.match(source, /permissionUrl:\s*"incomplete-orders"/);
    assert.match(source, /breadcrumb:\s*"incomplete_orders"/);
    assert.match(source, /isFrontend:\s*false/);
    assert.match(source, /auth:\s*true/);
});

test('router/index.js imports and registers the incomplete orders route module', async () => {
    const index = await read('resources/js/router/index.js');
    assert.match(index, /import incompleteOrderRoutes from "\.\/modules\/incompleteOrderRoutes"/);
    assert.match(index, /^\s*incompleteOrderRoutes,?$/m);
});

test('the component compiles', async () => {
    const { compileTemplate } = await import('@vue/compiler-sfc');
    const { descriptor } = parse(await read(COMPONENT));
    const compiled = compileTemplate({ filename: COMPONENT, id: 'incomplete-orders', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
    assert.deepEqual(compiled.errors, []);
});

test('it loads the list, the summary, and saves a status change by PATCH', async () => {
    const axios = fakeAxios({
        get: { data: { data: [{ id: 5, name: 'Rima', phone: '01711111111', dial: 'tel:+8801711111111', whatsapp: 'https://wa.me/8801711111111', status: 1, step: 2, note: '', items: [], total: 500 }], meta: { from: 1, to: 1, total: 1 }, links: {} } },
        patch: { data: { data: { id: 5, status: 3, note: '' } } },
    });
    const Component = await loadScript(COMPONENT, axios);
    const ctx = instance(Component);

    ctx.load();
    await flush();

    const listCall = axios.calls.find(call => call.method === 'GET' && call.url === 'admin/incomplete-orders');
    assert.ok(listCall, 'GET admin/incomplete-orders was called');
    assert.equal(listCall.config.params.tab, 'open', 'defaults to the open tab');
    assert.equal(ctx.leads.length, 1);
    assert.equal(ctx.leads[0].name, 'Rima');

    ctx.loadSummary();
    await flush();
    assert.ok(axios.calls.some(call => call.method === 'GET' && call.url === 'admin/incomplete-orders/summary'));

    const lead = ctx.leads[0];
    lead.status = 3;
    ctx.saveStatus(lead);
    await flush();
    const patchCall = axios.calls.find(call => call.method === 'PATCH');
    assert.ok(patchCall, 'a PATCH was sent');
    assert.equal(patchCall.url, 'admin/incomplete-orders/5');
    assert.equal(patchCall.body.status, 3);
});

test('switching tabs resets to page one and keeps the tab in the request', async () => {
    const axios = fakeAxios();
    const Component = await loadScript(COMPONENT, axios);
    const ctx = instance(Component);

    ctx.search.page = 4;
    ctx.selectTab('ordered');
    await flush();

    const call = axios.calls.find(call => call.method === 'GET' && call.url === 'admin/incomplete-orders');
    assert.equal(call.config.params.tab, 'ordered');
    assert.equal(call.config.params.page, 1);
    assert.equal(ctx.search.tab, 'ordered');
});

// Final review, finding 11: the spec asks for 20 per page, not the admin
// default of 10 most other lists here use.
test('the default page size is 20, per the spec', async () => {
    const axios = fakeAxios();
    const Component = await loadScript(COMPONENT, axios);
    const ctx = instance(Component);

    ctx.load();
    await flush();

    const call = axios.calls.find(call => call.method === 'GET' && call.url === 'admin/incomplete-orders');
    assert.equal(call.config.params.per_page, 20);
});

// Final review, finding 6: a matched POS till sale must open in the POS
// order view, never the online one - the same decision
// SoldBeyondStockComponent's orderLink() makes from `source`/`order_id`.
test('orderLink sends a matched till sale to the POS order view, and an online one to the regular view', async () => {
    const axios = fakeAxios();
    const Component = await loadScript(COMPONENT, axios);
    const ctx = instance(Component);

    assert.deepEqual(plain(ctx.orderLink({ id: 9, type: 'pos' })), { name: 'admin.pos.orders.show', params: { id: 9 } });
    assert.deepEqual(plain(ctx.orderLink({ id: 5, type: 'online' })), { name: 'admin.order.show', params: { id: 5 } });
});

// Final review, finding 12: the search box used to fire runSearch from both
// @keyup.enter and the form's own @submit.prevent, sending the request
// twice for one press of Enter.
test('the search box has no keyup.enter handler - the form submit alone runs the search', async () => {
    const source = await read(COMPONENT);
    const inputTag = source.slice(source.indexOf('id="incompleteOrdersSearch"'), source.indexOf('/>', source.indexOf('id="incompleteOrdersSearch"')));
    assert.doesNotMatch(inputTag, /@keyup\.enter/);
    assert.match(source, /@submit\.prevent="runSearch"/);
});

test('a note saves on blur only when it changed', async () => {
    const axios = fakeAxios({
        get: { data: { data: [{ id: 9, name: 'Karim', note: 'first', status: 1, step: 1, items: [], total: 0 }], meta: {}, links: {} } },
        patch: { data: { data: { id: 9, note: 'second', status: 1 } } },
    });
    const Component = await loadScript(COMPONENT, axios);
    const ctx = instance(Component);

    ctx.load();
    await flush();
    const lead = ctx.leads[0];

    // Unchanged: blurring without editing sends nothing.
    ctx.saveNote(lead);
    await flush();
    assert.equal(axios.calls.filter(call => call.method === 'PATCH').length, 0);

    lead.note = 'second';
    ctx.saveNote(lead);
    await flush();
    const patchCall = axios.calls.find(call => call.method === 'PATCH');
    assert.ok(patchCall);
    assert.equal(patchCall.url, 'admin/incomplete-orders/9');
    assert.equal(patchCall.body.note, 'second');
});

// Fix round 1: a status save and a note save can be in flight together (status
// picked, then the note blurred before that PATCH returns, or the reverse).
// Each response only carries what *that* request changed as far as the server
// is concerned - whichever lands second must not use its stale copy of the
// other field to stomp on what the first one just saved.
test('a note save in flight with a status save only ever applies its own field', async () => {
    const patchResolvers = [];
    const calls = [];
    const axios = {
        get(url, config) {
            calls.push({ method: 'GET', url, config });
            return Promise.resolve({ data: { data: [{ id: 5, name: 'Rima', status: 1, note: 'first', step: 1, items: [], total: 0 }], meta: {}, links: {} } });
        },
        patch(url, body) {
            calls.push({ method: 'PATCH', url, body });
            return new Promise((resolve) => patchResolvers.push(resolve));
        },
    };
    const Component = await loadScript(COMPONENT, axios);
    const ctx = instance(Component);

    ctx.load();
    await flush();
    const lead = ctx.leads[0];

    lead.status = 3;
    ctx.saveStatus(lead); // PATCH #1 (status), left in flight
    lead.note = 'typed while the status save is in flight';
    ctx.saveNote(lead); // PATCH #2 (note), started before #1 returns

    // The note's PATCH lands first. Its response's status is whatever the
    // server had before the status PATCH's write landed - applying it must
    // not revert the card's status.
    patchResolvers[1]({ data: { data: { id: 5, status: 1, note: 'typed while the status save is in flight', handled_by_name: 'Staff' } } });
    await flush();
    assert.equal(lead.status, 3, 'the note save must not touch status');
    assert.equal(lead.note, 'typed while the status save is in flight');

    // The status PATCH lands after. Its response's note is whatever the
    // server had before the note PATCH's write landed - applying it must not
    // revert the card's note.
    patchResolvers[0]({ data: { data: { id: 5, status: 3, note: 'first', handled_by_name: 'Staff' } } });
    await flush();
    assert.equal(lead.status, 3);
    assert.equal(lead.note, 'typed while the status save is in flight', 'the status save must not touch note');
});

test('the four tabs are open, ordered, closed and all', async () => {
    const axios = fakeAxios();
    const Component = await loadScript(COMPONENT, axios);
    const ctx = instance(Component);
    assert.deepEqual(plain(ctx.tabs.map(tab => tab.id)), ['open', 'ordered', 'closed', 'all']);
    assert.deepEqual(plain(ctx.tabs.map(tab => tab.label)), ['label.lead_tab_open', 'label.lead_tab_ordered', 'label.lead_tab_closed', 'label.lead_tab_all']);
});

test('the status select offers 1-4 labelled from label.lead_status_*', async () => {
    const axios = fakeAxios();
    const Component = await loadScript(COMPONENT, axios);
    const ctx = instance(Component);
    assert.deepEqual(plain(ctx.statusOptions), [1, 2, 3, 4]);
    for (const status of [1, 2, 3, 4]) {
        assert.equal(ctx.statusLabel(status), 'label.lead_status_' + status);
    }
});

test('a basket line reads name, optional variation, and quantity', async () => {
    const axios = fakeAxios();
    const Component = await loadScript(COMPONENT, axios);
    const ctx = instance(Component);
    assert.equal(ctx.basketLine({ name: 'Soap', variation: null, quantity: 2 }), 'Soap × 2');
    assert.equal(ctx.basketLine({ name: 'Soap', variation: '100ml', quantity: 1 }), 'Soap (100ml) × 1');
});

// The automatic reminder text (2026-12-12): each card says what happened to
// it, and one line under the tabs says what the texts brought back.
test('a card says what happened to the reminder text', async () => {
    const Component = await loadScript(COMPONENT, fakeAxios());
    const ctx = instance(Component);

    assert.deepEqual(plain(ctx.smsTags(null)), []);
    assert.deepEqual(plain(ctx.smsTags(undefined)), []);

    const sent = plain(ctx.smsTags({ state: 'sent', at: '2026-12-12T15:05:00+06:00', failure: null, opened_at: null }));
    assert.equal(sent.length, 1);
    assert.match(sent[0].text, /^label\.lead_sms_sent\{"time":"[^"]+","reason":""\}$/);
    assert.match(sent[0].tone, /bg-/);
    assert.match(sent[0].icon, /^fa-solid fa-/);

    const opened = plain(ctx.smsTags({ state: 'sent', at: '2026-12-12T15:05:00+06:00', failure: null, opened_at: '2026-12-12T15:09:00+06:00' }));
    assert.equal(opened.length, 2);
    assert.match(opened[1].text, /^label\.lead_sms_opened/);
    assert.notEqual(opened[1].tone, opened[0].tone, 'an opened link stands out from a sent text');

    const failed = plain(ctx.smsTags({ state: 'failed', at: '2026-12-12T15:05:00+06:00', failure: '1007: Balance Insufficient', opened_at: null }));
    assert.equal(failed.length, 1);
    assert.match(failed[0].text, /^label\.lead_sms_failed/);
    assert.match(failed[0].text, /1007: Balance Insufficient/);
    assert.match(failed[0].tone, /red/);
});

test('the line about reminder texts appears only once one has gone out', async () => {
    const Component = await loadScript(COMPONENT, fakeAxios());
    const ctx = instance(Component);

    assert.equal(ctx.smsSummaryText, '', 'nothing before the summary loads');

    ctx.summary = { open: 3, ordered: 1, closed: 0, all: 4, sms: { days: 30, sent: 0, opened: 0, ordered: 0 } };
    assert.equal(ctx.smsSummaryText, '');

    // An answer from a server that predates the feature carries no sms block.
    ctx.summary = { open: 3, ordered: 1, closed: 0, all: 4 };
    assert.equal(ctx.smsSummaryText, '');

    ctx.summary = { open: 3, ordered: 1, closed: 0, all: 4, sms: { days: 30, sent: 4, opened: 2, ordered: 1 } };
    assert.equal(ctx.smsSummaryText, 'label.lead_sms_summary{"days":30,"sent":4,"opened":2,"ordered":1}');
});

test('the template prints the tags on each card and the line under the tabs', async () => {
    const source = await read(COMPONENT);

    assert.match(source, /v-for="tag in smsTags\(lead\.sms\)"/);
    assert.match(source, /class="incomplete-orders-sms db-table-badge[^"]*"\s+:class="tag\.tone"/);
    assert.match(source, /<i :class="tag\.icon" aria-hidden="true"><\/i>/);
    assert.match(source, /\{\{ tag\.text \}\}/);
    assert.match(source, /v-if="smsSummaryText"[^>]*>\s*\{\{ smsSummaryText \}\}/);
});

test('the template dials and WhatsApps the lead with Font Awesome icons, never the blank Iconly glyph', async () => {
    const source = await read(COMPONENT);
    assert.match(source, /:href="lead\.dial"/);
    assert.match(source, /:href="lead\.whatsapp"/);
    assert.match(source, /target="_blank"/);
    assert.match(source, /rel="noopener"/);
    assert.match(source, /fa-solid fa-phone/);
    assert.match(source, /fa-brands fa-whatsapp/);
    assert.doesNotMatch(source, /lab-line-call/);
});

test('the template renders only literal $t keys that are in the required list', async () => {
    const source = await read(COMPONENT);
    const literalKeys = [...source.matchAll(/\$t\(\s*['"]([\w.]+)['"]/g)].map(match => match[1]);
    assert.ok(literalKeys.length > 10, 'the component actually calls $t with literal keys');
    for (const key of literalKeys) {
        assert.ok(REQUIRED_KEYS.includes(key), `${key} is not in REQUIRED_KEYS (or REQUIRED_KEYS is stale)`);
    }
});

test('every label the component uses exists in en.json, bn.json and ar.json', async () => {
    for (const language of ['en', 'bn', 'ar']) {
        const content = await read(`resources/js/languages/${language}.json`);
        for (const key of REQUIRED_KEYS) {
            const leaf = key.split('.').pop();
            assert.ok(content.includes(`"${leaf}":`), `${language}.json is missing "${leaf}" (for ${key})`);
        }
    }
});
