import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import monthService from '../../resources/js/services/monthService.js';
import statusEnum from '../../resources/js/enums/modules/statusEnum.js';

// Sold beyond stock (2026-10-31): the Stock page's "Sold beyond stock" report.
// It opens on this month for every place, narrows by branch (0 = website),
// and a row opens that item's orders, each linking to its own order page.

const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');
const pageFile = 'resources/js/components/admin/stock/SoldBeyondStockComponent.vue';
const plain = value => JSON.parse(JSON.stringify(value));

async function loadScript(file) {
    const { descriptor } = parse(await read(file));
    const module = { exports: {} };
    vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs', loader: 'js' })).code, {
        module,
        exports: module.exports,
        require(path) {
            const name = path.split('/').pop().replace(/[.](js|vue)$/, '');
            if (name === 'monthService') return { __esModule: true, default: monthService };
            if (name === 'statusEnum') return { __esModule: true, default: statusEnum };
            if (name === 'alertService') return { __esModule: true, default: { error() {}, success() {} } };
            return { render: () => null };
        },
    });
    return module.exports.default;
}

const items = [
    { product_id: 1, item_type: 'App\\Models\\Product', item_id: 1, product_name: 'Soap', variation_names: null, sku: 'SOAP1', units: 6, orders: 3 },
];
const orders = [
    { order_id: 9, order_serial_no: '311026009', order_datetime: '2026-10-12 10:00:00', branch_name: null, source: 'online', units: 3 },
    { order_id: 5, order_serial_no: '311026005', order_datetime: '2026-10-10 10:00:00', branch_name: 'Main', source: 'pos', units: 2 },
];

/** A page instance with a store that records every request. */
async function openPage() {
    const Page = await loadScript(pageFile);
    const requests = [];
    const store = {
        getters: { 'outlet/lists': [{ id: 7, name: 'Main' }] },
        dispatch(action, payload) {
            requests.push([action, plain(payload ?? null)]);
            if (action === 'stock/soldBeyondStock') return Promise.resolve({ data: { data: items } });
            if (action === 'stock/soldBeyondStockOrders') return Promise.resolve({ data: { data: orders } });
            return Promise.resolve({ data: { data: [] } });
        },
    };
    const ctx = { ...Page.data.call({ $t: key => key }), ...Page.methods, $t: key => key, $store: store };
    for (const [name, fn] of Object.entries(Page.computed || {})) {
        Object.defineProperty(ctx, name, { get: () => fn.call(ctx), configurable: true });
    }
    return { page: ctx, mounted: () => Page.mounted.call(ctx), requests };
}

const lastOf = (requests, action) => requests.filter(([name]) => name === action).at(-1)?.[1];

test('opens on this month for every place', async () => {
    const { page, mounted, requests } = await openPage();
    await mounted();

    assert.deepEqual(lastOf(requests, 'stock/soldBeyondStock'), { ...monthService.monthOf(), outlet_id: '' });
    assert.equal(page.items.length, 1);
});

test('a row opens its orders for the same filters, and closes again', async () => {
    const { page, mounted, requests } = await openPage();
    await mounted();
    page.search.outlet_id = 0;

    await page.toggle(items[0]);
    assert.deepEqual(lastOf(requests, 'stock/soldBeyondStockOrders'),
        { ...monthService.monthOf(), outlet_id: 0, item_type: 'App\\Models\\Product', item_id: 1 });
    assert.equal(page.orders.length, 2);

    const before = requests.length;
    await page.toggle(items[0]);
    assert.equal(page.open, null, 'closed');
    assert.equal(requests.length, before, 'closing asks for nothing');
});

test('order links go to the till sale or the website order', async () => {
    const { page } = await openPage();

    assert.deepEqual(plain(page.orderLink(orders[1])), { name: 'admin.pos.orders.show', params: { id: 5 } });
    assert.deepEqual(plain(page.orderLink(orders[0])), { name: 'admin.order.show', params: { id: 9 } });
});

test('changing the branch reloads with it and keeps the month', async () => {
    const { page, mounted, requests } = await openPage();
    await mounted();

    page.search.outlet_id = 7;
    await page.load();
    assert.deepEqual(lastOf(requests, 'stock/soldBeyondStock'), { ...monthService.monthOf(), outlet_id: 7 });
});

