import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import * as Vue from 'vue';

// The Cash Calculation figures open with the branch PIN (2026-11-12). The
// server holds the line (tests/Feature/CashViewLockTest.php); the page must
// carry the unlock to every request, never keep opened figures in its copies,
// and take them off the screen the moment it locks.

const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');
const dir = 'resources/js/components/admin/cashCalculation/';
const pageFile = dir + 'CashCalculationComponent.vue';
const modalFile = dir + 'CashUnlockModalComponent.vue';

// A browser-ish context shared by the modules of one test.
function context({ axios, session = {} } = {}) {
    const sessionStorage = {
        data: { ...session },
        getItem(key) { return key in this.data ? this.data[key] : null; },
        setItem(key, value) { this.data[key] = String(value); },
        removeItem(key) { delete this.data[key]; },
    };
    // Object.keys(sessionStorage) lists the stored names, as in a browser.
    const storage = new Proxy(sessionStorage, {
        ownKeys: target => Object.keys(target.data),
        getOwnPropertyDescriptor: (target, key) => (key in target.data
            ? { enumerable: true, configurable: true, value: target.data[key] }
            : undefined),
    });
    const window = {
        sessionStorage: storage,
        localStorage: { getItem: () => null, setItem() {}, removeItem() {} },
        addEventListener() {}, removeEventListener() {},
    };
    return { window, sessionStorage, axios, modules: new Map() };
}

async function load(file, ctx, stubs = {}) {
    if (ctx.modules.has(file)) return ctx.modules.get(file);
    const source = file.endsWith('.vue') ? parse(await read(file)).descriptor.script.content : await read(file);
    const code = (await transform(source, { format: 'cjs', loader: 'js' })).code;
    const module = { exports: {} };
    vm.runInNewContext(code, {
        module, exports: module.exports, window: ctx.window, document: { addEventListener() {}, removeEventListener() {}, visibilityState: 'visible' },
        navigator: { onLine: true }, AbortController, clearTimeout,
        // A failing test must not leave a 10-minute relock timer holding node open.
        setTimeout: (fn, ms) => { const timer = setTimeout(fn, ms); timer.unref(); return timer; }, Date, JSON, Promise, Object, Number, String, Math,
        require(path) {
            const name = path.split('/').pop().replace(/\.(js|vue|css)$/, '');
            if (name in stubs) return stubs[name];
            if (name === 'vue') return Vue;
            if (name === 'axios') return { __esModule: true, default: ctx.axios };
            if (name === 'cashUnlock') return ctx.modules.get(dir + 'cashUnlock.js');
            return { __esModule: true, default: { render: () => null } };
        },
    });
    // esbuild's CommonJS replaces module.exports: keep the final object.
    ctx.modules.set(file, module.exports);
    return module.exports;
}

const text = { tr: (key, params = {}) => key + (Object.keys(params).length ? JSON.stringify(params) : ''), ACCOUNT: { DRAWER: 1 }, ALL_ACCOUNTS: [], MFS: {}, PROVIDERS: [], KINDS: {}, THEME: {} };

async function page(ctx) {
    await load(dir + 'cashUnlock.js', ctx);
    const exports = await load(pageFile, ctx, {
        cashCalculationText: text,
        cashHttp: { READ_TIMEOUT: 1, WRITE_TIMEOUT: 1, failure: () => 'failed' },
        appService: { __esModule: true, default: { currencyFormat: amount => '৳' + amount } },
        currencyPositionEnum: { __esModule: true, default: { LEFT: 5 } },
    });
    return exports.default;
}

function instance(component, overrides = {}) {
    const ctx = {
        ...component.data.call({}),
        ...component.methods,
        $store: { getters: { authInfo: { id: 7 }, 'frontendSetting/lists': {} } },
        $refs: { burst: { show() {} } },
        $nextTick: fn => fn(),
        ...overrides,
    };
    for (const [name, fn] of Object.entries(component.computed || {})) {
        const def = typeof fn === 'function' ? { get: () => fn.call(ctx) } : { get: () => fn.get.call(ctx), set: v => fn.set.call(ctx, v) };
        Object.defineProperty(ctx, name, { ...def, configurable: true });
    }
    component.created.call(ctx);
    return ctx;
}

const plain = value => JSON.parse(JSON.stringify(value));
const flush = () => new Promise(resolve => setTimeout(resolve, 0));

const locked = { summary: { outlet: { id: 3, name: 'Main' }, date: '2026-11-12', today: '2026-11-12', is_today: true, can_see_balance: false, can_unlock: true, available_cash: 1150 }, outlets: [], employees: [], entries: { data: [] }, alerts: null };
const opened = { summary: { ...locked.summary, can_see_balance: true, drawer: { closing: 1150 }, sales: {}, grand_total: { total: 1150 } }, outlets: [], employees: [], entries: { data: [{ id: 1, balance_after: 1150 }] }, alerts: { period: 'today' } };

