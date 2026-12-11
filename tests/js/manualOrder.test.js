import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import {
    addItem, applyQuote, blocks, lineKey, orderTotal, payload, removeLine, requestLines, round2, setQuantity,
    shortfall, staffDiscount, subtotalOf, toQuantity,
} from '../../resources/js/services/manualOrderRules.js';
import sourceEnum from '../../resources/js/enums/modules/sourceEnum.js';

// Online Orders -> Add Order (2026-11-10): staff type in an order taken on
// Facebook, Messenger, WhatsApp... The server prices it and takes the stock;
// the form keeps the lines and shows the figures the server will charge.

const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');

const toner = (over = {}) => ({
    product_id: 1, variation_id: null, name: 'Rose Toner', variation_names: '', sku: 'TONER1', image: '/t.png',
    price: 135, old_price: 150, stock: 3, counted: true, stock_limited: true, ...over,
});
const wash = (over = {}) => toner({ product_id: 2, variation_id: 7, name: 'Body Wash', variation_names: '500ml', sku: 'WASH500', price: 520, old_price: 520, stock: 0, ...over });

// --- the rules --------------------------------------------------------------

test('the same item picked twice is one line of two; a variation is its own line', () => {
    let lines = addItem([], toner());
    lines = addItem(lines, wash());
    lines = addItem(lines, toner());

    assert.deepEqual(lines.map(line => [line.key, line.quantity]), [['1-0', 2], ['2-7', 1]]);
    assert.equal(lineKey(wash()), '2-7');
    assert.equal(lines[0].price, 135);
    assert.equal(lines[1].variation_names, '500ml');
});

test('a quantity is always a whole number from 1 up', () => {
    for (const [typed, kept] of [[0, 1], ['abc', 1], [-4, 1], ['', 1], [2.9, 2], ['7', 7], [99999, 10000]]) {
        assert.equal(toQuantity(typed), kept, String(typed));
    }

    const lines = setQuantity(addItem([], toner()), 0, '5');
    assert.equal(lines[0].quantity, 5);
    assert.deepEqual(removeLine(lines, 0), []);
});

test('a line asking for more than the branch holds is short; an uncounted one never is', () => {
    const lines = setQuantity(addItem([], toner()), 0, 5);

    assert.equal(shortfall(lines[0]), 2);
    assert.equal(blocks(lines[0]), true, 'refused by the server while the switch is on');
    assert.equal(blocks({ ...lines[0], stock_limited: false }), false, 'switch off: sold beyond stock instead');
    assert.equal(shortfall({ ...lines[0], counted: false }), 0);
    assert.equal(shortfall({ ...lines[0], stock: -2 }), 5, 'a shelf already below zero holds nothing');
    assert.equal(shortfall(setQuantity(lines, 0, 3)[0]), 0);
});

test('the quote refreshes prices and the branch stock of the lines it was asked for', () => {
    const lines = addItem(addItem([], toner()), wash());
    const quoted = applyQuote(lines, [
        { product_id: 1, variation_id: null, price: 140, stock: 9, counted: true, stock_limited: false },
    ]);

    assert.deepEqual([quoted[0].price, quoted[0].stock, quoted[0].stock_limited], [140, 9, false]);
    assert.equal(quoted[1], lines[1], 'a line the quote did not cover is left as it was');
});

test('the quote brings a campaign price with its name and the price before any offer', () => {
    const lines = addItem([], toner());
    const [campaign] = applyQuote(lines, [
        { product_id: 1, variation_id: null, price: 120, old_price: 150, campaign: 'Winter Sale', stock: 3, counted: true, stock_limited: true },
    ]);
    assert.deepEqual([campaign.price, campaign.old_price, campaign.campaign], [120, 150, 'Winter Sale']);

    const [plain] = applyQuote([campaign], [
        { product_id: 1, variation_id: null, price: 150, old_price: 150, campaign: null, stock: 3, counted: true, stock_limited: true },
    ]);
    assert.equal(plain.campaign, null, 'a campaign that ended is dropped from the line');
});

test('a % discount is a share of the items subtotal, in taka to two places', () => {
    assert.equal(staffDiscount(1595, 'percent', '10'), 159.5);
    assert.equal(staffDiscount(1595, 'percent', '7.5'), 119.63);
    assert.equal(staffDiscount(1595, 'percent', ''), 0);
    assert.equal(staffDiscount(1595, 'fixed', '127'), 127);
    assert.equal(staffDiscount(1595, 'fixed', ''), 0);
    assert.equal(staffDiscount(1595, 'fixed', '-5'), 0, 'never a negative discount');
});

test('the total is the server formula, to two places', () => {
    const lines = setQuantity(addItem(addItem([], toner()), wash()), 0, 2);

    assert.equal(subtotalOf(lines), 790);
    assert.equal(orderTotal({ subtotal: 790, tax: 0, discount: 50, shipping: 60 }), 800);
    assert.equal(orderTotal({ subtotal: 0.1, tax: 0.2, discount: 0, shipping: 0 }), 0.3);
    assert.equal(orderTotal({ subtotal: 1595, tax: 0, discount: 79.75, coupon: 159.5, shipping: 95 }), 1450.75, 'a coupon comes off too');
    assert.equal(round2('12.345'), 12.35);
    assert.equal(round2('x'), 0);
});

