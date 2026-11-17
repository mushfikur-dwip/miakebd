import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import orderStatusEnum from '../../resources/js/enums/modules/orderStatusEnum.js';
import orderTypeEnum from '../../resources/js/enums/modules/orderTypeEnum.js';
import sourceEnum from '../../resources/js/enums/modules/sourceEnum.js';
import statusEnum from '../../resources/js/enums/modules/statusEnum.js';
import * as courier from '../../resources/js/services/steadfastCourier.js';

// Online Orders list (2026-11-17): Accept / Reject / Cancel on every row, the
// parcel's current Steadfast status, and the customer's Steadfast record
// (fraud check) under their name. The same Cancel and record on the order page.

const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');
const plain = value => JSON.parse(JSON.stringify(value));
const settle = () => new Promise(resolve => setImmediate(resolve));

const DIR = 'resources/js/components/admin/onlineOrders/';
const SCREENS = [
    DIR + 'OnlineOrderListComponent.vue',
    DIR + 'OnlineOrderShowComponent.vue',
    DIR + 'OnlineOrderStatusModalComponent.vue',
    DIR + 'SteadfastFraudBadgeComponent.vue',
    DIR + 'SteadfastParcelCellComponent.vue',
    'resources/js/components/admin/settings/Steadfast/SteadfastComponent.vue',
];

async function loadScript(file, mocks = {}) {
    const { descriptor } = parse(await read(file));
    const module = { exports: {} };
    vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs', loader: 'js' })).code, {
        module,
        exports: module.exports,
        document: { body: { style: {} } },
        require(path) {
            const name = path.split('/').pop().replace(/[.](js|vue)$/, '');
            if (name in mocks) return { __esModule: true, default: mocks[name] };
            if (name === 'orderStatusEnum') return { __esModule: true, default: orderStatusEnum };
            if (name === 'orderTypeEnum') return { __esModule: true, default: orderTypeEnum };
            if (name === 'sourceEnum') return { __esModule: true, default: sourceEnum };
            if (name === 'statusEnum') return { __esModule: true, default: statusEnum };
            if (name === 'steadfastCourier') return { __esModule: true, ...courier };
            if (name === 'env') return { __esModule: true, default: { API_URL: 'http://localhost' } };
            return { __esModule: true, default: { render: () => null } };
        },
    });
    return module.exports.default;
}

// A component instance without Vue: data, methods and live computed getters.
function instance(component, { store, props = {}, refs = {} } = {}) {
    const ctx = {
        $t: (key, values) => (values ? key + ' ' + JSON.stringify(values) : key),
        $store: store,
        $refs: refs,
        emitted: [],
        $emit(name, payload) { ctx.emitted.push({ name, payload: plain(payload ?? null) }); },
        $nextTick: fn => fn && fn(),
    };
    Object.assign(ctx, props);
    Object.assign(ctx, component.data ? component.data.call(ctx) : {});
    for (const [name, fn] of Object.entries(component.methods || {})) {
        ctx[name] = fn.bind(ctx);
    }
    for (const [name, fn] of Object.entries(component.computed || {})) {
        Object.defineProperty(ctx, name, { get: () => fn.call(ctx), configurable: true });
    }
    return ctx;
}

const lookup = (messages, key) => key.split('.').reduce((node, part) => (node && typeof node === 'object' ? node[part] : undefined), messages);

// ---- the helpers ---------------------------------------------------------

