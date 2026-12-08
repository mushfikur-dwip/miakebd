import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import sourceEnum from '../../resources/js/enums/modules/sourceEnum.js';
import orderTypeEnum from '../../resources/js/enums/modules/orderTypeEnum.js';
import statusEnum from '../../resources/js/enums/modules/statusEnum.js';
import paymentTypeEnum from '../../resources/js/enums/modules/paymentTypeEnum.js';
import roleEnum from '../../resources/js/enums/modules/roleEnum.js';
import discountTypeEnum from '../../resources/js/enums/modules/discountTypeEnum.js';
import posPaymentMethodEnum from '../../resources/js/enums/modules/posPaymentMethodEnum.js';

// POS split payment (2026-10-31). A sale paid by several methods at once:
// the editor keeps the parts adding up to the total, asks each non-cash part
// for its reference, works the change out on the cash part only, and sends
// one part as that single method rather than as a split. The payment modal
// confirms only when the editor says the split is complete, and the till
// passes the parts on with the sale.

const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');

const enums = { sourceEnum, orderTypeEnum, statusEnum, paymentTypeEnum, roleEnum, discountTypeEnum, posPaymentMethodEnum };
const { CASH, CARD, MOBILE_BANKING, OTHER, SPLIT } = posPaymentMethodEnum;

const settings = { site_digit_after_decimal_point: 2, site_default_currency_symbol: '৳', site_currency_position: 10 };
const money = amount => '৳' + Number(amount).toFixed(2);
// Objects made inside the vm have their own prototypes; compare them as plain data.
const plain = value => JSON.parse(JSON.stringify(value));
const tick = () => new Promise(resolve => setImmediate(resolve));

async function loadScript(file, { elements = {}, modules = {} } = {}) {
    const { descriptor } = parse(await read(file));
    const module = { exports: {} };
    vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs', loader: 'js' })).code, {
        module,
        exports: module.exports,
        document: { getElementById: id => elements[id] || null },
        localStorage: { getItem: () => null, setItem() {}, removeItem() {} },
        require(path) {
            const name = path.split('/').pop().replace(/\.(js|vue)$/, '');
            if (modules[name]) return { __esModule: true, ...modules[name] };
            if (enums[name]) return { __esModule: true, default: enums[name] };
            if (name === 'vue') return Vue;
            if (name === 'axios') return { __esModule: true, default: {} };
            if (name === 'appService') return { __esModule: true, default: { currencyFormat: money, modalShow() {}, modalHide() {} } };
            if (name === 'alertService') return { __esModule: true, default: { error() {}, success() {} } };
            if (name === 'forEach') return { __esModule: true, default: (object, fn) => Object.values(object).forEach(fn) };
            // Child components render nothing.
            return { render: () => null };
        },
    });
    return module.exports.default;
}

// A component instance without Vue: data, methods and live computed getters.
function instance(component, overrides = {}) {
    const ctx = {
        ...component.data.call({ $t: key => key }),
        ...component.methods,
        $t: key => key,
        $nextTick: fn => fn(),
        $refs: {},
        $emit() {},
        ...overrides,
    };
    for (const [name, fn] of Object.entries(component.computed || {})) {
        Object.defineProperty(ctx, name, { get: () => fn.call(ctx), configurable: true });
    }
    return ctx;
}

const editorFile = 'resources/js/components/admin/pos/PosSplitEditorComponent.vue';
const paymentFile = 'resources/js/components/admin/pos/PaymentComponent.vue';
const posFile = 'resources/js/components/admin/pos/PosComponent.vue';

async function editor(amount, overrides = {}) {
    const Editor = await loadScript(editorFile);
    const emitted = [];
    const ed = instance(Editor, {
        $store: { getters: { 'frontendSetting/lists': settings } },
        $emit: (...args) => emitted.push(args),
        amount,
        withReceived: true,
        ...overrides,
    });
    return { ed, emitted };
}

