import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as renderer from 'vue/server-renderer';
import { loadVueComponent } from './helpers/loadVueComponent.js';

// Task 6: the group picker on the Customer Message (bulk SMS) admin page.
// The owner opens this page from Customer Follow-up with ?audience=lapsed_30
// (etc.) to text only customers who stopped buying. Every recipient is one
// paid SMS, so what the page shows as the count and what it sends must be
// the same group - see .superpowers/sdd/2026-10-24-customer-follow-up/task-6-brief.md.
const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');
const componentFile = 'resources/js/components/admin/customerMessage/CustomerMessageComponent.vue';

test('customer message compiles with the audience select and reads it from the route', async () => {
    const source = await read(componentFile);
    const { descriptor } = parse(source);
    const compiled = compileTemplate({ filename: componentFile, id: 'customer-message', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
    assert.deepEqual(compiled.errors, []);

    assert.match(source, /\$route\.query\.audience/);
    assert.match(source, /form\.audience/);
    assert.match(source, /audience_all/);
    assert.match(source, /lapsed_30/);
    assert.match(source, /smsCampaign\/audience/);
});

// The real methods below, loaded and called with a fake `this`, rather than
// just grepping the source - a passing grep would survive the guard in the
// race test being deleted.
const component = await loadVueComponent(new URL('../../' + componentFile, import.meta.url));

function makeContext(overrides = {}) {
    return {
        ...component.methods,
        loading: { isActive: false },
        form: { title: '', message: 'hi {name}', audience: 'all' },
        test: { country_code: '', phone: '' },
        errors: {},
        audience: null,
        audienceFor: null,
        campaign: null,
        running: false,
        cancelled: false,
        $t: key => key,
        $route: { query: {} },
        $store: { dispatch: () => Promise.resolve({ data: { total: 0 } }) },
        ...overrides,
    };
}

test('mounted starts on the route group when it is a real one, and ignores anything else', () => {
    const unknown = makeContext({ $route: { query: { audience: 'vip' } } });
    component.mounted.call(unknown);
    assert.equal(unknown.form.audience, 'all');

    const absent = makeContext();
    component.mounted.call(absent);
    assert.equal(absent.form.audience, 'all');

    const known = makeContext({ $route: { query: { audience: 'lapsed_30' } } });
    component.mounted.call(known);
    assert.equal(known.form.audience, 'lapsed_30');
});

test('a stale audience response is dropped, even though it resolves after the current one already landed', async () => {
    const resolvers = [];
    const context = makeContext({
        form: { title: '', message: 'hi {name}', audience: 'lapsed_7' },
        $store: { dispatch: () => new Promise(resolve => resolvers.push(resolve)) },
    });

    context.loadAudience(); // in flight for lapsed_7
    const firstRequest = resolvers[0];

    context.form.audience = 'lapsed_14';
    context.loadAudience(); // in flight for lapsed_14; resets audience/audienceFor to null
    const secondRequest = resolvers[1];

    // The second (current) request lands first - the common case, but not
    // the one this guard exists for.
    secondRequest({ data: { total: 40 } });
    await Promise.resolve();
    await Promise.resolve();
    assert.equal(context.audience, 40);
    assert.equal(context.audienceFor, 'lapsed_14');
    assert.equal(component.computed.canStart.call(context), true, 'count matches the selected group');

    // The first (stale, lapsed_7) request now lands late. Because
    // form.audience has since moved to lapsed_14, it must be ignored rather
    // than overwrite the correct count or flip audienceFor back.
    firstRequest({ data: { total: 999 } });
    await Promise.resolve();
    await Promise.resolve();
    assert.equal(context.audience, 40, 'stale response did not overwrite the current count');
    assert.equal(context.audienceFor, 'lapsed_14');
    assert.equal(component.computed.canStart.call(context), true);
});

test('canStart is false while only a response for a different group has arrived', async () => {
    const resolvers = [];
    const context = makeContext({
        form: { title: '', message: 'hi {name}', audience: 'lapsed_7' },
        $store: { dispatch: () => new Promise(resolve => resolvers.push(resolve)) },
    });

    context.loadAudience(); // for lapsed_7
    const staleRequest = resolvers[0];

    context.form.audience = 'lapsed_14'; // operator changes the group again
    context.loadAudience(); // for lapsed_14; audience/audienceFor are null again

    // Only the stale (lapsed_7) response has arrived so far.
    staleRequest({ data: { total: 25 } });
    await Promise.resolve();
    await Promise.resolve();

    assert.equal(context.audience, null, 'dropped, not shown as the new group\'s count');
    assert.equal(component.computed.canStart.call(context), false, 'Send must stay disabled with no matching count yet');
});

test('reset keeps the selected audience instead of wiping it to "all"', () => {
    const context = makeContext({
        form: { title: 'Eid Promo', message: 'hello', audience: 'regular' },
        campaign: { id: 7 },
        running: true,
        cancelled: true,
        audience: 12,
        audienceFor: 'regular',
        errors: { message: ['required'] },
    });

    context.reset();

    assert.equal(context.campaign, null);
    assert.equal(context.running, false);
    assert.equal(context.cancelled, false);
    // Plain-field checks, not assert.deepEqual: the objects reset() builds
    // are literals evaluated inside loadVueComponent's vm context, so they
    // carry that realm's Object.prototype rather than this test file's -
    // deepStrictEqual treats that prototype mismatch as inequality even
    // when every own property matches.
    assert.equal(Object.keys(context.errors).length, 0);
    assert.equal(context.form.title, '');
    assert.equal(context.form.message, '');
    assert.equal(context.form.audience, 'regular');
});

test('audienceLabel: "all" and the legacy null share a label, each group gets its own', () => {
    const context = makeContext();
    assert.equal(context.audienceLabel(null), 'label.audience_all');
    assert.equal(context.audienceLabel('all'), 'label.audience_all');
    assert.equal(context.audienceLabel('lapsed_7'), 'label.audience_lapsed_7');
    assert.equal(context.audienceLabel('lapsed_14'), 'label.audience_lapsed_14');
    assert.equal(context.audienceLabel('lapsed_30'), 'label.audience_lapsed_30');
    assert.equal(context.audienceLabel('regular'), 'label.audience_regular');
});

// The last thing between the owner and a paid send: for a group it must say
// which group, so "12 customers" cannot be mistaken for the whole list.
test('the send confirm names the group, and keeps the old wording for everyone', async () => {
    const $t = (key, params) => params ? `${key} ${JSON.stringify(params)}` : key;

    const all = makeContext({ form: { title: '', message: 'hi', audience: 'all' }, audience: 1200, $t });
    assert.equal(all.confirmText(), 'label.campaign_confirm {"count":1200}');

    const group = makeContext({ form: { title: '', message: 'hi', audience: 'lapsed_30' }, audience: 12, $t });
    assert.equal(group.confirmText(), 'label.campaign_confirm_group {"count":12,"group":"label.audience_lapsed_30"}');

    assert.match(await read(componentFile), /window\.confirm\(\s*this\.confirmText\(\)\s*\)/, 'the confirm shows confirmText()');

    const en = JSON.parse(await read('resources/js/languages/en.json'));
    assert.match(en.label.campaign_confirm_group, /\{count\}/);
    assert.match(en.label.campaign_confirm_group, /\{group\}/);
    assert.match(en.label.campaign_confirm_group, /costs money/, 'keeps the cost warning');
});

// Disabled-while-sending and the send/send_to_all label switch are
// template-only bindings - loadVueComponent above only transpiles <script>,
// so they are not reachable through it. Rendered here instead, the same way
// socialLinks.test.js renders SocialLinksComponent: compile the real
// template to an SSR render function and run it against the real script.
const cmDescriptor = parse(await read(componentFile)).descriptor;
const cmScript = { exports: {} };
vm.runInNewContext((await transform(cmDescriptor.script.content, { format: 'cjs' })).code, {
    module: cmScript,
    exports: cmScript.exports,
    // LoadingComponent is unconditionally in the template and needs a
    // renderable stub; alertService/appService are never called by the
    // paths under test here (no method that uses them runs during render).
    require: (path) => path.endsWith('/LoadingComponent') ? { render: () => null } : {},
});
const cmCompiled = compileTemplate({ filename: componentFile, id: 'customer-message-ssr', source: cmDescriptor.template.content, ssr: true, ssrCssVars: [] });
assert.deepEqual(cmCompiled.errors, []);
const cmTemplate = { exports: {} };
vm.runInNewContext((await transform(cmCompiled.code, { format: 'cjs' })).code, {
    module: cmTemplate,
    exports: cmTemplate.exports,
    require: name => name === 'vue' ? Vue : renderer,
});

async function renderCustomerMessage(overrides = {}) {
    const base = cmScript.exports.default.data();
    const data = { ...base, ...overrides, form: { ...base.form, ...(overrides.form || {}) } };
    const app = Vue.createSSRApp({ ...cmScript.exports.default, data: () => data, ssrRender: cmTemplate.exports.ssrRender });
    // $t and $store are plugin-provided globals in the real app; stubbed here
    // as global properties rather than props, since this component has none.
    app.config.globalProperties.$t = (key) => key;
    app.config.globalProperties.$store = { getters: { 'smsCampaign/lists': [] } };
    return renderer.renderToString(app);
}

// Scoped to the main action button's own classes: the page also has a
// "send a test SMS" button whose label is always button.send regardless of
// the selected audience, and a naive substring match would pick that up.
function mainButtonText(html) {
    return html.match(/rounded-lg mt-3 disabled:opacity-60">([^<]*)</)[1].trim();
}

test('the send button reads "send to all" only for the all-customers group', async () => {
    const all = await renderCustomerMessage({ form: { audience: 'all' } });
    assert.equal(mainButtonText(all), 'button.send_to_all');

    const group = await renderCustomerMessage({ form: { audience: 'lapsed_30' } });
    assert.equal(mainButtonText(group), 'button.send');
});

test('the audience select is disabled only while a campaign exists or is running', async () => {
    const idle = await renderCustomerMessage({ campaign: null, running: false });
    assert.doesNotMatch(idle.match(/<select[^>]*id="audience"[^>]*>/)[0], /disabled/);

    const withCampaign = await renderCustomerMessage({
        campaign: { id: 1, sent_count: 0, total_count: 10, failed_count: 0, is_finished: false },
        running: false,
    });
    assert.match(withCampaign.match(/<select[^>]*id="audience"[^>]*>/)[0], /disabled/);

    const whileRunning = await renderCustomerMessage({ campaign: null, running: true });
    assert.match(whileRunning.match(/<select[^>]*id="audience"[^>]*>/)[0], /disabled/);
});