test('the unlock is one branch at a time, in memory, and runs out', async () => {
    const ctx = context();
    const unlock = await load(dir + 'cashUnlock.js', ctx);

    assert.deepEqual({ ...unlock.unlockHeaders(3) }, {}, 'nothing before the PIN');
    unlock.setUnlock(3, 'tok', 600);
    assert.deepEqual({ ...unlock.unlockHeaders(3) }, { 'X-Cash-Unlock': 'tok' });
    assert.deepEqual({ ...unlock.unlockHeaders('3') }, { 'X-Cash-Unlock': 'tok' }, 'an id from a form field');
    assert.deepEqual({ ...unlock.unlockHeaders(4) }, {}, 'never sent for another branch');
    assert.deepEqual({ ...unlock.unlockHeaders() }, { 'X-Cash-Unlock': 'tok' }, 'a reversal names only its entry');

    unlock.setUnlock(3, 'tok', 0);
    assert.equal(unlock.activeUnlock(), null, 'run out');
    assert.deepEqual({ ...unlock.unlockHeaders(3) }, {});

    unlock.setUnlock(3, 'tok', 600);
    unlock.clearUnlock();
    assert.equal(unlock.activeUnlock(), null);
});

test('saves carry the unlock, so a count shows its difference while unlocked', async () => {
    const sent = [];
    const ctx = context({ axios: { post: (url, data, config) => { sent.push(config.headers); return Promise.resolve({ data: {} }); } } });
    const unlock = await load(dir + 'cashUnlock.js', ctx);
    const http = await load(dir + 'cashHttp.js', ctx, { cashCalculationText: text });

    await http.save('admin/cash-calculation/count', { outlet_id: 3, account: 1 }, {});
    assert.equal(sent[0]['X-Cash-Unlock'], undefined);
    assert.ok(sent[0]['X-Idempotency-Key']);

    unlock.setUnlock(3, 'tok', 600);
    await http.save('admin/cash-calculation/count', { outlet_id: 3, account: 1 }, {});
    assert.equal(sent[1]['X-Cash-Unlock'], 'tok');
    await http.save('admin/cash-calculation/add', { outlet_id: 9, account: 1, amount: 5 }, {});
    assert.equal(sent[2]['X-Cash-Unlock'], undefined, 'another branch\'s save');
});

test('copies made before the lock are dropped, and opened figures are never copied', async () => {
    const asked = [];
    let answer = locked;
    const ctx = context({
        session: { 'cash_page:7|3|latest|today||': JSON.stringify({ at: 1, data: opened }), 'other': 'kept' },
        axios: { get: (url, config) => { asked.push(config); return Promise.resolve({ data: { data: answer } }); }, isCancel: () => false },
    });
    const Page = await page(ctx);

    assert.deepEqual(Object.keys(ctx.sessionStorage.data), ['other'], 'the old copy, figures and all, is gone');

    const p = instance(Page, { outletId: 3 });
    p.load();
    await flush();
    assert.equal(p.summary.available_cash, 1150);
    const copies = Object.keys(ctx.sessionStorage.data).filter(key => key.startsWith('cash_page_v2:'));
    assert.ok(copies.length > 0, 'a locked answer is copied for the next visit');
    assert.equal(asked[0].headers['X-Cash-Unlock'], undefined);

    // The PIN was right: the next answer is opened, and never copied.
    answer = opened;
    p.unlocked({ token: 'tok', expires_in: 600 });
    await flush();
    assert.equal(asked[1].headers['X-Cash-Unlock'], 'tok');
    assert.equal(p.canSeeBalance, true);
    assert.ok(p.unlockedUntil > Date.now());
    for (const key of Object.keys(ctx.sessionStorage.data).filter(name => name.startsWith('cash_page_v2:'))) {
        assert.equal(JSON.parse(ctx.sessionStorage.data[key]).data.summary.can_see_balance, false, key);
    }
    clearTimeout(p.relockTimer);
});

test('locking takes the figures off the screen at once and goes back to today', async () => {
    let answer = opened;
    const ctx = context({ axios: { get: () => Promise.resolve({ data: { data: answer } }), isCancel: () => false } });
    const Page = await page(ctx);
    const unlock = ctx.modules.get(dir + 'cashUnlock.js');

    const p = instance(Page, { outletId: 3 });
    p.unlocked({ token: 'tok', expires_in: 600 });
    await flush();
    assert.equal(p.canSeeBalance, true);
    p.date = '2026-11-01';
    p.filters.account = '2';

    answer = locked;
    p.lock(false);
    assert.equal(p.summary, null, 'not left on screen until the locked answer lands');
    assert.equal(p.alerts, null);
    assert.deepEqual(plain(p.entries), []);
    assert.equal(p.date, '');
    assert.equal(p.filters.account, '');
    assert.equal(unlock.activeUnlock(), null);
    assert.equal(p.unlockedUntil, null);
});