test('the editor keeps the parts adding up to the total and knows what is still due', async () => {
    const { ed } = await editor(5589);
    assert.equal(ed.remaining, 5589);
    assert.equal(ed.valid, false, 'nothing typed');

    ed.setAmount(CARD, '3000');
    assert.equal(ed.remaining, 2589);
    assert.deepEqual(plain(ed.used), [CARD]);
    ed.fillRest(CASH);
    assert.equal(ed.rows[CASH].amount, '2589', 'Rest fills the row with what is left');
    assert.equal(ed.remaining, 0);
    assert.deepEqual(plain(ed.used), [CASH, CARD], 'till order: cash first');
    assert.equal(ed.valid, false, 'the card still needs its four digits');
    assert.equal(ed.noteErrors[CARD], true);
    ed.setNote(CARD, '12');
    assert.equal(ed.valid, false);
    ed.setNote(CARD, '1234');
    assert.equal(ed.valid, true);

    // The cash received follows the cash part until it is typed by hand.
    assert.equal(ed.received, '2589');
    assert.equal(ed.changeDue, 0);
    assert.deepEqual(plain(ed.payload()), {
        pos_payment_method: SPLIT,
        pos_payment_note: '',
        pos_payments: [{ method: CASH, amount: 2589, note: null }, { method: CARD, amount: 3000, note: '1234' }],
        pos_received_amount: '2589',
    });
    ed.setReceived('3000');
    assert.equal(ed.changeDue, 411);
    assert.equal(ed.payload().pos_received_amount, '3000');
    assert.deepEqual(plain(ed.quickAmounts.map(option => option.value)), [2589, 2600, 3000]);
    assert.equal(ed.quickAmounts[0].label, 'label.exact_amount ৳2589.00');
    ed.setReceived('2000');
    assert.equal(ed.shortBy, 589);
    assert.equal(ed.valid, false, 'short of the cash part');

    ed.setReceived('3000');
    ed.setAmount(CARD, '3000.01');
    assert.equal(ed.remaining, -0.01);
    assert.equal(ed.valid, false, 'over the total');
    ed.setAmount(CARD, '3000');
    assert.equal(ed.valid, true);
});

test('one part is not a split: it is sent as that method', async () => {
    const { ed } = await editor(5589);
    ed.setAmount(CASH, '5589');
    assert.equal(ed.valid, true);
    assert.deepEqual(plain(ed.payload()), { pos_payment_method: CASH, pos_payment_note: '', pos_payments: null, pos_received_amount: '5589' });

    ed.reset();
    ed.setAmount(MOBILE_BANKING, '5589');
    assert.equal(ed.valid, false, 'a TrxID is needed');
    ed.setNote(MOBILE_BANKING, 'TRX9');
    assert.equal(ed.valid, true);
    assert.deepEqual(plain(ed.payload()), { pos_payment_method: MOBILE_BANKING, pos_payment_note: 'TRX9', pos_payments: null, pos_received_amount: null });

    ed.reset();
    ed.setAmount(OTHER, '1000');
    ed.setAmount(CASH, '4589');
    assert.equal(ed.valid, false, 'other needs a note');
    ed.setNote(OTHER, 'Gift voucher');
    assert.equal(ed.valid, true);
    assert.deepEqual(plain(ed.payload().pos_payments), [{ method: CASH, amount: 4589, note: null }, { method: OTHER, amount: 1000, note: 'Gift voucher' }]);
});

test('the numpad types into the box tapped last', async () => {
    const { ed } = await editor(5589);
    ed.focusField(CARD, 'amount');
    ['3', '0', '0', '0'].forEach(key => ed.type(key));
    assert.equal(ed.rows[CARD].amount, '3000');
    ed.type('.');
    ed.type('.');
    assert.equal(ed.rows[CARD].amount, '3000.', 'one decimal point');
    ed.backspace();
    assert.equal(ed.rows[CARD].amount, '3000');

    ed.focusField(CARD, 'note');
    ['1', '2', '3', '4', '5'].forEach(key => ed.type(key));
    assert.equal(ed.rows[CARD].note, '1234', 'four digits at most');

    ed.fillRest(CASH);
    assert.equal(ed.received, '2589');
    ed.focusField(null, 'received');
    ed.clear();
    assert.equal(ed.received, '');
    ed.type('3');
    ed.type('0');
    ed.type('00');
    assert.equal(ed.received, '3000');
    assert.equal(ed.changeDue, 411);
    assert.equal(ed.valid, true);

    ed.reset();
    assert.equal(ed.allocated, 0);
    assert.equal(ed.received, '');
    assert.equal(ed.valid, false);
});

test('without the received box the editor only needs the parts', async () => {
    const { ed } = await editor(300, { withReceived: false });
    ed.setAmount(CARD, '100');
    ed.setNote(CARD, '4321');
    ed.setAmount(MOBILE_BANKING, '200');
    ed.setNote(MOBILE_BANKING, 'TRX9');
    assert.equal(ed.valid, true);
    assert.equal(ed.payload().pos_received_amount, null);
    assert.equal(ed.cashPortion, 0);
});