test('the order body carries what and how many, never a price', () => {
    const lines = setQuantity(addItem(addItem([], toner()), wash()), 1, 3);
    const body = payload({
        source: sourceEnum.MESSENGER, outlet_id: 4, order_type: 5, phone: '1712345678', full_name: '  Rima ',
        state: 'Rangpur', thana: 'Rangpur Sadar', address: ' House 12 ', discount: '20', shipping_charge: '60', paid: 0, note: ' Gift wrap ',
    }, lines, 1715);

    assert.deepEqual(body, {
        source: 25, outlet_id: 4, order_type: 5, phone: '1712345678', full_name: 'Rima', state: 'Rangpur',
        thana: 'Rangpur Sadar', address: 'House 12',
        lines: [{ product_id: 1, variation_id: null, quantity: 1 }, { product_id: 2, variation_id: 7, quantity: 3 }],
        discount: 20, coupon_id: 0, shipping_charge: 60, paid: false, note: 'Gift wrap', total: 1715,
    });
    assert.deepEqual(requestLines([]), []);

    const withCoupon = payload({ discount: '10', shipping_charge: 0 }, lines, 900, { discount: 159.5, couponId: 3 });
    assert.equal(withCoupon.discount, 159.5, 'the taka figure of a % discount is sent');
    assert.equal(withCoupon.coupon_id, 3);
});

test('the channels have the server values', () => {
    assert.deepEqual(
        [sourceEnum.FACEBOOK, sourceEnum.MESSENGER, sourceEnum.WHATSAPP, sourceEnum.INSTAGRAM, sourceEnum.PHONE, sourceEnum.OTHER],
        [20, 25, 30, 35, 40, 45],
    );
});

// --- the screens ------------------------------------------------------------

const SCREENS = [
    'resources/js/components/admin/onlineOrders/OnlineOrderCreateComponent.vue',
    'resources/js/components/admin/onlineOrders/ManualOrderItemSearchComponent.vue',
    'resources/js/components/admin/onlineOrders/OnlineOrderListComponent.vue',
    'resources/js/components/admin/onlineOrders/OnlineOrderShowComponent.vue',
];

test('the Add Order page and the order screens compile', async () => {
    for (const file of SCREENS) {
        const { descriptor } = parse(await read(file));
        const compiled = compileTemplate({ filename: file, id: 'manual-order', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
        assert.deepEqual(compiled.errors, [], file);
    }
});

test('every icon they name has a glyph', async () => {
    const iconly = await read('public/themes/default/fonts/iconly/iconly.min.css');
    const awesome = await read('public/themes/default/fonts/fontawesome/fontawesome.css');
    const families = new Set(['fa-solid', 'fa-regular', 'fa-brands', 'fa', 'fas', 'far', 'fab', 'fa-spin']);

    for (const file of SCREENS) {
        const source = await read(file);
        for (const cls of new Set(source.match(/\blab-[a-z0-9-]+/g) || [])) {
            if (/^lab-font-/.test(cls)) continue;
            assert.ok(iconly.includes('.' + cls + ':'), `${file}: ${cls} has no Iconly glyph`);
        }
        for (const cls of new Set(source.match(/\bfa-[a-z0-9-]+/g) || [])) {
            if (families.has(cls)) continue;
            assert.ok(awesome.includes('.' + cls + ':') || awesome.includes('.' + cls + ','), `${file}: ${cls} has no Font Awesome glyph`);
        }
    }
    assert.ok(awesome.includes('.fa-spin{') || awesome.includes('.fa-spin,'), 'the spinner animates');
});

test('every manual_order label the screens use exists in every language', async () => {
    const used = new Set();
    for (const file of SCREENS) {
        for (const match of (await read(file)).matchAll(/manual_order\.([a-z_]+)/g)) {
            used.add(match[1]);
        }
    }
    assert.ok(used.size > 40);
    for (const language of ['en', 'bn', 'ar']) {
        const section = JSON.parse(await read(`resources/js/languages/${language}.json`)).manual_order;
        for (const key of used) {
            assert.ok(typeof section[key] === 'string' && section[key] !== '', `${language}.json manual_order.${key}`);
            // vue-i18n treats these as syntax; a stray one breaks the message.
            assert.doesNotMatch(section[key], /[@|$]/, `${language}.json manual_order.${key}`);
        }
    }
});

test('the list offers Add Order and filters by channel', async () => {
    const list = await read('resources/js/components/admin/onlineOrders/OnlineOrderListComponent.vue');
    assert.match(list, /:to="\{ name: 'admin\.order\.create' \}"/);
    assert.match(list, /v-model="props\.search\.source"/);
    assert.match(list, /this\.props\.search\.source = null;/, 'Clear forgets the channel too');

    const routes = await read('resources/js/router/modules/onlineOrderRoutes.js');
    assert.match(routes, /path: "create",[\s\S]*name: "admin\.order\.create"[\s\S]*permissionUrl: "online-orders"/);
});
