import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse } from '@vue/compiler-sfc';

// "No answer from the server. Nothing is lost - tap again; it will not be
// saved twice." held only while the box stayed open (2026-12-07): the one-time
// key lived in the box, so the same entry typed again after closing it, or
// after reloading the page, was a new save - and a second 120 in the drawer if
// the first try had reached the server after all. The key now outlives the
// box, and an answer that comes from the first try says so.

const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');
const dir = 'resources/js/components/admin/cashCalculation/';

const noAnswer = () => Object.assign(new Error('Network Error'), { isNetworkError: true, response: { status: 0, data: {} } });

// The till's browser: its storage outlives a page, a page's memory does not.
function browser() {
    const stored = {};
    return {
        stored,
        clock: Date.parse('2026-12-07T21:04:00+06:00'),
        localStorage: {
            getItem: key => (key in stored ? stored[key] : null),
            setItem: (key, value) => { stored[key] = String(value); },
            removeItem: key => { delete stored[key]; },
        },
    };
}

// The server as the Idempotent middleware makes it: a key it has an answer
// for is answered from the first save, marked as a replay, and saves nothing.
function server() {
    const srv = {
        entries: [],
        kept: new Set(),
        // What happens to each save in turn: 'ok', 'answer lost' (saved, the
        // answer never arrives), 'gateway timeout' (saved, the host answers
        // 504), or a status that refuses it before anything is saved.
        next: [],
        post(url, data, config) {
            const key = config.headers['X-Idempotency-Key'];
            const what = srv.next.shift() || 'ok';
            if (typeof what === 'number') {
                return Promise.reject({ response: { status: what, data: { message: 'refused' } } });
            }
            const replay = srv.kept.has(key);
            if (!replay) {
                srv.entries.push({ url, data });
                srv.kept.add(key);
            }
            if (what === 'answer lost') return Promise.reject(noAnswer());
            if (what === 'gateway timeout') return Promise.reject({ response: { status: 504, data: '<html>' } });
            return Promise.resolve({ data: { status: true }, headers: replay ? { 'x-idempotent-replay': '1' } : {} });
        },
    };
    return srv;
}

async function compile(file) {
    const source = await read(file);
    const script = file.endsWith('.vue') ? parse(source).descriptor.script.content : source;
    return (await transform(script, { format: 'cjs', loader: 'js' })).code;
}

// The page opened (or reloaded) in that browser: a fresh copy of the helper.
async function openPage(pc, srv) {
    const module = { exports: {} };
    vm.runInNewContext(await compile(dir + 'cashHttp.js'), {
        module, exports: module.exports,
        window: { localStorage: pc.localStorage },
        Date: { now: () => pc.clock },
        require(path) {
            const name = path.split('/').pop();
            if (name === 'axios') return { __esModule: true, default: srv };
            if (name === 'cashUnlock') return { unlockHeaders: () => ({}) };
            return { tr: key => key };
        },
    });
    return module.exports;
}

const ADD = 'admin/cash-calculation/add';
const opening = () => ({ outlet_id: 3, account: 1, amount: '120', note: 'Opening balance' });

test('an entry typed again after its box was closed is not saved twice', async () => {
    const pc = browser();
    const srv = server();
    const page = await openPage(pc, srv);

    srv.next = ['answer lost'];
    await assert.rejects(page.save(ADD, opening(), {}));
    // The box is closed and opened again: a new form, the same entry.
    await page.save(ADD, opening(), {});

    assert.equal(srv.entries.length, 1);
});

test('nor after the page was reloaded', async () => {
    const pc = browser();
    const srv = server();

    srv.next = ['answer lost'];
    await assert.rejects((await openPage(pc, srv)).save(ADD, opening(), {}));
    await (await openPage(pc, srv)).save(ADD, opening(), {});

    assert.equal(srv.entries.length, 1);
});

test('once it is answered, the same entry again is a new entry', async () => {
    const pc = browser();
    const srv = server();
    const page = await openPage(pc, srv);

    srv.next = ['answer lost'];
    await assert.rejects(page.save(ADD, opening(), {}));
    await page.save(ADD, opening(), {});
    await page.save(ADD, opening(), {});

    assert.equal(srv.entries.length, 2, 'two equal cash-ins in a row are two cash-ins');
});

test('an error page from the host is no answer either', async () => {
    const pc = browser();
    const srv = server();
    const page = await openPage(pc, srv);

    srv.next = ['gateway timeout'];
    await assert.rejects(page.save(ADD, opening(), {}));
    await page.save(ADD, opening(), {});

    assert.equal(srv.entries.length, 1);
});

test('a refusal on the way does not lose the key', async () => {
    const pc = browser();
    const srv = server();
    const page = await openPage(pc, srv);
    const box = {};

    srv.next = ['answer lost', 429];
    await assert.rejects(page.save(ADD, opening(), box));
    await assert.rejects(page.save(ADD, opening(), box));
    await page.save(ADD, opening(), {});

    assert.equal(srv.entries.length, 1);
});

test('what the browser keeps holds neither the PIN nor the entry, and a retyped PIN is the same save', async () => {
    const pc = browser();
    const srv = server();
    const page = await openPage(pc, srv);
    const withdraw = pin => ({ outlet_id: 3, account: 1, amount: '500', party: '01712345678', note: 'Rent for Karim', pin });

    srv.next = ['answer lost'];
    await assert.rejects(page.save('admin/cash-calculation/withdraw', withdraw('4321'), {}));

    const kept = JSON.stringify(pc.stored);
    assert.notEqual(kept, '{}', 'the key is kept in the browser');
    for (const secret of ['4321', 'Karim', '01712345678']) {
        assert.ok(!kept.includes(secret), secret + ' is not written to the browser');
    }

    await page.save('admin/cash-calculation/withdraw', withdraw('432 1'), {});
    assert.equal(srv.entries.length, 1);
});

