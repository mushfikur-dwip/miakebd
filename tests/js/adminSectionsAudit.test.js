import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import statusEnum from '../../resources/js/enums/modules/statusEnum.js';
import askEnum from '../../resources/js/enums/modules/askEnum.js';
import stockAdjustmentTypeEnum from '../../resources/js/enums/modules/stockAdjustmentTypeEnum.js';

// The 2026-10-31 audit of the admin's stock, cash and customer screens: the
// screens compile, every icon they name has a glyph (nine did not and
// rendered as blank squares), the labels they add exist in every language,
// nothing they changed leans on the undefined `d-block` class, the wallet
// pagination reads the right object, and the adjustment history can be
// filtered and opened.

const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');
const plain = value => JSON.parse(JSON.stringify(value));

// The screens this audit changed.
const CHANGED = [
    'resources/js/components/admin/customers/CustomerListComponent.vue',
    'resources/js/components/admin/customers/CustomerCreateComponent.vue',
    'resources/js/components/admin/customers/CustomerShowComponent.vue',
    'resources/js/components/admin/customers/CustomerWalletComponent.vue',
    'resources/js/components/admin/customers/WalletCreditModal.vue',
    'resources/js/components/admin/customerFollowUp/CustomerFollowUpComponent.vue',
    'resources/js/components/admin/stock/StockAdjustmentListComponent.vue',
    'resources/js/components/admin/stock/StockAdjustmentShowModalComponent.vue',
    'resources/js/components/admin/stock/StockAdjustmentCreateComponent.vue',
    'resources/js/components/admin/stock/StockEditModalComponent.vue',
];

// Every screen the audit went through, the cash page's included: it needed no
// change, but a blank icon there would be just as invisible. The Attendance
// screens (2026-11-10) are held to the same rules from the start.
const AUDITED = [
    ...CHANGED,
    'resources/js/components/admin/customerFollowUp/FollowUpNoteModal.vue',
    'resources/js/components/admin/cashCalculation/CashCalculationComponent.vue',
    'resources/js/components/admin/cashCalculation/CashActionModalComponent.vue',
    'resources/js/components/admin/cashCalculation/CashMfsQuickComponent.vue',
    'resources/js/components/admin/attendance/AttendanceComponent.vue',
    'resources/js/components/admin/attendance/AttendancePinPadComponent.vue',
    'resources/js/components/admin/attendance/AttendanceAdminComponent.vue',
    'resources/js/components/admin/attendance/AttendanceMonthTab.vue',
    'resources/js/components/admin/attendance/AttendancePinsTab.vue',
    'resources/js/components/admin/attendance/AttendanceSettingsTab.vue',
    'resources/js/components/admin/attendance/AttendanceHistoryTab.vue',
    'resources/js/components/admin/attendance/AttendancePinInput.vue',
];

// The d-block check below runs over CHANGED only, but these screens are new
// and must never pick the class up either.
const NO_D_BLOCK = [
    ...CHANGED,
    'resources/js/components/admin/attendance/AttendanceComponent.vue',
    'resources/js/components/admin/attendance/AttendancePinPadComponent.vue',
    'resources/js/components/admin/attendance/AttendanceAdminComponent.vue',
    'resources/js/components/admin/attendance/AttendanceMonthTab.vue',
    'resources/js/components/admin/attendance/AttendancePinsTab.vue',
    'resources/js/components/admin/attendance/AttendanceSettingsTab.vue',
    'resources/js/components/admin/attendance/AttendanceHistoryTab.vue',
    'resources/js/components/admin/attendance/AttendancePinInput.vue',
];

async function loadScript(file) {
    const { descriptor } = parse(await read(file));
    const module = { exports: {} };
    vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs', loader: 'js' })).code, {
        module,
        exports: module.exports,
        require(path) {
            const name = path.split('/').pop().replace(/[.](js|vue)$/, '');
            if (name === 'statusEnum') return { __esModule: true, default: statusEnum };
            if (name === 'askEnum') return { __esModule: true, default: askEnum };
            if (name === 'stockAdjustmentTypeEnum') return { __esModule: true, default: stockAdjustmentTypeEnum };
            if (name === 'alertService') return { __esModule: true, default: { error() {}, success() {}, downloadError() {}, successFlip() {} } };
            if (name === 'appService') return { __esModule: true, default: { handleSlide() {}, textShortener: t => t, permissionChecker: () => true, destroyConfirmation: () => Promise.resolve() } };
            if (name === 'env') return { __esModule: true, default: { API_URL: 'http://localhost' } };
            return { render: () => null };
        },
    });
    return module.exports.default;
}

// A component instance without Vue: data, methods and live computed getters.
function instance(component, { store, props = {} } = {}) {
    const ctx = {
        $t: key => key,
        $store: store,
        $emit() {},
        $nextTick: fn => fn(),
    };
    Object.assign(ctx, props);
    Object.assign(ctx, component.data ? component.data.call(ctx) : {});
    Object.assign(ctx, component.methods || {});
    for (const [name, fn] of Object.entries(component.computed || {})) {
        Object.defineProperty(ctx, name, { get: () => fn.call(ctx), configurable: true });
    }
    return ctx;
}

