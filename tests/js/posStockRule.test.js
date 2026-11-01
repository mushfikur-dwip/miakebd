import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse } from '@vue/compiler-sfc';
import { createRequire } from 'node:module';
import * as rules from '../../resources/js/services/posStockRule.js';

const { exceedsStock, roomLeft, refusalText, tileBadge } = rules;

// Sold beyond stock (2026-10-31): while the "stock cannot be zero" switch is
// on, the till stops a counted product (the server sends stock_limited) at
// what the branch holds - when it goes into the cart and when its line is
// raised. Switch off, or an uncounted product: no limit, as before.

const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');

// The store module as the app bundles it; node cannot resolve its
// extensionless "lodash/forEach" import as ESM, so it is loaded the way the
// component tests load scripts.
const requireCjs = createRequire(import.meta.url);
const source = await read('resources/js/store/modules/posCart.js');
const cartModule = { exports: {} };
vm.runInNewContext((await transform(source, { format: 'cjs', loader: 'js' })).code, {
    module: cartModule,
    exports: cartModule.exports,
    require(path) {
        if (path === 'lodash/forEach') return requireCjs('lodash/forEach');
        if (path.endsWith('/posStockRule')) return rules;
        throw new Error('unexpected import in posCart.js: ' + path);
    },
});
const { posCart } = cartModule.exports;

/** A fresh cart with the real actions and mutations. */
function cart() {
    const state = JSON.parse(JSON.stringify(posCart.state));
    const context = { state, commit: (name, payload) => posCart.mutations[name](state, payload) };
    return {
        state,
        add: payload => posCart.actions.lists(context, payload),
        quantity: payload => posCart.actions.quantity(context, payload),
    };
}

const soap = (over = {}) => ({
    name: 'Soap', product_id: 1, variation_id: null, sku: 'S1', image: '', variation_names: '', price: 150,
    old_price: 150, total_price: 150, quantity: 1, discount: 0, taxes: [], stock: 2, stock_limited: true, ...over,
});

test('exceedsStock only limits lines the server marked as limited', () => {
    assert.equal(exceedsStock({ stock: 2, stock_limited: true }, 3), true);
    assert.equal(exceedsStock({ stock: 2, stock_limited: true }, 2), false);
    assert.equal(exceedsStock({ stock: 0, stock_limited: true }, 1), true);
    assert.equal(exceedsStock({ stock: 0, stock_limited: false }, 5), false);
    assert.equal(exceedsStock({ stock: 0 }, 1), false, 'no flag: an older line, never limited');
});

test('a limited product cannot go into the cart beyond its stock', async () => {
    const limited = cart();
    await limited.add(soap({ quantity: 2 }));
    await assert.rejects(limited.add(soap({ quantity: 1 })), { message: 'stockOut', name: 'Soap' });
    assert.equal(limited.state.lists[0].quantity, 2, 'the line keeps what it had');

    const free = cart();
    await free.add(soap({ quantity: 5, stock: 0, stock_limited: false }));
    assert.equal(free.state.lists[0].quantity, 5, 'switch off or uncounted: sold past stock');
});

test('the cart refuses raising a limited line above its stock', async () => {
    const limited = cart();
    await limited.add(soap({ quantity: 2 }));

    await assert.rejects(limited.quantity({ id: 0, status: 'increment' }), { message: 'stockOut', name: 'Soap' });
    await assert.rejects(limited.quantity({ id: 0, status: 3 }), { message: 'stockOut' });
    assert.equal(limited.state.lists[0].quantity, 2);

    await limited.quantity({ id: 0, status: 1 });
    assert.equal(limited.state.lists[0].quantity, 1, 'lowering is always allowed');
});

async function loadScript(file, alerts, globals = {}) {
    const { descriptor } = parse(await read(file));
    const module = { exports: {} };
    vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs', loader: 'js' })).code, {
        ...globals,
        module,
        exports: module.exports,
        require(path) {
            const name = path.split('/').pop().replace(/[.](js|vue)$/, '');
            if (name === 'alertService') return { __esModule: true, default: { error: message => alerts.push(message), success() {} } };
            if (name === 'targetService') return { __esModule: true, default: { hideTarget() {}, showTarget() {} } };
            if (name === 'posStockRule') return rules;
            return { render: () => null };
        },
    });
    return module.exports.default;
}

test('tapping a stock-out tile does not open it and says Stock Out', async () => {
    const alerts = [];
    const Tiles = await loadScript('resources/js/components/admin/pos/ProductListComponent.vue', alerts, { setTimeout, clearTimeout });
    const tiles = { ...Tiles.data.call({ $t: key => key }), ...Tiles.methods, $t: key => key };

    tiles.handleProductModal({ id: 7, name: 'Mask', stock_out: true });
    assert.equal(tiles.productId, '', 'the product popup stays closed');
    assert.deepEqual(alerts, ['Mask: label.stock_out']);

    tiles.handleProductModal({ id: 8, name: 'Toner', stock_out: false });
    assert.equal(tiles.productId, 8);
});

