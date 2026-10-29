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

// Branch-scoped POS (2026-10-30). The branch list the API answers with is
// already limited to what the signed-in employee may work in; the till then
// has to pick the one branch by itself and lock the picker, offer only that
// branch's people as "Sale By", and keep the day's figures fresh after a sale.
// The payment modal's cash box: change due, quick amounts, Enter to confirm.

const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');

const enums = { sourceEnum, orderTypeEnum, statusEnum, paymentTypeEnum, roleEnum, discountTypeEnum, posPaymentMethodEnum };

const settings = { site_digit_after_decimal_point: 2, site_default_currency_symbol: '৳', site_currency_position: 10 };
const money = amount => '৳' + Number(amount).toFixed(2);
// Objects made inside the vm have their own prototypes; compare them as plain data.
const plain = value => JSON.parse(JSON.stringify(value));

async function loadScript(file, { axios = {}, elements = {} } = {}) {
    const { descriptor } = parse(await read(file));
    const module = { exports: {} };
    vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs', loader: 'js' })).code, {
        module,
        exports: module.exports,
        document: { getElementById: id => elements[id] || null },
        localStorage: { getItem: () => null, setItem() {}, removeItem() {} },
        require(path) {
            const name = path.split('/').pop().replace(/\.(js|vue)$/, '');
            if (enums[name]) return { __esModule: true, default: enums[name] };
            if (name === 'vue') return Vue;
            if (name === 'axios') return { __esModule: true, default: axios };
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

const posFile = 'resources/js/components/admin/pos/PosComponent.vue';
const paymentFile = 'resources/js/components/admin/pos/PaymentComponent.vue';

function till(PosComponent, outlets, axios) {
    const store = {
        getters: { 'outlet/lists': outlets, 'frontendSetting/lists': settings, 'posCart/lists': [] },
        dispatch: () => Promise.resolve({ data: { data: [] } }),
        commit() {},
    };
    const calls = [];
    const pos = instance(PosComponent, { $store: store });
    pos.productList = () => calls.push('products');
    if (!axios) {
        pos.loadSummary = () => calls.push('summary');
    }
    return { pos, calls, store };
}

test('one branch is selected at once and the picker locks; several preselect the first', async () => {
    const PosComponent = await loadScript(posFile);

    const one = till(PosComponent, [{ id: 7, name: 'RAMC' }]);
    one.pos.applyOutlets(one.store.getters['outlet/lists']);
    assert.equal(one.pos.checkoutProps.form.outlet_id, 7);
    assert.equal(one.pos.branchLocked, true, 'nothing to choose: locked');
    assert.equal(one.pos.lockedBranchName, 'RAMC');
    assert.deepEqual(one.calls, ['products', 'summary'], 'the grid and the day are loaded for the branch, no reload needed');

    const two = till(PosComponent, [{ id: 7, name: 'RAMC' }, { id: 9, name: 'Prime' }]);
    two.pos.applyOutlets(two.store.getters['outlet/lists']);
    assert.equal(two.pos.checkoutProps.form.outlet_id, 7, 'the first branch is preselected, as before');
    assert.equal(two.pos.branchLocked, false, 'two branches: the picker stays');

    // A branch chosen earlier that the list no longer offers is dropped.
    two.pos.checkoutProps.form.outlet_id = 99;
    two.pos.applyOutlets(two.store.getters['outlet/lists']);
    assert.equal(two.pos.checkoutProps.form.outlet_id, 7);

    // A branch still offered is kept: switching the day does not switch the till.
    two.pos.checkoutProps.form.outlet_id = 9;
    two.calls.length = 0;
    two.pos.applyOutlets(two.store.getters['outlet/lists']);
    assert.equal(two.pos.checkoutProps.form.outlet_id, 9);
    assert.deepEqual(two.calls, ['products']);
});

test('Sale By offers the branch\'s people and drops one who does not work there', async () => {
    const PosComponent = await loadScript(posFile);
    const { pos } = till(PosComponent, [{ id: 7, name: 'RAMC' }, { id: 9, name: 'Prime' }]);
    pos.employees = [
        { id: 1, name: 'RAMC Rina', outlet_ids: [7] },
        { id: 2, name: 'Prime Salma', outlet_ids: [9] },
        { id: 3, name: 'Floating Fahim', outlet_ids: [] },
    ];

    pos.checkoutProps.form.outlet_id = 7;
    assert.deepEqual(plain(pos.branchEmployees.map(employee => employee.id)), [1, 3]);

    pos.checkoutProps.form.outlet_id = null;
    assert.equal(pos.branchEmployees.length, 3, 'no branch yet: everyone');

    pos.checkoutProps.form.sales_by_id = 2;
    pos.setOutlet(7);
    assert.equal(pos.checkoutProps.form.sales_by_id, null, 'Salma does not work at RAMC');

    pos.checkoutProps.form.sales_by_id = 3;
    pos.setOutlet(9);
    assert.equal(pos.checkoutProps.form.sales_by_id, 3, 'Fahim works everywhere');
});

test('the day\'s figures refresh in place and a late older answer is ignored', async () => {
    const pending = [];
    const axios = { get: (url, config) => new Promise((resolve, reject) => pending.push({ url, config, resolve, reject })) };
    const PosComponent = await loadScript(posFile, { axios });
    const { pos } = till(PosComponent, [{ id: 7, name: 'RAMC' }], axios);
    pos.checkoutProps.form.outlet_id = 7;

    pos.loadSummary();
    assert.equal(pos.summaryLoading, true);
    assert.equal(pending[0].url, 'admin/pos/summary');
    assert.deepEqual(plain(pending[0].config.params), { outlet_id: 7 });

    pending[0].resolve({ data: { data: { count: 3, total: 450, can_see_totals: true, methods: { cash: 450, card: 0, mfs: 0, other: 0 } } } });
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(pos.summary.count, 3);
    assert.equal(pos.summaryLoading, false);

    // After a sale: the old figures stay on screen while the new ones load.
    pos.loadSummary();
    assert.equal(pos.summary.count, 3, 'not blanked');
    assert.equal(pos.summaryLoading, true);
    // A second refresh overtakes the first; the first answer must not win.
    pos.loadSummary();
    pending[2].resolve({ data: { data: { count: 5, total: 750, can_see_totals: true, methods: { cash: 750, card: 0, mfs: 0, other: 0 } } } });
    await new Promise(resolve => setImmediate(resolve));
    pending[1].resolve({ data: { data: { count: 4, total: 600, can_see_totals: true, methods: { cash: 600, card: 0, mfs: 0, other: 0 } } } });
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(pos.summary.count, 5);
    assert.equal(pos.summaryLoading, false);

    // No branch: nothing to show, nothing asked.
    pos.checkoutProps.form.outlet_id = null;
    pos.loadSummary();
    assert.equal(pos.summary, null);
    assert.equal(pending.length, 3);
});

test('the cash box shows the change due, refuses a short payment and offers the likely notes', async () => {
    const cashInput = { value: '', focus() { this.focused = true; }, select() {} };
    const PaymentComponent = await loadScript(paymentFile, { elements: { cashInput } });
    const emitted = [];
    const pay = instance(PaymentComponent, {
        $store: { getters: { 'frontendSetting/lists': settings }, dispatch: () => Promise.resolve() },
        $emit: (...args) => emitted.push(args),
        $refs: { pos_received_amount: cashInput },
    });
    pay.amount = 150;

    pay.pos_received_amount = '200';
    assert.equal(pay.changeDue, 50);
    assert.equal(pay.shortBy, 0);
    assert.equal(pay.canConfirm, true);

    pay.pos_received_amount = '100';
    assert.equal(pay.shortBy, 50);
    assert.equal(pay.canConfirm, false, 'short of the total');
    pay.confirm();
    assert.deepEqual(emitted, [], 'a short payment is not sent');

    pay.pos_received_amount = '';
    assert.equal(pay.canConfirm, false, 'nothing typed');
    assert.deepEqual(plain(pay.quickAmounts.map(option => option.value)), [150, 200, 500, 1000]);
    assert.equal(pay.quickAmounts[0].label, 'label.exact_amount ৳150.00');

    pay.setReceived(200);
    assert.equal(pay.pos_received_amount, '200');
    assert.equal(cashInput.value, '200', 'the numpad input follows');
    assert.equal(cashInput.focused, true);

    pay.confirm();
    assert.equal(emitted.length, 1);
    assert.deepEqual(plain(emitted[0]), ['orderSubmit', { pos_payment_note: '', pos_payment_method: posPaymentMethodEnum.CASH, pos_received_amount: '200' }]);
    assert.equal(pay.pos_received_amount, null, 'reset for the next sale');

    // Card: its last four digits. Transfer: a reference.
    pay.pos_payment_method = posPaymentMethodEnum.CARD;
    pay.pos_payment_note = '12';
    assert.equal(pay.canConfirm, false);
    pay.pos_payment_note = '1234';
    assert.equal(pay.canConfirm, true);
    pay.pos_payment_method = posPaymentMethodEnum.MOBILE_BANKING;
    pay.pos_payment_note = '  ';
    assert.equal(pay.canConfirm, false);
    pay.pos_payment_note = 'TRX9';
    assert.equal(pay.canConfirm, true);
});

test('the touched templates still compile', async () => {
    for (const file of [
        posFile,
        paymentFile,
        'resources/js/components/admin/employees/EmployeeCreateComponent.vue',
        'resources/js/components/admin/employees/EmployeeListComponent.vue',
        'resources/js/components/admin/employees/EmployeeShowComponent.vue',
        'resources/js/components/admin/cashCalculation/CashCalculationComponent.vue',
    ]) {
        const { descriptor } = parse(await read(file));
        const compiled = compileTemplate({ filename: file, id: 'pos-branch', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
        assert.deepEqual(compiled.errors, [], file);
    }

    // The employee form sends what the API reads, and the till asks the
    // branch endpoint the lock relies on.
    const form = await read('resources/js/components/admin/employees/EmployeeCreateComponent.vue');
    assert.match(form, /v-model="props\.form\.outlet_ids"/);
    assert.match(form, /v-model="props\.form\.can_login"/);
    const pos = await read(posFile);
    assert.match(pos, /admin\/pos\/summary/);
    assert.match(pos, /v-if="branchLocked"/);

    // Every new label exists in all three languages.
    const keys = ['branch_access', 'all_branches', 'branches', 'login_access', 'can_login', 'sales_tracking_only',
        'no_login', 'branch_locked', 'today_at_branch', 'sales_today', 'change_due', 'short_by', 'exact_amount'];
    for (const language of ['en', 'bn', 'ar']) {
        const labels = JSON.parse(await read(`resources/js/languages/${language}.json`)).label;
        for (const key of keys) {
            assert.ok(typeof labels[key] === 'string' && labels[key] !== '', `${language}.json label.${key}`);
        }
    }
});