test('every Steadfast delivery status has a label key, a colour and an icon', () => {
    assert.equal(courier.deliveryStatusKey('in_review'), 'courier.ds_in_review');
    assert.equal(courier.deliveryStatusKey(''), 'courier.ds_booked', 'booked, no status read yet');
    assert.equal(courier.deliveryStatusKey('exceptional'), 'courier.ds_exceptional');
    assert.equal(courier.deliveryStatusKey('returned_to_moon'), null, 'a word Steadfast adds later is shown as its own words');
    assert.equal(courier.humanize('returned_to_moon'), 'Returned to moon');
    assert.equal(courier.humanize(''), '');

    assert.equal(courier.deliveryTone('delivered'), 'green');
    assert.equal(courier.deliveryTone('delivered_approval_pending'), 'green');
    assert.equal(courier.deliveryTone('pending'), 'cyan');
    assert.equal(courier.deliveryTone(''), 'blue');
    assert.equal(courier.deliveryTone('in_review'), 'blue');
    assert.equal(courier.deliveryTone('cancelled'), 'red');
    assert.equal(courier.deliveryTone('exceptional'), 'red');
    assert.equal(courier.deliveryTone('hold'), 'amber');
    assert.equal(courier.deliveryTone('returned_to_moon'), 'amber');
    for (const tone of ['green', 'cyan', 'blue', 'red', 'amber', 'gray']) {
        assert.ok(courier.TONE_CLASSES[tone], tone);
    }
    assert.equal(courier.deliveryIcon('pending'), 'fa-truck-fast');
    assert.equal(courier.deliveryIcon(''), 'fa-box');
});

test('the customer record reads good, be careful, high risk, new or no result yet', () => {
    assert.equal(courier.fraudLevel(null), null);
    assert.equal(courier.fraudLevel({ success_ratio: 80 }), 'good');
    assert.equal(courier.fraudLevel({ success_ratio: 79.99 }), 'watch');
    assert.equal(courier.fraudLevel({ success_ratio: 50 }), 'watch');
    assert.equal(courier.fraudLevel({ success_ratio: 37.5 }), 'risky');
    assert.equal(courier.fraudLevel({ success_ratio: null, volume_band: 'none' }), 'new');
    assert.equal(courier.fraudLevel({ success_ratio: null, total: 0 }), 'new');
    // Steadfast: null ratios when nothing finished - never a clean record.
    assert.equal(courier.fraudLevel({ success_ratio: null, volume_band: 'low' }), 'waiting');
    assert.equal(courier.fraudLevel({ success_ratio: null }), 'waiting');

    assert.equal(courier.fraudTone('good'), 'green');
    assert.equal(courier.fraudTone('risky'), 'red');
    assert.equal(courier.fraudTone('waiting'), 'gray');
    assert.equal(courier.fraudIcon('risky'), 'fa-user-xmark');

    assert.equal(courier.fraudPercent({ success_ratio: 37.5 }), 38);
    assert.equal(courier.fraudPercent({ success_ratio: 120 }), 100);
    assert.equal(courier.fraudPercent({ success_ratio: null }), null);

    assert.equal(courier.hasCounts({ delivered: 9, cancelled: 16 }), true);
    assert.equal(courier.hasCounts({ delivered: 0, cancelled: 0 }), false);
    assert.equal(courier.hasCounts({ delivered: null, cancelled: null, success_ratio: 92 }), false, 'the score answer may have ratios only');
    assert.equal(courier.volumeKey('very_high'), 'courier.volume_very_high');
    assert.equal(courier.volumeKey('none'), null);
});

test('times read as just now, minutes, hours or days ago', () => {
    const now = Date.parse('2026-11-17T12:00:00Z');
    assert.deepEqual(courier.timeAgo('2026-11-17T11:59:40Z', now), ['courier.ago_now', {}]);
    assert.deepEqual(courier.timeAgo('2026-11-17T11:55:00Z', now), ['courier.ago_minutes', { n: 5 }]);
    assert.deepEqual(courier.timeAgo('2026-11-17T09:00:00Z', now), ['courier.ago_hours', { n: 3 }]);
    assert.deepEqual(courier.timeAgo('2026-11-15T11:00:00Z', now), ['courier.ago_days', { n: 2 }]);
    assert.equal(courier.timeAgo('', now), null);
});

test('only parcels that can still move are read again', () => {
    const orders = [
        { id: 1, courier: { parcel: { status: 'booked', delivery_status: 'pending' } } },
        { id: 2, courier: { parcel: { status: 'booked', delivery_status: 'delivered' } } },
        { id: 3, courier: { parcel: { status: 'exists', delivery_status: '' } } },
        { id: 4, courier: { parcel: { status: 'failed' } } },
        { id: 5, courier: null },
        { id: 6, courier: { parcel: { status: 'booked', delivery_status: 'cancelled' } } },
    ];
    assert.deepEqual(courier.movingRowIds(orders), [1, 3]);
});

