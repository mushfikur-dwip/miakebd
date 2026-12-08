import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import { stockLine } from '../../resources/js/services/storefrontStockLine.js';

// Sold beyond stock (re-review 2026-11-01): the product page's line under the
// quantity box. stock is the cart's cap - while the "stock cannot be zero"
// switch is off it is the site's non-purchase quantity, not what the shop
// holds - so the page prints shelf_stock, the real count, when it has one.

test('a product that cannot be bought reads Stock out', () => {
    assert.deepEqual(stockLine(0, 0), { kind: 'out' });
    assert.deepEqual(stockLine(0, null), { kind: 'out' });
    assert.deepEqual(stockLine(-2, 0), { kind: 'out' });
});

test('a counted product prints its shelf, not the cap', () => {
    assert.deepEqual(stockLine(3, 3), { kind: 'count', count: 3 }, 'switch on: the same figure');
    assert.deepEqual(stockLine(100, 3), { kind: 'count', count: 3 }, 'switch off: the cap is not the shelf');
});

test('an empty shelf that still sells reads Available to order', () => {
    assert.deepEqual(stockLine(100, 0), { kind: 'order' });
});

test('an uncounted product, or an older response, prints the figure it always did', () => {
    assert.deepEqual(stockLine(100, null), { kind: 'count', count: 100 });
    assert.deepEqual(stockLine(5, undefined), { kind: 'count', count: 5 });
});

test('the product page uses it for both the product and a chosen variation', async () => {
    const page = await fs.readFile(new URL('../../resources/js/components/frontend/product/ProductDetailsComponent.vue', import.meta.url), 'utf8');
    assert.match(page, /shelfStock: res\.data\.data\.shelf_stock/);
    assert.match(page, /this\.temp\.shelfStock = variation\.shelf_stock/);
    assert.match(page, /\$t\('label\.available_to_order'\)/);
});