test('the payment modal confirms a split only when the editor says so and sends its payload', async () => {
    const PaymentComponent = await loadScript(paymentFile);
    const emitted = [];
    const typed = [];
    const pay = instance(PaymentComponent, {
        $store: { getters: { 'frontendSetting/lists': settings }, dispatch: () => Promise.resolve() },
        $emit: (...args) => emitted.push(args),
        $refs: { split: { type: key => typed.push(key), backspace: () => typed.push('back'), clear: () => typed.push('clear'), reset() {} } },
    });
    pay.amount = 5589;
    pay.split = true;
    pay.toggleSplit(true);
    assert.equal(pay.canConfirm, false, 'nothing from the editor yet');
    pay.confirm();
    assert.deepEqual(emitted, []);

    const payload = {
        pos_payment_method: SPLIT,
        pos_payment_note: '',
        pos_payments: [{ method: CASH, amount: 2589, note: null }, { method: CARD, amount: 3000, note: '1234' }],
        pos_received_amount: '3000',
    };
    pay.onSplitUpdate({ valid: false, used: [CASH], remaining: 3000, payload: null });
    assert.equal(pay.canConfirm, false);
    pay.onSplitUpdate({ valid: true, used: [CASH, CARD], remaining: 0, payload });
    assert.equal(pay.canConfirm, true);

    pay.solve('1', 'cashInput');
    pay.back('cashInput');
    pay.clear('cashInput');
    pay.splitKey('7');
    pay.splitKey('back');
    pay.splitKey('clear');
    assert.deepEqual(typed, ['1', 'back', 'clear', '7', 'back', 'clear'], 'the numpad types into the editor while split');

    pay.confirm();
    assert.equal(emitted.length, 1);
    assert.deepEqual(plain(emitted[0]), ['orderSubmit', payload]);
    assert.equal(pay.split, false, 'back to a single method for the next sale');
    assert.equal(pay.canConfirm, false);
});

test('the till sends the parts of a split along with the sale', async () => {
    const PosComponent = await loadScript(posFile);
    const dispatched = [];
    const pos = instance(PosComponent, {
        $store: {
            getters: {
                'outlet/lists': [], 'frontendSetting/lists': settings, 'posCart/lists': [],
                'posCart/subtotal': 5589, 'posCart/total': 5589, 'posCart/totalTax': 0, 'posCart/discount': 0,
            },
            dispatch: (action, payload) => {
                dispatched.push([action, payload]);
                return Promise.resolve({ data: { data: { id: 1 } } });
            },
            commit() {},
        },
    });
    pos.productList = () => {};
    pos.checkoutProps.form.customer_id = 3;
    pos.checkoutProps.form.outlet_id = 7;

    const payments = [{ method: CASH, amount: 2589, note: null }, { method: CARD, amount: 3000, note: '1234' }];
    pos.orderSubmit({ pos_payment_method: SPLIT, pos_payment_note: '', pos_payments: payments, pos_received_amount: '3000' });
    await tick();
    const saves = () => dispatched.filter(([action]) => action === 'posOrder/save').map(([, form]) => form);
    assert.equal(saves().length, 1);
    assert.equal(saves()[0].pos_payment_method, SPLIT);
    assert.deepEqual(plain(saves()[0].pos_payments), payments);
    assert.equal(saves()[0].pos_received_amount, '3000');
    assert.equal(saves()[0].pos_payment_note, '');

    pos.submitting = false;
    pos.orderSubmit({ pos_payment_method: CASH, pos_payment_note: '', pos_received_amount: '5589' });
    await tick();
    assert.equal(saves().length, 2);
    assert.equal(saves()[1].pos_payments, null, 'a single method has no parts');
});