test('the customer risk cell says it in words', async () => {
    const Badge = await loadScript(DIR + 'SteadfastFraudBadgeComponent.vue');
    const now = Date.parse('2026-11-17T12:00:00Z');
    const cell = fraud => instance(Badge, { props: { courier: { fraud, can_check: true }, now, loading: false, error: '' } });

    const risky = cell({ delivered: 9, cancelled: 16, total: 25, success_ratio: 36, reports: 2, checked_iso: '2026-11-17T10:00:00Z' });
    assert.equal(risky.level, 'risky');
    assert.equal(risky.detail, 'courier.detail_counts {"delivered":9,"returned":16,"percent":36}');
    assert.match(risky.toneClass, /red/);
    assert.equal(risky.checkedText, 'courier.checked {"when":"courier.ago_hours {\\"n\\":2}"}');

    const ratio = cell({ delivered: null, cancelled: null, success_ratio: 92, volume_band: 'medium', reports: 0 });
    assert.equal(ratio.level, 'good');
    assert.equal(ratio.detail, 'courier.detail_ratio {"percent":92} · courier.volume_medium');

    assert.equal(cell({ success_ratio: null, volume_band: 'none', total: 0, reports: 0 }).detail, 'courier.detail_new');
    assert.equal(cell({ success_ratio: null, volume_band: 'low', reports: 0 }).detail, 'courier.detail_waiting');
});

test('the delivery cell says a pending order goes when it is accepted', async () => {
    const Cell = await loadScript(DIR + 'SteadfastParcelCellComponent.vue');
    const cell = (parcel, orderStatus) => instance(Cell, { props: { parcel, orderStatus, now: Date.now(), refreshing: false, sending: false } });

    assert.equal(cell({ status: 'none', can_send: false }, orderStatusEnum.PENDING).waitingForAccept, true);
    assert.equal(cell({ status: 'none', can_send: false }, orderStatusEnum.DELIVERED).waitingForAccept, false);
    const booked = cell({ status: 'booked', delivery_status: 'pending' }, orderStatusEnum.ON_THE_WAY);
    assert.equal(booked.booked, true);
    assert.equal(booked.statusLabel, 'courier.ds_pending');
    assert.equal(cell({ status: 'booked', delivery_status: 'returned_to_moon' }, orderStatusEnum.ON_THE_WAY).statusLabel, 'Returned to moon');
});

// ---- the screens ----------------------------------------------------------