test('an answer asked for before locking is dropped when it lands after', async () => {
    let release;
    const ctx = context({
        axios: {
            get: url => url.endsWith('/entries')
                ? new Promise(resolve => { release = () => resolve({ data: { data: [{ id: 9, amount: 150 }], meta: {} } }); })
                : Promise.resolve({ data: { data: opened } }),
            isCancel: () => false,
        },
    });
    const Page = await page(ctx);
    const p = instance(Page, { outletId: 3 });
    p.unlocked({ token: 'tok', expires_in: 600 });
    await flush();

    p.listEntries(2);
    p.lock(false);
    release();
    await flush();
    assert.deepEqual(plain(p.entries), [], 'page 2 of the opened history never reaches the locked screen');
});

test('switching branch locks the one that was open', async () => {
    const ctx = context({ axios: { get: () => Promise.resolve({ data: { data: opened } }), isCancel: () => false } });
    const Page = await page(ctx);
    const unlock = ctx.modules.get(dir + 'cashUnlock.js');
    const p = instance(Page, { outletId: 3 });
    p.unlocked({ token: 'tok', expires_in: 600 });
    await flush();

    p.selectOutlet(4);
    assert.equal(unlock.activeUnlock(), null);
});

test('the unlock box sends the PIN and hands the note back', async () => {
    const posted = [];
    let fail = false;
    const ctx = context({
        axios: {
            post: (url, data) => {
                posted.push([url, data]);
                return fail
                    ? Promise.reject({ response: { status: 422, data: { message: 'Wrong PIN. 4 tries left.' } } })
                    : Promise.resolve({ data: { data: { token: 'tok', expires_in: 600 } } });
            },
        },
    });
    const Modal = (await load(modalFile, ctx, {
        cashCalculationText: text,
        cashHttp: { WRITE_TIMEOUT: 1, failure: err => err.response.data.message },
    })).default;

    const emitted = [];
    const modal = { ...Modal.data(), ...Modal.methods, outlet: { id: 3, name: 'Main' }, $emit: (...args) => emitted.push(args) };
    modal.pin = '51920';
    modal.submit();
    await flush();
    assert.deepEqual(plain(posted[0]), ['admin/cash-calculation/unlock', { outlet_id: 3, pin: '51920' }]);
    assert.deepEqual(JSON.parse(JSON.stringify(emitted[0])), ['unlocked', { token: 'tok', expires_in: 600 }]);

    fail = true;
    modal.pin = '00000';
    modal.submit();
    await flush();
    assert.equal(modal.message, 'Wrong PIN. 4 tries left.');
    assert.equal(modal.pin, '', 'a refused PIN is typed again');
});

test('the templates compile, the locked view shows the drawer only, and every label exists in both languages', async () => {
    for (const file of [pageFile, modalFile]) {
        const { descriptor } = parse(await read(file));
        const compiled = compileTemplate({ filename: file, id: 'cash-lock', source: descriptor.template.content });
        assert.deepEqual(compiled.errors, [], file);
    }

    const template = parse(await read(pageFile)).descriptor.template.content;
    assert.match(template, /summary\.available_cash/);
    // Cashiers see the drawer figure too (owner, 2026-11-13); only the unlock button is the balance viewer's.
    assert.match(template, /<div class="cash-locked /, 'the drawer card is not behind can_unlock');
    assert.match(template, /<button v-if="summary\.can_unlock" type="button" class="cash-unlock-btn/);
    assert.match(template, /@click="lock\(\)"/);
    assert.match(template, /v-if="canSeeBalance \|\| !summary\.can_unlock"/, 'no history card while locked');
    // Lock glyphs come from Font Awesome: Iconly has no lock at all.
    assert.doesNotMatch(template + (await read(modalFile)), /lab-[a-z-]*lock/);

    const source = await read(dir + 'cashCalculationText.js');
    const sections = { en: source.slice(source.indexOf('en: {'), source.indexOf('bn: {')), bn: source.slice(source.indexOf('bn: {'), source.indexOf('export function tr')) };
    for (const key of ['locked_help', 'unlock_figures', 'unlock_title', 'unlock_help', 'unlock_button', 'unlocked_until', 'lock_now']) {
        for (const [language, body] of Object.entries(sections)) {
            assert.match(body, new RegExp('\\n\\s+' + key + ': "'), key + ' in ' + language);
        }
    }
});