test('the touched templates compile and the labels exist in every language', async () => {
    for (const file of [paymentFile, editorFile, posFile]) {
        const { descriptor } = parse(await read(file));
        const compiled = compileTemplate({ filename: file, id: 'pos-split', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
        assert.deepEqual(compiled.errors, [], file);
    }
    const payment = await read(paymentFile);
    assert.match(payment, /v-model="split"/);
    assert.match(payment, /<PosSplitEditorComponent/);
    assert.equal(posPaymentMethodEnum.SPLIT, 25);

    const keys = ['split', 'split_payment', 'split_help', 'remaining', 'rest_amount', 'adds_up', 'over_by', 'cash_received'];
    for (const language of ['en', 'bn', 'ar']) {
        const labels = JSON.parse(await read(`resources/js/languages/${language}.json`)).label;
        for (const key of keys) {
            assert.ok(typeof labels[key] === 'string' && labels[key] !== '', `${language}.json label.${key}`);
        }
    }
});

const actionFile = 'resources/js/components/admin/posOrders/PosSaleActionModalComponent.vue';

test('the change-method modal offers Split and sends the editor payload', async () => {
    const saves = [];
    const Modal = await loadScript(actionFile, {
        modules: {
            cashHttp: { save: (url, data) => { saves.push([url, data]); return Promise.resolve({ data: { data: {} } }); }, failure: () => '' },
            posSaleText: { tr: key => key },
        },
    });
    const order = { id: 9, pos_payment_method: CARD, pos_payment_note: '4321', total_amount_price: '300.00', order_serial_no: 'S1', branch_name: 'Main' };
    const modal = instance(Modal, { action: 'method', order });
    assert.deepEqual(plain(modal.methodOptions.map(option => option.value)), [CASH, MOBILE_BANKING, OTHER, SPLIT]);
    assert.equal(modal.splitAmount, 300);

    modal.pick(SPLIT);
    assert.equal(modal.noteLabel, '', 'the parts carry their own references');
    modal.form.reason = 'Part of it was bKash';
    modal.form.pin = '112233';
    modal.submit();
    assert.deepEqual(saves, [], 'nothing is sent until the parts add up');
    assert.equal(modal.message, 'split_incomplete');

    const payments = [{ method: CARD, amount: 100, note: '4321' }, { method: MOBILE_BANKING, amount: 200, note: 'TRX9' }];
    modal.onSplitUpdate({ valid: true, used: [CARD, MOBILE_BANKING], remaining: 0, payload: { pos_payment_method: SPLIT, pos_payment_note: '', pos_payments: payments, pos_received_amount: null } });
    modal.submit();
    assert.equal(saves.length, 1);
    assert.equal(saves[0][0], 'admin/pos-order/change-method/9');
    assert.deepEqual(plain(saves[0][1]), { pos_payment_method: SPLIT, pos_payment_note: null, pos_payments: payments, reason: 'Part of it was bKash', pin: '112233' });

    // One part typed in the editor is that single method, with its reference.
    modal.busy = false;
    modal.onSplitUpdate({ valid: true, used: [MOBILE_BANKING], remaining: 0, payload: { pos_payment_method: MOBILE_BANKING, pos_payment_note: 'TRX9', pos_payments: null, pos_received_amount: null } });
    modal.submit();
    assert.deepEqual(plain(saves[1][1]), { pos_payment_method: MOBILE_BANKING, pos_payment_note: 'TRX9', pos_payments: null, reason: 'Part of it was bKash', pin: '112233' });

    // A split sale can be re-cut: Split stays on offer, and so do the single methods.
    const split = instance(Modal, { action: 'method', order: { ...order, pos_payment_method: SPLIT } });
    assert.deepEqual(plain(split.methodOptions.map(option => option.value)), [CASH, CARD, MOBILE_BANKING, OTHER, SPLIT]);
    await tick();
});

test('receipts, the order page, the change-method modal and the report lists show the parts of a split', async () => {
    const files = {
        'resources/js/components/admin/pos/ReceiptComponent.vue': /pos_payments/,
        'resources/js/components/admin/posOrders/PosOrderReceiptComponent.vue': /pos_payments/,
        'resources/js/components/admin/posOrders/PosOrderShowComponent.vue': /pos_payments/,
        [actionFile]: /<PosSplitEditorComponent/,
        'resources/js/components/admin/salesReport/SalesReportListComponent.vue': /pos_payment_note/,
        'resources/js/components/admin/storeSalesReport/StoreSalesReportListComponent.vue': /pos_payment_note/,
    };
    for (const [file, pattern] of Object.entries(files)) {
        const source = await read(file);
        assert.match(source, pattern, file);
        const { descriptor } = parse(source);
        const compiled = compileTemplate({ filename: file, id: 'pos-split-views', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
        assert.deepEqual(compiled.errors, [], file);
    }
    const text = await read('resources/js/components/admin/posOrders/posSaleText.js');
    assert.equal((text.match(/split_incomplete/g) || []).length, 2, 'the wording exists in English and Bangla');
});