test('every changed screen compiles', async () => {
    for (const file of SCREENS) {
        const { descriptor } = parse(await read(file));
        const compiled = compileTemplate({ filename: file, id: 'order-actions', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
        assert.deepEqual(compiled.errors, [], file);
    }
});

test('every icon the screens name has a glyph, and no d-block', async () => {
    const iconly = await read('public/themes/default/fonts/iconly/iconly.min.css');
    const awesome = await read('public/themes/default/fonts/fontawesome/fontawesome.css');
    const families = new Set(['fa-solid', 'fa-regular', 'fa-brands', 'fa', 'fas', 'far', 'fab']);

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
    for (const file of SCREENS.slice(2).concat(SCREENS[0])) {
        assert.doesNotMatch(await read(file), /<(span|small)\b[^>]*class="[^"]*\bd-block\b/, file);
    }
});

test('every label the screens use exists in every language', async () => {
    const keys = new Set();
    for (const file of SCREENS) {
        const source = await read(file);
        for (const match of source.matchAll(/\$t\(\s*['"]((?:steadfast|courier|online_order_actions|button|label|manual_order|message|menu)\.[a-z_]+)['"]/g)) {
            // 'courier.risk_' + level: a prefix; the levels are added below.
            if (!match[1].endsWith('_')) {
                keys.add(match[1]);
            }
        }
    }
    // Keys the screens build from a value.
    for (const status of ['', ...courier.DELIVERY_STATUSES]) {
        keys.add(courier.deliveryStatusKey(status));
    }
    for (const level of ['good', 'watch', 'risky', 'new', 'waiting']) {
        keys.add('courier.risk_' + level);
    }
    for (const band of ['low', 'medium', 'high', 'very_high']) {
        keys.add(courier.volumeKey(band));
    }
    for (const ago of ['ago_now', 'ago_minutes', 'ago_hours', 'ago_days']) {
        keys.add('courier.' + ago);
    }
    assert.ok(keys.has('online_order_actions.cancel_order') && keys.has('courier.detail_counts') && keys.has('courier.webhook_token'), 'the scan found the new keys');

    for (const language of ['en', 'bn', 'ar']) {
        const messages = JSON.parse(await read(`resources/js/languages/${language}.json`));
        for (const key of keys) {
            const value = lookup(messages, key);
            assert.ok(typeof value === 'string' && value !== '', `${language}.json ${key}`);
            assert.doesNotMatch(value, /[|@]/, `${language}.json ${key}: | and @ mean something to vue-i18n`);
        }
    }
});

test('the Accept box no longer says the order cannot be cancelled', async () => {
    for (const file of [DIR + 'OnlineOrderListComponent.vue', DIR + 'OnlineOrderShowComponent.vue']) {
        const source = await read(file);
        assert.match(source, /appService\.acceptOnlineOrder\(/, file);
        assert.doesNotMatch(source, /appService\.acceptOrder\(/, file);
    }
    const en = JSON.parse(await read('resources/js/languages/en.json'));
    assert.match(en.online_order_actions.accept_text, /cancel it later/);

    // Both Accepts say which status they saw, so an order changed on another
    // screen meanwhile is refused instead of being accepted from a stale one.
    assert.match(await read(DIR + 'OnlineOrderListComponent.vue'), /status: this\.enums\.orderStatusEnum\.CONFIRMED,[\s\S]{0,120}expected_status: order\.status/);
    assert.match(await read(DIR + 'OnlineOrderShowComponent.vue'), /status: status,[\s\S]{0,120}expected_status: this\.order\.status/);
});

// ---- the reason box ---------------------------------------------------------

test('the reason box needs a reason, sends it and shows a refusal', async () => {
    const Modal = await loadScript(DIR + 'OnlineOrderStatusModalComponent.vue');
    const dispatched = [];
    let answer = () => Promise.resolve({ data: { data: { id: 7, status: orderStatusEnum.CANCELED } } });
    const store = { dispatch(action, payload) { dispatched.push({ action, payload: plain(payload) }); return answer(); } };
    const modal = instance(Modal, { store, props: { modalId: 'm' } });

    modal.show({ id: 7, order_serial_no: '1711267' }, orderStatusEnum.CANCELED, { status: 'booked', consignment_id: '1424107' });
    assert.equal(modal.open, true);
    assert.equal(modal.isCancel, true);
    assert.equal(modal.parcelBooked, true, 'cancelling a booked parcel warns to cancel it at Steadfast too');
    assert.equal(modal.consignment, '1424107');
    assert.match(modal.title, /online_order_actions\.cancel_title/);

    modal.reason = '   ';
    modal.submit();
    assert.equal(dispatched.length, 0, 'no reason, nothing sent');
    assert.equal(modal.error, 'online_order_actions.reason_required');

    modal.reason = ' Customer changed mind ';
    await modal.submit();
    assert.deepEqual(dispatched[0], { action: 'onlineOrder/changeStatus', payload: { id: 7, status: orderStatusEnum.CANCELED, reason: 'Customer changed mind' } });
    assert.equal(modal.open, false);
    assert.deepEqual(modal.emitted[0], { name: 'done', payload: { order: { id: 7, status: orderStatusEnum.CANCELED }, status: orderStatusEnum.CANCELED } });

    // Refused by the server (another screen got there first).
    answer = () => Promise.reject({ response: { status: 422, data: { message: 'This order is already cancelled or rejected.' } } });
    modal.show({ id: 8, order_serial_no: '1711268' }, orderStatusEnum.REJECTED, null);
    assert.equal(modal.parcelBooked, false);
    assert.match(modal.title, /online_order_actions\.reject_title/);
    modal.reason = 'No answer';
    await modal.submit();
    await settle();
    assert.equal(modal.error, 'This order is already cancelled or rejected.');
    assert.equal(modal.open, true, 'the box stays open with the reason');
    assert.equal(modal.saving, false);
});

// ---- the list ---------------------------------------------------------------

async function listInstance(orders, fraudAnswer, statusAnswer = () => Promise.resolve({ data: { data: [] } })) {
    const List = await loadScript(DIR + 'OnlineOrderListComponent.vue', {
        monthService: { monthOf: () => ({ from_date: '2026-11-01', to_date: '2026-11-30' }), dates: () => [] },
        appService: { permissionChecker: () => true, textShortener: t => t, acceptOnlineOrder: () => Promise.resolve(), customerOptions: () => [] },
        alertService: { success(text) { toasts.push(text); }, error(text) { toasts.push('error: ' + text); }, downloadError() {} },
    });
    const toasts = [];
    const dispatched = [];
    const store = {
        getters: { 'onlineOrder/lists': orders },
        dispatch(action, payload) {
            dispatched.push({ action, payload: plain(payload) });
            if (action === 'onlineOrder/fraudCheck') return fraudAnswer(payload);
            if (action === 'onlineOrder/steadfastStatuses') return statusAnswer(payload);
            return Promise.resolve({ data: { data: {} } });
        },
        commit() {},
    };
    return { list: instance(List, { store }), dispatched, toasts };
}

const row = (id, status, courierBlock) => ({ id, order_serial_no: '17112' + id, status, courier: courierBlock });
const checkable = { parcel: null, fraud: null, can_check: true };

test('open orders have their customer checked by themselves, pending first, one at a time', async () => {
    const orders = [
        row(3, orderStatusEnum.CONFIRMED, { ...checkable }),                              // open: checked after the pending ones
        row(1, orderStatusEnum.PENDING, { ...checkable }),
        row(2, orderStatusEnum.PENDING, { ...checkable, fraud: { success_ratio: 90 } }),   // already known
        row(4, orderStatusEnum.PENDING, null),                                            // Steadfast off / pick-up
        row(5, orderStatusEnum.PENDING, { ...checkable, can_check: false }),              // no mobile number
        row(7, orderStatusEnum.DELIVERED, { ...checkable }),                              // closed
        row(6, orderStatusEnum.PENDING, { ...checkable }),
    ];
    const { list, dispatched } = await listInstance(orders, () => Promise.resolve({ data: { data: {} } }));

    await list.autoCheck();
    assert.deepEqual(dispatched.map(call => call.payload), [{ id: 1, fresh: false }, { id: 6, fresh: false }, { id: 3, fresh: false }]);

    // The same visit never asks twice.
    await list.autoCheck();
    assert.equal(dispatched.length, 3);
});

test('at most ten customers are checked by themselves per visit', async () => {
    const orders = Array.from({ length: 14 }, (_, i) => row(i + 1, orderStatusEnum.PENDING, { ...checkable }));
    const { list, dispatched } = await listInstance(orders, () => Promise.resolve({ data: { data: {} } }));

    await list.autoCheck();
    assert.equal(dispatched.length, 10, 'Steadfast limits these checks');
});

test('the list reads its moving parcels again and says when Steadfast delivered one', async () => {
    const booked = (delivery_status) => ({ parcel: { status: 'booked', delivery_status }, fraud: null, can_check: false });
    const orders = [
        row(1, orderStatusEnum.CONFIRMED, booked('pending')),
        row(2, orderStatusEnum.DELIVERED, booked('delivered')),           // settled: not asked
        row(3, orderStatusEnum.ON_THE_WAY, booked('')),                   // booked, no status yet
        row(4, orderStatusEnum.PENDING, { parcel: { status: 'none' }, fraud: null, can_check: true }),
        row(5, orderStatusEnum.CONFIRMED, null),
    ];
    const { list, dispatched, toasts } = await listInstance(orders, () => Promise.resolve(), () => Promise.resolve({
        data: { data: [{ id: 1, status: orderStatusEnum.DELIVERED, courier: booked('delivered') }, { id: 3, status: orderStatusEnum.ON_THE_WAY, courier: booked('hold') }] },
    }));

    await list.syncCourier();
    assert.deepEqual(dispatched, [{ action: 'onlineOrder/steadfastStatuses', payload: [1, 3] }]);
    assert.deepEqual(toasts, ['courier.delivered_by_steadfast_n {"n":1}']);
    assert.equal(list.syncing, false);

    // Nothing moving: nothing asked.
    const quiet = await listInstance([row(2, orderStatusEnum.DELIVERED, booked('delivered'))], () => Promise.resolve());
    await quiet.list.syncCourier();
    assert.equal(quiet.dispatched.length, 0);
});

test('the automatic checks stop at the first failure and show it on the row', async () => {
    const orders = [row(1, orderStatusEnum.PENDING, { ...checkable }), row(2, orderStatusEnum.PENDING, { ...checkable })];
    const { list, dispatched } = await listInstance(orders, () => Promise.reject({ response: { status: 422, data: { message: 'Too many requests' } } }));

    await list.autoCheck();
    assert.equal(dispatched.length, 1, 'Steadfast down or the day used up: the rest wait for a click');
    assert.equal(list.fraudErrors[1], 'Too many requests');
    assert.equal(list.fraudLoading[1], false);
});

test('Cancel is offered only for an accepted order not yet delivered', async () => {
    const { list } = await listInstance([], () => Promise.resolve());
    assert.equal(list.canCancel({ status: orderStatusEnum.CONFIRMED }), true);
    assert.equal(list.canCancel({ status: orderStatusEnum.ON_THE_WAY }), true);
    assert.equal(list.canCancel({ status: orderStatusEnum.PENDING }), false, 'a pending order is rejected instead');
    assert.equal(list.canCancel({ status: orderStatusEnum.DELIVERED }), false);
    assert.equal(list.canCancel({ status: orderStatusEnum.CANCELED }), false);
});

test('the list shows the two Steadfast columns, the help line and the buttons in the right places', async () => {
    const source = await read(DIR + 'OnlineOrderListComponent.vue');
    assert.match(source, /<th class="db-table-head-th hidden-print" v-if="steadfastOn">\{\{ \$t\('courier\.col_risk'\) \}\}<\/th>/);
    assert.match(source, /<th class="db-table-head-th" v-if="steadfastOn">\{\{ \$t\('courier\.col_delivery'\) \}\}<\/th>/);
    assert.match(source, /data-test="courier-help"/, 'one line says what the two columns mean');
    assert.match(source, /colspan="9"/, 'the empty row spans the new columns too');
    // Keeps itself up to date while open, and stops when the page closes.
    assert.match(source, /setInterval\(/);
    assert.match(source, /beforeUnmount\(\) \{\s*clearInterval\(this\.timer\);/);
    assert.match(source, /:key="order\.id"/);
    assert.match(source, /v-if="order\.status === enums\.orderStatusEnum\.PENDING"[\s\S]*data-test="accept"[\s\S]*data-test="reject"/);
    assert.match(source, /v-else-if="canCancel\(order\)" data-test="cancel"/);

    const show = await read(DIR + 'OnlineOrderShowComponent.vue');
    assert.match(show, /data-test="cancel"[\s\S]*order\.status === enums\.orderStatusEnum\.CONFIRMED \|\| order\.status === enums\.orderStatusEnum\.ON_THE_WAY/);
});

test('the store updates one row after a check or a refresh', async () => {
    const source = await read('resources/js/store/modules/onlineOrder.js');
    assert.match(source, /admin\/online-order\/fraud-check\/\$\{payload\.id\}` \+ \(payload\.fresh \? '\?fresh=1' : ''\)/);
    assert.match(source, /axios\.post\(`admin\/online-order\/steadfast-status\/\$\{payload\}`\)/);
    assert.match(source, /listCourier: function \(state, payload\)/);
    // Delivered at Steadfast: the row's status follows without a reload.
    assert.match(source, /if \(res\.data\.order_status\) \{\s*context\.commit\('listStatus', \{ id: payload, status: res\.data\.order_status \}\);/);
    assert.match(source, /listStatus: function \(state, payload\)[\s\S]{0,200}row\.status = payload\.status;/);
    for (const file of [DIR + 'OnlineOrderListComponent.vue', DIR + 'OnlineOrderShowComponent.vue']) {
        assert.match(await read(file), /\$t\('online_order_actions\.delivered_by_steadfast'\)/, file);
    }
});