// ------------------------------------------------------------ smooth refusals (re-review 2026-11-01)

/** $t as the components call it: key, then the values it was given. */
const t = (key, values) => key + (values ? JSON.stringify(values) : '');

test('roomLeft is what the branch still has after the cart, unlimited when not limited', () => {
    assert.equal(roomLeft({ stock: 3, stock_limited: true }, 0), 3);
    assert.equal(roomLeft({ stock: 3, stock_limited: true }, 2), 1);
    assert.equal(roomLeft({ stock: 3, stock_limited: true }, 5), 0, 'never below 0');
    assert.equal(roomLeft({ stock: 0, stock_limited: false }, 9), Infinity);
});

test('a refusal says how many are left, or Stock Out when none are', () => {
    assert.equal(refusalText(t, { name: 'Soap', stock: 3 }), 'Soap: message.only_n_in_stock{"n":3}');
    assert.equal(refusalText(t, { name: 'Soap', stock: 0 }), 'Soap: label.stock_out');
    assert.equal(refusalText(t, { name: 'Soap', stock: -2 }), 'Soap: label.stock_out');
});

test('the cart refusal carries the branch count', async () => {
    const limited = cart();
    await limited.add(soap({ quantity: 2, stock: 3 }));
    await assert.rejects(limited.add(soap({ quantity: 2, stock: 3 })), { message: 'stockOut', name: 'Soap', stock: 3 });
    await assert.rejects(limited.quantity({ id: 0, status: 4 }), { message: 'stockOut', name: 'Soap', stock: 3 });
});

test('a tile shows its count, a refused Stock Out, or a 0 that still sells', () => {
    assert.deepEqual(tileBadge({ stock: 4, stock_out: false }), { tone: 'count', count: 4 });
    assert.deepEqual(tileBadge({ stock: 0, stock_out: true }), { tone: 'out', count: 0 });
    assert.deepEqual(tileBadge({ stock: -3, stock_out: false }), { tone: 'zero', count: 0 }, 'switch off or uncounted: it sells');
});

test('a typed quantity past the count becomes the most the branch has', async () => {
    const alerts = [];
    const Pos = await loadScript('resources/js/components/admin/pos/PosComponent.vue', alerts);
    const dispatched = [];
    const self = { $t: t, $store: { dispatch: (name, payload) => { dispatched.push([name, payload]); return Promise.resolve(); } } };

    const typed = { value: '10' };
    Pos.methods.stockRefused.call(self, { message: 'stockOut', name: 'Soap', stock: 3 }, 0, typed, { quantity: 1 });
    assert.equal(Number(typed.value), 3);
    // Built inside the sandbox, so compared by value, not prototype.
    assert.equal(JSON.stringify(dispatched), JSON.stringify([['posCart/quantity', { id: 0, status: 3 }]]));
    assert.deepEqual(alerts, ['Soap: message.only_n_in_stock{"n":3}']);

    const pressed = { message: 'stockOut', name: 'Soap', stock: 3 };
    Pos.methods.stockRefused.call(self, pressed);
    assert.equal(dispatched.length, 1, 'the + button only says why');
    assert.equal(alerts.length, 2);
});

test('closing a popup and quickly tapping a product keeps the new popup open', async () => {
    const timers = [];
    const Tiles = await loadScript('resources/js/components/admin/pos/ProductListComponent.vue', [], {
        setTimeout: fn => timers.push(fn),
        clearTimeout: id => { if (id) timers[id - 1] = null; },
    });
    const tiles = { ...Tiles.data.call({ $t: key => key }), ...Tiles.methods, $t: key => key };
    const fire = () => timers.splice(0).forEach(fn => fn && fn());

    tiles.handleProductModal({ id: 7, name: 'Mask', stock_out: false });
    tiles.reset();
    tiles.handleProductModal({ id: 8, name: 'Toner', stock_out: false });
    fire();
    assert.equal(tiles.productId, 8, 'another product: its popup stays');

    const opened = tiles.openCount;
    tiles.reset();
    tiles.handleProductModal({ id: 8, name: 'Toner', stock_out: false });
    fire();
    assert.equal(tiles.productId, 8, 'the same product again: it stays');
    assert.ok(tiles.openCount > opened, 'and opens afresh');

    tiles.reset();
    fire();
    assert.equal(tiles.productId, '', 'a plain close still clears it');
});
