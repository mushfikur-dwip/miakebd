import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as eReceipt from '../../resources/js/components/admin/pos/posEReceipt.js';
import sourceEnum from '../../resources/js/enums/modules/sourceEnum.js';
import orderTypeEnum from '../../resources/js/enums/modules/orderTypeEnum.js';
import statusEnum from '../../resources/js/enums/modules/statusEnum.js';
import paymentTypeEnum from '../../resources/js/enums/modules/paymentTypeEnum.js';
import roleEnum from '../../resources/js/enums/modules/roleEnum.js';
import discountTypeEnum from '../../resources/js/enums/modules/discountTypeEnum.js';
import posPaymentMethodEnum from '../../resources/js/enums/modules/posPaymentMethodEnum.js';

// E-receipt at the till (2026-12-04). In the payment box the cashier chooses,
// sale by sale, how the customer gets the bill: printed, or as an SMS with the
// total and a private link to the whole bill. The SMS can only go to a saved
// customer with a mobile number - never to the Walking Customer - and it
// leaves after the till has its answer, so the receipt on screen then says
// whether it went, and why not when it did not.

const { recipient, progress, follow, notice, POLL } = eReceipt;

const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');

const enums = { sourceEnum, orderTypeEnum, statusEnum, paymentTypeEnum, roleEnum, discountTypeEnum, posPaymentMethodEnum };
const { CASH, CARD, SPLIT } = posPaymentMethodEnum;

const settings = { site_digit_after_decimal_point: 2, site_default_currency_symbol: '৳', site_currency_position: 10 };
const money = amount => '৳' + Number(amount).toFixed(2);
const plain = value => JSON.parse(JSON.stringify(value));
const tick = () => new Promise(resolve => setImmediate(resolve));

// Stands in for posSaleText's tr(): the key, then what was filled into it.
const tr = (key, params = {}) => [key, ...Object.entries(params).map(([name, value]) => name + '=' + value)].join(' ');