test('every audited screen compiles', async () => {
    for (const file of AUDITED) {
        const { descriptor } = parse(await read(file));
        const compiled = compileTemplate({ filename: file, id: 'audit', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
        assert.deepEqual(compiled.errors, [], file);
    }
});

test('every icon the audited screens name has a glyph', async () => {
    const iconly = await read('public/themes/default/fonts/iconly/iconly.min.css');
    const awesome = await read('public/themes/default/fonts/fontawesome/fontawesome.css');
    const utility = /^lab-font-/;
    const families = new Set(['fa-solid', 'fa-regular', 'fa-brands', 'fa', 'fas', 'far', 'fab']);

    for (const file of AUDITED) {
        const source = await read(file);
        for (const cls of new Set(source.match(/\blab-[a-z0-9-]+/g) || [])) {
            if (utility.test(cls)) continue;
            assert.ok(iconly.includes('.' + cls + ':'), `${file}: ${cls} has no Iconly glyph`);
        }
        for (const cls of new Set(source.match(/\bfa-[a-z0-9-]+/g) || [])) {
            if (families.has(cls)) continue;
            assert.ok(awesome.includes('.' + cls + ':') || awesome.includes('.' + cls + ','), `${file}: ${cls} has no Font Awesome glyph`);
        }
    }
});

test('no changed screen puts the undefined d-block class on an inline element', async () => {
    // `d-block` is defined nowhere in this project's CSS, so a <span> or
    // <small> carrying it stays inline: the note under a reference, the
    // channel under a follow-up note and "No Data Found" all ran on.
    const css = (await read('resources/css/app.css')) + (await read('public/themes/default/css/custom.css'));
    assert.doesNotMatch(css, /\.d-block\b/, 'if d-block ever gets defined, this test can go');
    for (const file of NO_D_BLOCK) {
        const source = await read(file);
        assert.doesNotMatch(source, /<(span|small)\b[^>]*class="[^"]*\bd-block\b/, file);
    }
});

test('the labels the screens add exist in every language', async () => {
    for (const language of ['en', 'bn', 'ar']) {
        const labels = JSON.parse(await read(`resources/js/languages/${language}.json`)).label;
        for (const key of ['joined', 'guest', 'purchases', 'created_by']) {
            assert.ok(typeof labels[key] === 'string' && labels[key] !== '', `${language}.json label.${key}`);
        }
    }
});

test('the customer list and page say who is a guest and offer to call', async () => {
    const list = await read('resources/js/components/admin/customers/CustomerListComponent.vue');
    assert.match(list, /customer\.is_guest === enums\.askEnum\.YES/, 'the Ask enum is compared, never just tested');
    assert.match(list, /'tel:\+'\s*\+\s*customer\.dial/);
    assert.match(list, /'https:\/\/wa\.me\/'\s*\+\s*customer\.dial/);
    assert.match(list, /:key="customer\.id"/);

    const show = await read('resources/js/components/admin/customers/CustomerShowComponent.vue');
    assert.match(show, /customer\.is_guest === enums\.askEnum\.YES/);
    assert.match(show, /'tel:\+'\s*\+\s*customer\.dial/);
    assert.match(show, /label\.joined/);

    // The create form asks for an email or a phone, so neither star is fixed.
    const create = await read('resources/js/components/admin/customers/CustomerCreateComponent.vue');
    assert.match(create, /:class="\{ required: !props\.form\.phone \}"/);
    assert.match(create, /:class="\{ required: !props\.form\.email \}"/);
});

test('the wallet pagination text reads the page meta, and the dialog follows its mode', async () => {
    const wallet = await read('resources/js/components/admin/customers/CustomerWalletComponent.vue');
    assert.match(wallet, /<PaginationTextComponent :props="\{ page: pagination \}" \/>/);
    assert.match(wallet, /order_type: 'desc'/, 'the sort direction is named as the API reads it');
    assert.doesNotMatch(wallet, /order_by/);

    const dispatched = [];
    const store = {
        dispatch(action, payload) {
            dispatched.push({ action, payload: plain(payload) });
            const error = new Error('refused');
            error.response = { status: 422, data: { status: false, message: 'The wallet does not hold that much.' } };
            return Promise.reject(error);
        },
    };
    const Modal = await loadScript('resources/js/components/admin/customers/WalletCreditModal.vue');
    const modal = instance(Modal, { store, props: { customerId: 7, mode: 'deduct', balance: '৳200.00' } });
    assert.equal(modal.title, 'button.deduct_credit');
    modal.form.amount = '500';
    modal.form.note = 'Too much';
    modal.submit();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(dispatched[0].action, 'customerWallet/deductCredit');
    assert.deepEqual(dispatched[0].payload, { customerId: 7, form: { amount: '500', note: 'Too much' } });
    assert.equal(modal.message, 'The wallet does not hold that much.', 'a refusal without field errors is shown as the general line');
    assert.equal(modal.loading, false);

    const add = instance(Modal, { store, props: { customerId: 7, mode: 'add' } });
    assert.equal(add.title, 'button.add_credit');
});

test('the adjustment history filters by type, branch and reference, and opens a row', async () => {
    const requests = [];
    const store = {
        getters: { 'stockAdjustment/lists': [], 'stockAdjustment/pagination': {}, 'stockAdjustment/page': {}, 'outlet/lists': [] },
        dispatch(action, payload) {
            requests.push({ action, payload: plain(payload) });
            return Promise.resolve({ data: { data: [] } });
        },
    };
    const List = await loadScript('resources/js/components/admin/stock/StockAdjustmentListComponent.vue');
    const list = instance(List, { store });

    list.props.search.type = stockAdjustmentTypeEnum.TRANSFER;
    list.props.search.outlet_id = 7;
    list.props.search.reference_no = 'TR-1';
    list.props.search.page = 3;
    await list.search();
    const sent = requests.at(-1);
    assert.equal(sent.action, 'stockAdjustment/lists');
    assert.deepEqual([sent.payload.type, sent.payload.outlet_id, sent.payload.reference_no, sent.payload.page], [5, 7, 'TR-1', 1]);

    await list.clear();
    const cleared = requests.at(-1).payload;
    assert.deepEqual([cleared.type, cleared.outlet_id, cleared.reference_no, cleared.page], [null, null, '', 1]);

    // The four kinds the history can hold, old ones included, each with its colour.
    assert.deepEqual(plain(list.typeOptions.map(option => option.id)), [5, 10, 20, 15]);
    assert.match(list.typeClass(stockAdjustmentTypeEnum.ADD), /emerald/);
    assert.match(list.typeClass(stockAdjustmentTypeEnum.RECALCULATE), /amber/);
    assert.match(list.typeClass(stockAdjustmentTypeEnum.TRANSFER), /sky/);
    assert.match(list.typeClass(stockAdjustmentTypeEnum.REMOVE), /red/);

    list.show({ id: 42, type: 5 });
    assert.equal(list.showModal.isShowModal, true);
    assert.equal(list.showItem.id, 42);
    assert.equal(list.showKey, 1);
    list.show({ id: 43, type: 10 });
    assert.equal(list.showKey, 2, 'a new key per row, so the dialog reloads for the next adjustment');

    // A row with no reference shows its note alone, not "- note".
    const source = await read('resources/js/components/admin/stock/StockAdjustmentListComponent.vue');
    assert.match(source, /<span v-else-if="!adjustment\.note">-<\/span>/);
});

test('an opened transfer lists each item once, on the side it arrived at', async () => {
    const products = [
        { id: 1, product_name: 'Soap', outlet_id: 1, quantity: 4 },
        { id: 2, product_name: 'Soap', outlet_id: 2, quantity: 4 },
        { id: 3, product_name: 'Toner', outlet_id: 1, quantity: 1 },
        { id: 4, product_name: 'Toner', outlet_id: 2, quantity: 1 },
    ];
    const store = { dispatch: () => Promise.resolve({ data: { data: { products } } }) };
    const Modal = await loadScript('resources/js/components/admin/stock/StockAdjustmentShowModalComponent.vue');

    const transfer = instance(Modal, { store, props: { adjustment: { id: 9, type: stockAdjustmentTypeEnum.TRANSFER, from_outlet_id: 1, to_outlet_id: 2 }, modal: { isShowModal: true } } });
    transfer.load();
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(transfer.rows.map(row => [row.product_name, row.quantity]), [['Soap', 4], ['Toner', 1]]);

    // Into the unassigned pool: the destination is null, and so are its rows.
    const pool = instance(Modal, { store: { dispatch: () => Promise.resolve({ data: { data: { products: [
        { id: 1, product_name: 'Soap', outlet_id: 1, quantity: 2 },
        { id: 2, product_name: 'Soap', outlet_id: null, quantity: 2 },
    ] } } }) }, props: { adjustment: { id: 10, type: stockAdjustmentTypeEnum.TRANSFER, from_outlet_id: 1, to_outlet_id: null }, modal: { isShowModal: true } } });
    pool.load();
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(pool.rows.map(row => row.outlet_id), [null]);

    // An add writes one row per item; all of them show.
    const add = instance(Modal, { store, props: { adjustment: { id: 11, type: stockAdjustmentTypeEnum.ADD, to_outlet_id: 2 }, modal: { isShowModal: true } } });
    add.load();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(add.rows.length, 4);

    const failing = instance(Modal, { store: { dispatch: () => Promise.reject({ response: { data: { message: 'Not allowed' } } }) }, props: { adjustment: { id: 12, type: 10 }, modal: { isShowModal: true } } });
    failing.load();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(failing.error, 'Not allowed');
    assert.equal(failing.rows.length, 0);
});
