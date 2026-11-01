import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import statusEnum from '../../resources/js/enums/modules/statusEnum.js';

// The admin Stock page (2026-10-31). "Sort by" asks the server for an order,
// which it applies before it cuts the page. The scan box empties once a scan
// finds the item, so the next scan starts clean, while the list stays on the
// scanned code until the next scan replaces it. A scan that finds nothing keeps
// its code, and Enter on an empty box shows the whole list again.

const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');
const stockFile = 'resources/js/components/admin/stock/StockListComponent.vue';
// Objects made inside the vm have their own prototypes; compare them as plain data.
const plain = value => JSON.parse(JSON.stringify(value));

async function loadScript(file) {
    const { descriptor } = parse(await read(file));
    const module = { exports: {} };
    vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs', loader: 'js' })).code, {
        module,
        exports: module.exports,
        require(path) {
            const name = path.split('/').pop().replace(/[.](js|vue)$/, '');
            if (name === 'statusEnum') return { __esModule: true, default: statusEnum };
            if (name === 'alertService') return { __esModule: true, default: { error() {}, success() {} } };
            if (name === 'appService') return { __esModule: true, default: {} };
            // Child components, lodash and the env config play no part here.
            return { render: () => null };
        },
    });
    return module.exports.default;
}

// The store as the page sees it: every list request is recorded with a copy
// of its params, and the list getter holds what the last answer committed.
// An Error as the answer fails the request. With manual: true each request
// waits until the test answers it.
function stockStore({ rowsFor = () => [], manual = false } = {}) {
    const store = {
        requests: [],
        pending: [],
        getters: { 'stock/lists': [], 'outlet/lists': [], 'stock/pagination': {}, 'stock/page': {}, 'stock/setup': {} },
        dispatch(action, payload) {
            if (action !== 'stock/lists') {
                return Promise.resolve({ data: { data: [] } });
            }
            const params = plain(payload);
            store.requests.push(params);
            const settle = rows => {
                if (rows instanceof Error) throw rows;
                store.getters['stock/lists'] = rows;
                return { data: { data: rows } };
            };
            if (!manual) {
                return Promise.resolve().then(() => settle(rowsFor(params)));
            }
            return new Promise((resolve, reject) => store.pending.push(rows => {
                try { resolve(settle(rows)); } catch (error) { reject(error); }
            }));
        },
    };
    return store;
}

// A component instance without Vue: data, methods and live computed getters.
function page(component, store) {
    const ctx = {
        ...component.data.call({ $t: key => key }),
        ...component.methods,
        $t: key => key,
        $store: store,
        $nextTick: fn => fn(),
        focused: 0,
    };
    ctx.$refs = { skuField: { focus: () => { ctx.focused += 1; } } };
    for (const [name, fn] of Object.entries(component.computed || {})) {
        Object.defineProperty(ctx, name, { get: () => fn.call(ctx), configurable: true });
    }
    return ctx;
}

const found = [{ product_id: 1, variation_id: 0, product_name: 'Aloe Gel', sku: '8801234567890', stock: 5, outlet_stocks: [] }];

test('Sort by asks the server for that order, from page one, keeping the filters', async () => {
    const store = stockStore();
    const stock = page(await loadScript(stockFile), store);
    // The choice shown when the page opens is the order the list loads in.
    assert.equal(stock.sortBy, 'newest');
    assert.deepEqual([stock.props.search.order_column, stock.props.search.order_type], ['id', 'desc']);

    stock.props.search.outlet_id = 7;
    for (const [choice, column, direction] of [
        ['stock_low', 'stock', 'asc'],
        ['stock_high', 'stock', 'desc'],
        ['name', 'name', 'asc'],
        ['newest', 'id', 'desc'],
    ]) {
        stock.props.search.page = 4;
        stock.sortBy = choice;
        await stock.sort();
        const sent = store.requests.at(-1);
        assert.deepEqual([sent.order_column, sent.order_type, sent.page, sent.outlet_id], [column, direction, 1, 7], choice);
    }
    assert.equal(store.requests.length, 4);
});

test('a scan that finds the item empties the box and keeps the list on the code', async () => {
    const store = stockStore({ rowsFor: params => (params.sku ? found : []) });
    const stock = page(await loadScript(stockFile), store);
    stock.props.search.page = 3;

    stock.scanText = '8801234567890';
    await stock.scan();

    const sent = store.requests.at(-1);
    assert.deepEqual([sent.sku, sent.page], ['8801234567890', 1]);
    assert.equal(stock.scanText, '', 'the box is ready for the next scan');
    assert.equal(stock.props.search.sku, '8801234567890', 'the list stays on the scanned code');
    assert.ok(stock.focused > 0, 'focus is back in the box');

    // The next scan replaces it: the list moves to the new code.
    stock.scanText = '8809738316139';
    await stock.scan();
    assert.equal(store.requests.at(-1).sku, '8809738316139');
    assert.equal(stock.props.search.sku, '8809738316139');
    assert.equal(stock.scanText, '');
});

test('a scan that finds nothing, or fails, keeps its code in the box', async () => {
    let answer = [];
    const store = stockStore({ rowsFor: () => answer });
    const stock = page(await loadScript(stockFile), store);

    stock.scanText = '123456';
    await stock.scan();
    assert.equal(stock.scanText, '123456', 'nothing found: the code stays to be read and corrected');
    assert.equal(stock.props.search.sku, '123456');

    // A found scan leaves rows on screen; a failed next request must not be
    // read as "found" because of them.
    answer = found;
    stock.scanText = '8801234567890';
    await stock.scan();
    assert.equal(stock.scanText, '');
    answer = new Error('Network Error');
    stock.scanText = '8809999999999';
    await stock.scan();
    assert.equal(stock.scanText, '8809999999999');
});

test('Enter on an empty box shows the whole list again', async () => {
    const store = stockStore({ rowsFor: params => (params.sku ? found : found.concat(found)) });
    const stock = page(await loadScript(stockFile), store);

    stock.scanText = '8801234567890';
    await stock.scan();
    assert.equal(stock.props.search.sku, '8801234567890');

    stock.props.search.page = 2;
    stock.scanText = '   ';
    await stock.scan();
    const sent = store.requests.at(-1);
    assert.deepEqual([sent.sku, sent.page], ['', 1], 'the filter is dropped, from page one');
    assert.equal(stock.props.search.sku, '');
    assert.equal(stock.scanText, '');
});

test('a next scan typed while one is loading is not wiped', async () => {
    const store = stockStore({ manual: true });
    const stock = page(await loadScript(stockFile), store);

    stock.scanText = '8801234567890';
    const first = stock.scan();
    stock.scanText = '88';
    store.pending[0](found);
    await first;

    assert.equal(stock.scanText, '88', 'the next scan keeps its digits');
    assert.equal(stock.props.search.sku, '8801234567890');
});

test('the page compiles and its new labels exist in every language', async () => {
    const { descriptor } = parse(await read(stockFile));
    const compiled = compileTemplate({ filename: stockFile, id: 'stock-list', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
    assert.deepEqual(compiled.errors, []);

    const keys = ['sort_by', 'sort_stock_newest', 'sort_stock_low', 'sort_stock_high', 'sort_stock_name'];
    for (const language of ['en', 'bn', 'ar']) {
        const labels = JSON.parse(await read(`resources/js/languages/${language}.json`)).label;
        for (const key of keys) {
            assert.ok(typeof labels[key] === 'string' && labels[key] !== '', `${language}.json label.${key}`);
        }
    }
});
