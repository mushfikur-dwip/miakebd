import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import statusEnum from '../../resources/js/enums/modules/statusEnum.js';

// Website orders take stock from a packing branch (2026-11-10): chosen on the
// Stock page, shown as "Packed at" on the admin order page. Back office only.

const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');

const SCREENS = [
    'resources/js/components/admin/stock/StockListComponent.vue',
    'resources/js/components/admin/onlineOrders/OnlineOrderShowComponent.vue',
];

test('the Stock page and the order page compile', async () => {
    for (const file of SCREENS) {
        const { descriptor } = parse(await read(file));
        const compiled = compileTemplate({ filename: file, id: 'online-packing', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
        assert.deepEqual(compiled.errors, [], file);
    }
});

test('the packing picker names an icon that exists', async () => {
    const awesome = await read('public/themes/default/fonts/fontawesome/fontawesome.css');
    const stock = await read('resources/js/components/admin/stock/StockListComponent.vue');
    const bar = stock.slice(stock.indexOf('id="online-packing"'), stock.indexOf('id="stock-filter"'));
    for (const cls of new Set(bar.match(/\bfa-[a-z0-9-]+/g) || [])) {
        if (['fa-solid', 'fa-regular', 'fa-brands'].includes(cls)) continue;
        assert.ok(awesome.includes('.' + cls + ':') || awesome.includes('.' + cls + ','), cls);
    }
});

test('every online_packing label exists in every language, free of vue-i18n syntax', async () => {
    const stock = await read('resources/js/components/admin/stock/StockListComponent.vue');
    const used = new Set([...stock.matchAll(/online_packing\.([a-z_]+)/g)].map(match => match[1]));
    assert.deepEqual([...used].sort(), ['hint_branch', 'hint_none', 'label', 'saved', 'saved_none', 'whole_shop']);
    for (const language of ['en', 'bn', 'ar']) {
        const section = JSON.parse(await read(`resources/js/languages/${language}.json`)).online_packing;
        for (const key of used) {
            assert.ok(typeof section[key] === 'string' && section[key] !== '', `${language}.json online_packing.${key}`);
            assert.doesNotMatch(section[key], /[@|$]/, `${language}.json online_packing.${key}`);
        }
    }
});

test('the order page shows Packed at from the admin-only field, for any order', async () => {
    const show = await read('resources/js/components/admin/onlineOrders/OnlineOrderShowComponent.vue');
    assert.match(show, /v-if="order\.packed_at_name"/);
    assert.doesNotMatch(show, /order\.branch_name/, 'the branch comes from packed_at_name now');
});

async function loadStockPage(store, alerts) {
    const { descriptor } = parse(await read('resources/js/components/admin/stock/StockListComponent.vue'));
    const module = { exports: {} };
    const esm = value => ({ __esModule: true, default: value });
    vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs', loader: 'js' })).code, {
        module,
        exports: module.exports,
        require(path) {
            const name = path.split('/').pop().replace(/[.](js|vue)$/, '');
            if (name === 'statusEnum') return esm(statusEnum);
            if (name === 'alertService') return esm({ error: m => alerts.push(['error', m]), success: m => alerts.push(['success', m]) });
            if (name === 'appService') return esm({ permissionChecker: () => true, requestHandler: () => '' });
            if (name === 'env') return esm({ API_URL: 'http://localhost' });
            if (name === 'forEach') return esm(() => {});
            return esm({ render: () => null });
        },
    });
    return module.exports.default;
}

function page(component, store) {
    const ctx = { $t: (key, values) => key + (values ? JSON.stringify(values) : ''), $store: store };
    Object.assign(ctx, component.data.call(ctx));
    Object.assign(ctx, component.methods);
    for (const [name, fn] of Object.entries(component.computed)) {
        Object.defineProperty(ctx, name, { get: () => fn.call(ctx), configurable: true });
    }
    return ctx;
}

test('choosing a branch saves it, and the whole shop clears it', async () => {
    const state = { online_packing_outlet_id: null, stock_cannot_be_zero: true };
    const sent = [];
    const alerts = [];
    const store = {
        getters: { 'stock/setup': state, 'outlet/lists': [{ id: 4, name: 'RAMC' }, { id: 6, name: 'Prime' }] },
        dispatch(action, payload) {
            sent.push([action, JSON.parse(JSON.stringify(payload))]);
            state.online_packing_outlet_id = payload.outlet_id;
            return Promise.resolve({ data: { data: state } });
        },
    };
    const stock = page(await loadStockPage(store, alerts), store);

    assert.equal(stock.packingBranch, '');
    stock.setPacking({ target: { value: '4' } });
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(sent.at(-1), ['stock/onlinePacking', { outlet_id: 4 }]);
    assert.equal(stock.packingBranch, 4);
    assert.equal(stock.packingBranchName, 'RAMC');
    assert.deepEqual(alerts.at(-1), ['success', 'online_packing.saved{"branch":"RAMC"}']);

    stock.setPacking({ target: { value: '' } });
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(sent.at(-1), ['stock/onlinePacking', { outlet_id: null }]);
    assert.deepEqual(alerts.at(-1), ['success', 'online_packing.saved_none']);
});

test('a refused save puts the picker back to what is saved', async () => {
    const state = { online_packing_outlet_id: 6, stock_cannot_be_zero: true };
    const alerts = [];
    const store = {
        getters: { 'stock/setup': state, 'outlet/lists': [{ id: 4, name: 'RAMC' }, { id: 6, name: 'Prime' }] },
        dispatch: () => Promise.reject({ response: { status: 403, data: { message: 'This action is unauthorized.' } } }),
    };
    const stock = page(await loadStockPage(store, alerts), store);
    const select = { value: '4' };

    stock.setPacking({ target: select });
    await new Promise(resolve => setImmediate(resolve));

    assert.equal(select.value, 6);
    assert.equal(alerts.at(-1)[0], 'error');
});