test('keys the server has forgotten are cleared from the browser', async () => {
    const pc = browser();
    const srv = server();
    const page = await openPage(pc, srv);

    const kept = () => Object.keys(JSON.parse(Object.values(pc.stored)[0])).length;

    srv.next = ['answer lost'];
    await assert.rejects(page.save(ADD, opening(), {}));
    assert.equal(kept(), 1);

    pc.clock += 16 * 60 * 1000;
    srv.next = ['answer lost'];
    await assert.rejects(page.save(ADD, { ...opening(), amount: '75' }, {}));

    assert.equal(kept(), 1, 'the old key is gone, only the new one is kept');
});

test('a damaged list in the browser does not stop a save', async () => {
    for (const damaged of ['not json', 'null', '[1]', '{"x":null}', '{"x":7}']) {
        const pc = browser();
        const srv = server();
        pc.stored.cash_unanswered_saves = damaged;

        await (await openPage(pc, srv)).save(ADD, opening(), {});
        srv.next = ['answer lost'];
        await assert.rejects((await openPage(pc, srv)).save(ADD, { ...opening(), amount: '75' }, {}));

        assert.equal(srv.entries.length, 2, damaged);
    }
});

test('an answer that comes from the first try says so', async () => {
    const pc = browser();
    const srv = server();
    const page = await openPage(pc, srv);

    assert.equal((await page.save(ADD, opening(), {})).replayed, false);

    srv.next = ['answer lost'];
    await assert.rejects(page.save(ADD, { ...opening(), amount: '75' }, {}));
    assert.equal((await page.save(ADD, { ...opening(), amount: '75' }, {})).replayed, true);
});

// --- what the employee sees -------------------------------------------------

async function component(file, { save, alerts }) {
    const module = { exports: {} };
    vm.runInNewContext(await compile(file), {
        module, exports: module.exports, setTimeout: () => 0,
        require(path) {
            const name = path.split('/').pop();
            if (name === 'alertService') {
                return { __esModule: true, default: new Proxy({}, { get: (_, level) => message => alerts.push([level, message]) }) };
            }
            if (name === 'cashHttp') return { save, failure: () => 'failed' };
            return { tr: key => key, ACCOUNT: { DRAWER: 1 }, KINDS: { bkash: ['cash_in'] }, THEME: {}, MANUAL_ACCOUNTS: [], BASE_ACCOUNTS: [], NOTE_ACCOUNTS: [] };
        },
    });
    return module.exports.default;
}

function mount(Component, props) {
    const emitted = [];
    const vm_ = { ...props, $emit: (...args) => emitted.push(args) };
    Object.assign(vm_, Component.data.call(vm_), Component.methods);
    Component.created.call(vm_);
    return { vm: vm_, emitted };
}

const flush = () => new Promise(resolve => setImmediate(resolve));
const plain = value => JSON.parse(JSON.stringify(value));

test('Add money answered from the first try shows the notice instead of the tick', async () => {
    const alerts = [];
    let replayed = false;
    const Modal = await component(dir + 'CashActionModalComponent.vue', {
        alerts, save: () => Promise.resolve({ data: { data: [{ id: 1 }] }, replayed }),
    });
    const add = () => {
        const box = mount(Modal, { action: { type: 'add', account: 1 }, outlet: { id: 3 } });
        box.vm.form.amount = '120';
        box.vm.form.note = 'Opening balance';
        box.vm.submit();
        return box;
    };

    const fresh = add();
    await flush();
    assert.deepEqual(plain(fresh.emitted), [['saved', true, { kind: 'add', account: 1, amount: 120 }]], 'a new entry: the tick');
    assert.deepEqual(alerts, []);

    replayed = true;
    const again = add();
    await flush();
    assert.deepEqual(plain(again.emitted), [['saved', true]], 'no tick: nothing was added this time');
    assert.deepEqual(alerts, [['info', 'already_saved']]);
});

test('an agent entry answered from the first try shows the notice instead of the tick', async () => {
    const alerts = [];
    const Quick = await component(dir + 'CashMfsQuickComponent.vue', {
        alerts, save: () => Promise.resolve({ data: { data: [] }, replayed: true }),
    });
    const row = mount(Quick, { provider: 'bkash', outletId: 3 });
    row.vm.rows.cash_in.amount = '500';
    row.vm.save('cash_in');
    await flush();

    assert.deepEqual(plain(row.emitted), [['saved']], 'no tick: nothing was added this time');
    assert.deepEqual(alerts, [['info', 'already_saved']]);
    assert.equal(row.vm.rows.cash_in.amount, '', 'the row is cleared: the entry is in');
    assert.equal(row.vm.rows.cash_in.done, false);
});

test('the notice is worded in English and Bangla', async () => {
    const locale = { value: 'en' };
    const module = { exports: {} };
    vm.runInNewContext(await compile(dir + 'cashCalculationText.js'), {
        module, exports: module.exports,
        require: () => ({ __esModule: true, default: { global: { locale } } }),
    });
    const english = module.exports.tr('already_saved');
    locale.value = 'bn';
    const bangla = module.exports.tr('already_saved');

    assert.match(english, /first try/);
    assert.match(bangla, /প্রথমবার/);
});