test('the report page and the Stock page still compile', async () => {
    for (const file of [pageFile, 'resources/js/components/admin/stock/StockListComponent.vue']) {
        const { descriptor } = parse(await read(file));
        const compiled = compileTemplate({ filename: file, id: 'sold-beyond-page', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
        assert.deepEqual(compiled.errors, [], file);
    }
});

test('every new label exists in all three languages', async () => {
    const keys = [
        ['label', 'beyond_stock'], ['label', 'sold_beyond_stock'], ['label', 'units_beyond_stock'], ['label', 'online'],
        ['message', 'order_sold_beyond_stock'], ['message', 'sold_beyond_stock_help'], ['menu', 'sold_beyond_stock'],
    ];
    for (const language of ['en', 'bn', 'ar']) {
        const json = JSON.parse(await read(`resources/js/languages/${language}.json`));
        for (const [section, key] of keys) {
            assert.ok(typeof json[section][key] === 'string' && json[section][key] !== '', `${language}.json ${section}.${key}`);
        }
        assert.match(json.message.order_sold_beyond_stock, /[{]n[}]/, `${language}: the count goes in {n}`);
    }
});

// ------------------------------------------------------------ smoother page (re-review 2026-11-01)

/** A page whose orders requests stay open until the test settles them. */
async function openSlowPage() {
    const Page = await loadScript(pageFile);
    const pending = [];
    const store = {
        getters: { 'outlet/lists': [] },
        dispatch(action, payload) {
            if (action === 'stock/soldBeyondStockOrders') {
                return new Promise(resolve => pending.push({ item: payload.item_id, answer: data => resolve({ data: { data } }) }));
            }
            return Promise.resolve({ data: { data: action === 'stock/soldBeyondStock' ? items : [] } });
        },
    };
    const ctx = { ...Page.data.call({ $t: key => key }), ...Page.methods, $t: key => key, $store: store };
    return { page: ctx, pending };
}

test('an opened row says it is loading until its orders arrive', async () => {
    const { page, pending } = await openSlowPage();
    const opening = page.toggle(items[0]);
    assert.equal(page.ordersLoading, true);

    pending[0].answer(orders);
    await opening;
    assert.equal(page.ordersLoading, false);
    assert.equal(page.orders.length, 2);
});

test('a slow answer for a row that was replaced meanwhile is ignored', async () => {
    const { page, pending } = await openSlowPage();
    const other = { ...items[0], item_id: 2, product_name: 'Shampoo' };

    const first = page.toggle(items[0]);
    const second = page.toggle(other);
    pending[1].answer([orders[1]]);
    await second;
    pending[0].answer(orders);
    await first;

    assert.equal(page.open, page.key(other));
    assert.deepEqual(plain(page.orders).map(order => order.order_id), [5], 'the open row keeps its own orders');
    assert.equal(page.ordersLoading, false);
});

test('a product whose stock is not counted is tagged', async () => {
    const { descriptor } = parse(await read(pageFile));
    assert.match(descriptor.template.content, /v-if="!item\.counted"/);
    assert.match(descriptor.template.content, /\$t\('label\.stock_not_counted'\)/);
});

test('the re-review labels exist in all three languages', async () => {
    const keys = [
        ['label', 'available_to_order'], ['label', 'stock_not_counted'],
        ['message', 'only_n_in_stock'], ['message', 'n_in_cart'], ['message', 'no_stock_can_sell'],
    ];
    for (const language of ['en', 'bn', 'ar']) {
        const json = JSON.parse(await read(`resources/js/languages/${language}.json`));
        for (const [section, key] of keys) {
            assert.ok(typeof json[section][key] === 'string' && json[section][key] !== '', `${language}.json ${section}.${key}`);
        }
        assert.match(json.message.only_n_in_stock, /[{]n[}]/, `${language}: only_n_in_stock`);
        assert.match(json.message.n_in_cart, /[{]n[}]/, `${language}: n_in_cart`);
    }
    const en = JSON.parse(await read('resources/js/languages/en.json'));
    assert.equal(en.message.order_sold_beyond_stock, 'Units sold beyond stock: {n}', 'reads right for 1 unit too');
});