async function loadScript(file, { modules = {} } = {}) {
    const { descriptor } = parse(await read(file));
    const module = { exports: {} };
    vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs', loader: 'js' })).code, {
        module,
        exports: module.exports,
        document: { getElementById: () => null },
        window: { location: { hostname: 'www.suglow.com' } },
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
            if (name === 'posSaleText') return { __esModule: true, tr };
            if (name === 'posEReceipt') return { __esModule: true, ...eReceipt };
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

// A clock a test turns by hand: what was asked to run, and after how long.
function clock() {
    const waiting = [];
    return {
        waiting,
        wait: (fn, ms) => { const timer = { fn, ms }; waiting.push(timer); return timer; },
        cancel: (timer) => { const at = waiting.indexOf(timer); if (at !== -1) waiting.splice(at, 1); },
        // Runs what is due next, and lets its promise settle.
        async turn() {
            const timer = waiting.shift();
            timer.fn();
            await tick();
            return timer.ms;
        },
    };
}

const paymentFile = 'resources/js/components/admin/pos/PaymentComponent.vue';
const posFile = 'resources/js/components/admin/pos/PosComponent.vue';
const receiptFile = 'resources/js/components/admin/pos/ReceiptComponent.vue';

const rahim = { id: 3, name: 'Rahim Uddin', username: 'rahim1', phone: '1712345678', country_code: '+880' };
const walking = { id: 2, name: 'Walking Customer', username: 'default-customer', phone: '125333344', country_code: '+880' };

const sentLink = { id: 9, state: 'open', phone: '+8801712345678', sent_at: '07:47 PM, 04-12-2026', failure: null };
const waitingLink = { id: 9, state: 'open', phone: '+8801712345678', sent_at: null, failure: null };
const failedLink = { id: 9, state: 'failed', phone: '+8801712345678', sent_at: null, failure: '1007: Balance Insufficient' };

test('an e-receipt can go to a saved customer with a mobile number and to nobody else', () => {
    assert.deepEqual(recipient(rahim), { name: 'Rahim Uddin', phone: '01712345678' });

    assert.equal(recipient(walking), null, 'never the Walking Customer');
    assert.equal(recipient({ ...rahim, phone: '' }), null, 'no number to send to');
    assert.equal(recipient({ ...rahim, phone: null }), null);
    assert.equal(recipient({ ...rahim, name: '  ' }), null, 'the message greets nobody');
    assert.equal(recipient(undefined), null, 'no customer chosen');
    assert.equal(recipient(null), null);
});

test("the sale's receipt links say whether the SMS is still going, went, or was refused", () => {
    assert.deepEqual(progress(undefined), { state: 'sending', reason: '' });
    assert.deepEqual(progress([]), { state: 'sending', reason: '' }, 'the SMS has not been started yet');
    assert.deepEqual(progress([waitingLink]), { state: 'sending', reason: '' }, 'handed to the SMS company, no answer yet');
    assert.deepEqual(progress([sentLink]), { state: 'sent', reason: '' });
    assert.deepEqual(progress([failedLink]), { state: 'failed', reason: '1007: Balance Insufficient' });
    assert.deepEqual(progress([{ ...failedLink, failure: null }]), { state: 'failed', reason: '' });
    // Oldest first, as the API lists them: the newest one is this sale's.
    assert.deepEqual(progress([failedLink, { ...sentLink, id: 10 }]), { state: 'sent', reason: '' });
});

test('the till asks the sale until the SMS has an answer, then stops asking', async () => {
    const time = clock();
    const answers = [[], [waitingLink], [sentLink]];
    const told = [];
    let asked = 0;
    follow({ load: () => Promise.resolve(answers[asked++]), tell: status => told.push(status), wait: time.wait, cancel: time.cancel });

    assert.equal(asked, 0, 'the SMS leaves after the sale is answered: asking at once would always be too early');
    assert.equal(await time.turn(), POLL.first);
    assert.equal(asked, 1);
    assert.deepEqual(told, [], 'still going: the receipt keeps saying "sending"');
    assert.equal(await time.turn(), POLL.every);
    assert.equal(await time.turn(), POLL.every);
    assert.deepEqual(told, [{ state: 'sent', reason: '' }]);
    assert.equal(time.waiting.length, 0, 'nothing more is asked once the answer is in');
});

test('a refused SMS is told with its reason', async () => {
    const time = clock();
    const told = [];
    follow({ load: () => Promise.resolve([failedLink]), tell: status => told.push(status), wait: time.wait, cancel: time.cancel });
    await time.turn();
    assert.deepEqual(told, [{ state: 'failed', reason: '1007: Balance Insufficient' }]);
    assert.equal(time.waiting.length, 0);
});

test('with no answer in time the till says it does not know, rather than "sent"', async () => {
    const time = clock();
    const told = [];
    let asked = 0;
    // A request that fails is one try used, not the end of the asking.
    follow({
        load: () => (++asked === 2 ? Promise.reject(new Error('offline')) : Promise.resolve([waitingLink])),
        tell: status => told.push(status),
        wait: time.wait,
        cancel: time.cancel,
    });
    for (let turn = 0; turn < POLL.tries; turn++) {
        assert.deepEqual(told, []);
        await time.turn();
    }
    assert.equal(asked, POLL.tries);
    assert.deepEqual(told, [{ state: 'unknown', reason: '' }]);
    assert.equal(time.waiting.length, 0);
    // The SMS company gets 20 seconds to answer; the till waits a little longer than that.
    assert.ok(POLL.first + (POLL.tries - 1) * POLL.every >= 20000);
});

test('stopping the asking leaves the next sale alone, even with a request on its way', async () => {
    const time = clock();
    const told = [];
    let answer;
    const stop = follow({ load: () => new Promise(resolve => { answer = resolve; }), tell: status => told.push(status), wait: time.wait, cancel: time.cancel });
    time.waiting.shift().fn();
    await tick();
    stop();
    answer([sentLink]);
    await tick();
    assert.deepEqual(told, [], 'an answer that arrives after the stop is dropped');
    assert.equal(time.waiting.length, 0);

    const idle = follow({ load: () => Promise.resolve([sentLink]), tell: status => told.push(status), wait: time.wait, cancel: time.cancel });
    idle();
    assert.equal(time.waiting.length, 0, 'the waiting timer is cancelled');
});

test('the receipt on screen says in words what happened to the e-receipt', () => {
    const sending = notice({ state: 'sending', phone: '01712345678', reason: '' }, tr);
    assert.equal(sending.title, 'e_receipt_sending phone=01712345678');
    assert.deepEqual(sending.lines, []);
    assert.match(sending.icon, /fa-spinner/);
    assert.match(sending.tone, /amber/);

    const sent = notice({ state: 'sent', phone: '01712345678', reason: '' }, tr);
    assert.equal(sent.title, 'e_receipt_sent phone=01712345678');
    assert.deepEqual(sent.lines, ['e_receipt_sent_detail']);
    assert.match(sent.icon, /fa-circle-check/);
    assert.match(sent.tone, /emerald/);

    const failed = notice({ state: 'failed', phone: '01712345678', reason: '1007: Balance Insufficient' }, tr);
    assert.equal(failed.title, 'e_receipt_failed phone=01712345678');
    assert.deepEqual(failed.lines, ['receipt_refused answer=1007: Balance Insufficient', 'e_receipt_print_instead']);
    assert.match(failed.icon, /fa-triangle-exclamation/);
    assert.match(failed.tone, /red/);
    assert.deepEqual(notice({ state: 'failed', phone: '01712345678', reason: '' }, tr).lines, ['e_receipt_print_instead']);

    const unknown = notice({ state: 'unknown', phone: '01712345678', reason: '' }, tr);
    assert.equal(unknown.title, 'e_receipt_unknown');
    assert.deepEqual(unknown.lines, ['e_receipt_unknown_detail']);
    assert.doesNotMatch(unknown.tone, /emerald/, 'not knowing must not look like success');

    // Every icon is Font Awesome: the Iconly set has no glyph for these.
    for (const shown of [sending, sent, failed, unknown]) {
        assert.match(shown.icon, /^fa-solid fa-/);
    }
});

async function payment(overrides = {}) {
    const PaymentComponent = await loadScript(paymentFile);
    const emitted = [];
    const pay = instance(PaymentComponent, {
        $store: { getters: { 'frontendSetting/lists': settings }, dispatch: () => Promise.resolve() },
        $emit: (...args) => emitted.push(args),
        amount: 500,
        recipient: null,
        ...overrides,
    });
    return { pay, emitted, PaymentComponent };
}

test('the payment box prints unless the cashier chooses E-receipt, sale by sale', async () => {
    const { pay, emitted } = await payment({ recipient: { name: 'Rahim Uddin', phone: '01712345678' } });
    pay.pos_received_amount = '500';

    assert.equal(pay.eReceipt, false, 'print is what a sale does until told otherwise');
    assert.equal(pay.confirmLabel, 'button.confirm_and_print_receipt');
    assert.equal(pay.receiptHint, 'receipt_e_goes_to phone=01712345678 name=Rahim Uddin', 'the number is on show before the tick, not after');
    pay.confirm();
    assert.deepEqual(plain(emitted[0]), ['orderSubmit', { pos_payment_note: '', pos_payment_method: CASH, pos_received_amount: '500' }], 'a printed sale is sent exactly as before');

    pay.pos_received_amount = '500';
    pay.chooseReceipt('e');
    assert.equal(pay.eReceipt, true);
    assert.equal(pay.confirmLabel, 'confirm_send_e_receipt');
    assert.equal(pay.receiptHint, 'receipt_e_goes_to phone=01712345678 name=Rahim Uddin');
    pay.confirm();
    assert.deepEqual(plain(emitted[1]), ['orderSubmit', { pos_payment_note: '', pos_payment_method: CASH, pos_received_amount: '500', e_receipt: true }]);

    assert.equal(pay.eReceipt, false, 'the next sale starts on Print again');
    pay.chooseReceipt('e');
    pay.chooseReceipt('print');
    assert.equal(pay.eReceipt, false);
});

test('E-receipt cannot be chosen without somebody to send it to', async () => {
    const { pay, emitted, PaymentComponent } = await payment();
    pay.pos_received_amount = '500';

    assert.equal(pay.receiptHint, 'receipt_e_needs_customer');
    pay.chooseReceipt('e');
    assert.equal(pay.eReceipt, false);
    assert.equal(pay.confirmLabel, 'button.confirm_and_print_receipt');
    pay.confirm();
    assert.equal(emitted[0][1].e_receipt, undefined);

    // Chosen, then the till's customer is switched to the Walking Customer.
    pay.recipient = { name: 'Rahim Uddin', phone: '01712345678' };
    pay.chooseReceipt('e');
    assert.equal(pay.eReceipt, true);
    pay.recipient = null;
    assert.equal(pay.eReceipt, false, 'never sent on a choice made for somebody else');
    PaymentComponent.watch.recipient.call(pay, null, { name: 'Rahim Uddin', phone: '01712345678' });
    pay.recipient = { name: 'Karim', phone: '01812345678' };
    assert.equal(pay.eReceipt, false, 'and the choice does not come back with the next customer');

    // Chosen for one customer, then the till's customer is switched to another
    // one who can be reached: the choice was not made for that number.
    pay.chooseReceipt('e');
    assert.equal(pay.eReceipt, true);
    pay.recipient = { name: 'Rahim Uddin', phone: '01712345678' };
    PaymentComponent.watch.recipient.call(pay, pay.recipient, { name: 'Karim', phone: '01812345678' });
    assert.equal(pay.eReceipt, false, 'a choice made for one number never goes to another');

    // The customer list being loaded again hands over the same person anew.
    pay.chooseReceipt('e');
    PaymentComponent.watch.recipient.call(pay, { name: 'Rahim Uddin', phone: '01712345678' }, pay.recipient);
    assert.equal(pay.eReceipt, true, 'the same number keeps the choice');
});

test('a split payment can go with an e-receipt too', async () => {
    const { pay, emitted } = await payment({
        recipient: { name: 'Rahim Uddin', phone: '01712345678' },
        $refs: { split: { reset() {} } },
    });
    const payload = {
        pos_payment_method: SPLIT,
        pos_payment_note: '',
        pos_payments: [{ method: CASH, amount: 200, note: null }, { method: CARD, amount: 300, note: '1234' }],
        pos_received_amount: '200',
    };
    pay.split = true;
    pay.toggleSplit(true);
    pay.onSplitUpdate({ valid: true, used: [CASH, CARD], remaining: 0, payload });
    pay.chooseReceipt('e');
    pay.confirm();
    assert.deepEqual(plain(emitted[0]), ['orderSubmit', { ...payload, e_receipt: true }]);
    assert.equal(payload.e_receipt, undefined, "the editor's own payload is left as it was");
});

async function till({ links = () => [], customers = [walking, rahim] } = {}) {
    const time = clock();
    const asked = [];
    const PosComponent = await loadScript(posFile, {
        modules: {
            axios: { default: { get: (url) => { asked.push(url); return Promise.resolve({ data: { data: { receipt_links: links(asked.length) } } }); } } },
            posEReceipt: { ...eReceipt, follow: options => follow({ ...options, wait: time.wait, cancel: time.cancel }) },
        },
    });
    const dispatched = [];
    let nextId = 40;
    const pos = instance(PosComponent, {
        $store: {
            getters: {
                'outlet/lists': [], 'frontendSetting/lists': settings, 'posCart/lists': [], 'user/lists': customers,
                'posCart/subtotal': 500, 'posCart/total': 500, 'posCart/totalTax': 0, 'posCart/discount': 0,
            },
            dispatch: (action, payload) => {
                dispatched.push([action, payload]);
                return Promise.resolve({ data: { data: { id: action === 'posOrder/save' ? ++nextId : payload } } });
            },
            commit() {},
        },
    });
    pos.productList = () => {};
    pos.checkoutProps.form.outlet_id = 7;
    const saves = () => dispatched.filter(([action]) => action === 'posOrder/save').map(([, form]) => form);
    return { pos, time, asked, saves, PosComponent };
}

test('the till offers E-receipt for the chosen customer only when they can be reached', async () => {
    const { pos } = await till();
    pos.checkoutProps.form.customer_id = walking.id;
    assert.equal(pos.eReceiptRecipient, null);
    pos.checkoutProps.form.customer_id = rahim.id;
    assert.deepEqual(plain(pos.eReceiptRecipient), { name: 'Rahim Uddin', phone: '01712345678' });
    pos.checkoutProps.form.customer_id = 999;
    assert.equal(pos.eReceiptRecipient, null, 'a customer the list does not have');
});

test('the till sends the choice with the sale and follows the SMS until it has gone', async () => {
    const { pos, time, asked, saves } = await till({ links: count => (count < 2 ? [waitingLink] : [sentLink]) });
    pos.checkoutProps.form.customer_id = rahim.id;

    pos.orderSubmit({ pos_payment_method: CASH, pos_payment_note: '', pos_received_amount: '500', e_receipt: true });
    await tick();
    assert.equal(saves()[0].e_receipt, true);
    assert.deepEqual(plain(pos.eReceipt), { state: 'sending', phone: '01712345678', reason: '' });
    assert.deepEqual(asked, [], 'nothing is asked before the first wait is over');

    await time.turn();
    assert.deepEqual(asked, ['admin/pos-order/show/41']);
    assert.equal(pos.eReceipt.state, 'sending');
    await time.turn();
    assert.deepEqual(plain(pos.eReceipt), { state: 'sent', phone: '01712345678', reason: '' });
    assert.equal(time.waiting.length, 0);
});

test('a printed sale sends no e-receipt and asks nothing', async () => {
    const { pos, time, asked, saves } = await till();
    pos.checkoutProps.form.customer_id = rahim.id;

    pos.orderSubmit({ pos_payment_method: CASH, pos_payment_note: '', pos_received_amount: '500' });
    await tick();
    assert.equal(saves()[0].e_receipt, false);
    assert.equal(pos.eReceipt, null);
    assert.equal(time.waiting.length, 0);
    assert.deepEqual(asked, []);
});

test("the next sale stops the asking for the one before, so its answer never lands on the wrong receipt", async () => {
    const { pos, time, asked, saves, PosComponent } = await till({ links: () => [failedLink] });
    pos.checkoutProps.form.customer_id = rahim.id;

    pos.orderSubmit({ pos_payment_method: CASH, pos_payment_note: '', pos_received_amount: '500', e_receipt: true });
    await tick();
    assert.equal(time.waiting.length, 1);

    pos.orderSubmit({ pos_payment_method: CASH, pos_payment_note: '', pos_received_amount: '500' });
    await tick();
    assert.equal(saves().length, 2);
    assert.equal(pos.eReceipt, null, 'the printed sale shows no e-receipt line');
    assert.equal(time.waiting.length, 0);
    assert.deepEqual(asked, []);

    // And leaving the till stops it as well.
    pos.orderSubmit({ pos_payment_method: CASH, pos_payment_note: '', pos_received_amount: '500', e_receipt: true });
    await tick();
    assert.equal(time.waiting.length, 1);
    PosComponent.beforeUnmount.call(pos);
    assert.equal(time.waiting.length, 0);
});

test('a refused e-receipt is shown on the receipt with its reason, and is never printed', async () => {
    const ReceiptComponent = await loadScript(receiptFile);
    const receipt = instance(ReceiptComponent, { order: {}, eReceipt: null });
    assert.equal(receipt.eReceiptNotice, null, 'a printed sale has no e-receipt line');

    receipt.eReceipt = { state: 'failed', phone: '01712345678', reason: 'No SMS gateway is switched on.' };
    assert.equal(receipt.eReceiptNotice.title, 'e_receipt_failed phone=01712345678');
    assert.deepEqual(plain(receipt.eReceiptNotice.lines), ['receipt_refused answer=No SMS gateway is switched on.', 'e_receipt_print_instead']);

    const { descriptor } = parse(await read(receiptFile));
    const strip = descriptor.template.content.match(/<div v-if="eReceiptNotice"[^>]*>/);
    assert.ok(strip, 'the receipt has the e-receipt line');
    assert.match(strip[0], /hidden-print/, 'it is for the cashier, not for the paper');
    assert.match(strip[0], /role="status"/);
    assert.match(strip[0], /aria-live="polite"/);
});

test('the till passes the customer to the payment box and the progress to the receipt, and it all compiles', async () => {
    const pos = parse(await read(posFile)).descriptor.template.content;
    assert.match(pos, /<PaymentComponent[^>]*:recipient="eReceiptRecipient"/);
    assert.match(pos, /<ReceiptComponent[^>]*:e-receipt="eReceipt"/);

    const pay = parse(await read(paymentFile)).descriptor.template.content;
    // One tick-box line, like Split payment. Two buttons with a heading made
    // the box 90px taller and pushed Confirm off a 900px screen once the
    // "Change due" line showed.
    const box = pay.match(/<input type="checkbox"[^>]*chooseReceipt[^>]*>/);
    assert.ok(box, 'the e-receipt tick-box');
    assert.match(box[0], /:checked="eReceipt"/);
    assert.match(box[0], /:disabled="!recipient"/);
    assert.match(box[0], /@change="chooseReceipt\(\$event\.target\.checked \? 'e' : 'print'\)"/);
    assert.match(pay, /\{\{\s*confirmLabel\s*\}\}/);
    assert.match(pay, /fa-solid fa-mobile-screen-button/);

    for (const file of [paymentFile, posFile, receiptFile]) {
        const { descriptor } = parse(await read(file));
        const compiled = compileTemplate({ filename: file, id: 'pos-e-receipt', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
        assert.deepEqual(compiled.errors, [], file);
    }
});

test('the wording exists in English and Bangla', async () => {
    const text = await read('resources/js/components/admin/posOrders/posSaleText.js');

    for (const key of ['receipt_e', 'receipt_e_needs_customer', 'receipt_e_goes_to',
        'confirm_send_e_receipt', 'e_receipt_sending', 'e_receipt_sent', 'e_receipt_sent_detail', 'e_receipt_failed',
        'e_receipt_print_instead', 'e_receipt_unknown', 'e_receipt_unknown_detail']) {
        assert.equal((text.match(new RegExp('\\b' + key + ':', 'g')) || []).length, 2, key + ' is not in both languages');
    }
    // What the cashier is told about opening the bill is what the lock asks for.
    const digits = Number((await read('app/Support/PosReceipt.php')).match(/const KEY_LENGTH = (\d+);/)[1]);
    assert.equal(digits, 4);
    assert.match(text, /e_receipt_sent_detail: "[^"]*\blast 4 digits\b/);
    assert.match(text, /e_receipt_sent_detail: "[^"]*শেষ ৪ সংখ্যা/);
});
