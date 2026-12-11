import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import { posRounding } from '../../resources/js/services/posRounding.js';

// A till bill is always a whole taka, rounded UP (2026-11-19): 55.50 is
// billed 56 with an "Adjustment" of 0.50 on the till and every receipt. The
// server applies the same rule (app/Support/PosRounding.php).

const read = (path) => fs.readFile(new URL(`../../${path}`, import.meta.url), 'utf8');

test('the bill rounds up to a whole taka', () => {
    assert.deepEqual(posRounding(55.5), { total: 56, rounding: 0.5 });
    assert.deepEqual(posRounding(55.03), { total: 56, rounding: 0.97 });
    assert.deepEqual(posRounding(55.99), { total: 56, rounding: 0.01 });
    assert.deepEqual(posRounding(55), { total: 55, rounding: 0 });
    assert.deepEqual(posRounding(0.1 + 0.2 + 54.7), { total: 55, rounding: 0 });
    assert.deepEqual(posRounding(0), { total: 0, rounding: 0 });
});

test('the till charges the rounded total and shows the adjustment', async () => {
    const pos = await read('resources/js/components/admin/pos/PosComponent.vue');
    assert.match(pos, /<PaymentComponent[^>]*:amount="payable\.total"/);
    assert.match(pos, /v-if="payable\.rounding > 0"/);
    assert.match(pos, /label\.rounding_adjustment/);
    // The exact total is what is sent: the server does the rounding.
    assert.match(pos, /total: this\.total,/);
    assert.doesNotMatch(pos, /currencyFormat\(\(subtotal \+ totalTax\) - posDiscount/);
});

test('every till receipt prints the adjustment', async () => {
    for (const path of [
        'resources/js/components/admin/pos/ReceiptComponent.vue',
        'resources/js/components/admin/posOrders/PosOrderReceiptComponent.vue',
        'resources/js/components/admin/posOrders/PosOrderShowComponent.vue',
    ]) {
        const source = await read(path);
        assert.match(source, /v-if="order\.rounding > 0"/, path);
        assert.match(source, /order\.rounding_currency_price/, path);
    }
});

test('the label exists in English and Bangla', async () => {
    for (const lang of ['en', 'bn']) {
        const json = JSON.parse(await read(`resources/js/languages/${lang}.json`));
        assert.ok(json.label.rounding_adjustment, lang);
    }
});

// 2026-11-19, owner: "bill is round but calculation is wrong" - 1400, discount
// 8.10, adjustment +0.10, total 1392 is right, but the discount had no sign
// next to "+0.10" and read as added. The discount now carries a minus.
test('the discount is printed with a minus everywhere the adjustment has a plus', async () => {
    for (const path of [
        'resources/js/components/admin/pos/ReceiptComponent.vue',
        'resources/js/components/admin/posOrders/PosOrderReceiptComponent.vue',
        'resources/js/components/admin/posOrders/PosOrderShowComponent.vue',
    ]) {
        const source = await read(path);
        assert.match(source, /order\.discount > 0 \? '−' : ''\s*\}\}\{\{ order\.discount_currency_price/, path);
    }
    const pos = await read('resources/js/components/admin/pos/PosComponent.vue');
    assert.match(pos, /posDiscount > 0 \? '−' : ''/);
});
