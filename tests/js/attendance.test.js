import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import vm from 'node:vm';
import { transform, build } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';

// Task 8 of docs/superpowers/plans/2026-11-10-employee-attendance.md: the
// Attendance screens. The server is built by another session, so these tests
// pin the page against the plan's API Contract and against the four rules this
// project keeps breaking: no attendance wording in the storefront bundle, no
// PIN in browser storage, no native date/time inputs, no blank Iconly glyph.

const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');
const FOLDER = 'resources/js/components/admin/attendance/';

// The modules and components below are run inside a vm, so the objects they
// build have that realm's prototypes and deepStrictEqual refuses them. A JSON
// round trip compares the values, which is what these tests are about.
const plain = value => JSON.parse(JSON.stringify(value));

// An i18n stand-in that survives both of esbuild's interop paths: `default`
// for the ESM one, the same fields spread for the CommonJS/node one.
const i18nStub = global => ({ __esModule: true, default: { global }, global });

const SCREENS = [
    'AttendanceComponent.vue',
    'AttendancePinPadComponent.vue',
    'AttendanceAdminComponent.vue',
    'AttendanceMonthTab.vue',
    'AttendancePinsTab.vue',
    'AttendanceSettingsTab.vue',
    'AttendanceHistoryTab.vue',
].map(name => FOLDER + name);

const MODULES = ['attendanceText.js', 'attendanceHttp.js', 'attendanceMenuLabel.js', 'attendanceMenu.js', 'attendanceTime.js']
    .map(name => FOLDER + name);

// Every reason code of the plan's API Contract. The server words nothing but
// an English fallback, so each of these needs wording of its own, in both
// languages the admin panel is used in.
const REASONS = [
    'wrong_pin', 'locked', 'not_open_yet', 'closed_for_today', 'off_day', 'closed_day',
    'marked_by_admin', 'device_not_approved', 'employee_not_found', 'device_not_found',
    'admin_pin_required', 'admin_wrong_pin', 'admin_locked', 'pin_format',
    'pin_matches_admin', 'pin_matches_employee', 'future_mark', 'invalid_window',
];

/** Every .js and .vue file under resources/js, with its repo-relative path. */
async function sources() {
    const base = new URL('resources/js/', root);
    const out = [];
    async function walk(dir) {
        for (const entry of await fs.readdir(new URL(dir, base), { withFileTypes: true })) {
            const name = dir + entry.name;
            if (entry.isDirectory()) {
                await walk(name + '/');
            } else if (/\.(js|vue)$/.test(entry.name)) {
                out.push({ file: 'resources/js/' + name, source: await read('resources/js/' + name) });
            }
        }
    }
    await walk('');
    return out;
}

/** Load one of the folder's plain modules, with axios and i18n substituted. */
async function loadModule(file, stubs = {}) {
    const result = await build({
        entryPoints: [path.join(root.pathname.replace(/^\/([A-Za-z]:)/, '$1'), file)],
        bundle: true,
        platform: 'node',
        format: 'cjs',
        write: false,
        logLevel: 'silent',
        plugins: [{
            name: 'attendance-test-stubs',
            setup(builder) {
                builder.onResolve({ filter: /(?:^|\/)(?:axios|i18n|vue)(?:\.js)?$/ }, args => ({
                    path: args.path.split('/').pop().replace(/\.js$/, ''),
                    namespace: 'stub',
                }));
                builder.onLoad({ filter: /.*/, namespace: 'stub' }, args => ({
                    contents: `module.exports = globalThis.stubs[${JSON.stringify(args.path)}];`,
                    loader: 'js',
                }));
            },
        }],
    });

    const module = { exports: {} };
    vm.runInNewContext(result.outputFiles[0].text, {
        module,
        exports: module.exports,
        stubs: {
            axios: { get() {}, post() {} },
            i18n: i18nStub({ locale: { value: 'en' }, availableLocales: ['en'], mergeLocaleMessage() {} }),
            vue: { watch() {} },
            ...stubs,
        },
    });
    return module.exports;
}

/** A component's options object, with its imports stubbed. */
async function loadScript(file) {
    const { descriptor } = parse(await read(file));
    const module = { exports: {} };
    vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs', loader: 'js' })).code, {
        module,
        exports: module.exports,
        // Browser globals the timers and the visibility hook reach for.
        setTimeout, clearTimeout, setInterval, clearInterval, Date, Intl,
        document: { hidden: false, addEventListener() {}, removeEventListener() {}, createElement: () => ({ click() {} }) },
        require(request) {
            const name = request.split('/').pop().replace(/[.](js|vue|css)$/, '');
            if (name === 'attendanceText') return require_attendanceText;
            if (name === 'attendanceTime') return require_attendanceTime;
            if (name === 'attendanceHttp') return require_attendanceHttp;
            if (name === 'i18n') return i18nStub({ locale: { value: 'en' }, availableLocales: ['en'], mergeLocaleMessage() {} });
            if (name === 'appService') return { __esModule: true, default: { permissionChecker: () => true, handleSlide() {} } };
            if (name === 'alertService') return { __esModule: true, default: { error() {}, success() {}, downloadError() {} } };
            return { __esModule: true, default: { render: () => null }, render: () => null };
        },
    });
    return module.exports.default;
}

let require_attendanceText;
let require_attendanceTime;
let require_attendanceHttp;

/** A component instance without Vue: data, methods and live computed getters. */
function instance(component, props = {}) {
    const ctx = { $t: key => key, $emit() {}, $nextTick: fn => fn() };
    Object.assign(ctx, props);
    Object.assign(ctx, component.data ? component.data.call(ctx) : {});
    Object.assign(ctx, component.methods || {});
    for (const [name, fn] of Object.entries(component.computed || {})) {
        Object.defineProperty(ctx, name, { get: () => fn.call(ctx), configurable: true });
    }
    return ctx;
}

test('no attendance wording ships in the storefront language files', async () => {
    // en.json is in the entry chunk every shopper downloads; bn.json and
    // ar.json are fetched whole when picked. The page's own wording lives in
    // attendanceText.js, which only the admin chunk pulls in.
    for (const language of ['en', 'bn', 'ar']) {
        const source = await read(`resources/js/languages/${language}.json`);
        assert.doesNotMatch(source, /attendance|হাজিরা|الحضور/i, `${language}.json carries attendance wording`);
    }
});

test('only the admin side imports the attendance folder', async () => {
    const importers = (await sources())
        .filter(({ file }) => !file.startsWith(FOLDER))
        .filter(({ source }) => /["'][^"']*\/attendance\/[^"']+["']/.test(source))
        .map(({ file }) => file)
        .sort();

    assert.deepEqual(importers, [
        'resources/js/components/layouts/backend/BackendMenuComponent.vue',
        'resources/js/router/modules/attendanceRoutes.js',
    ]);

    // The two files every shopper downloads must not reach it at all.
    assert.doesNotMatch(await read('resources/js/store/index.js'), /attendance/i);
    assert.doesNotMatch(await read('resources/js/app.js'), /attendance/i);
});

test('the attendance page is a lazy route with its permission', async () => {
    const route = await read('resources/js/router/modules/attendanceRoutes.js');
    assert.match(route, /\(\)\s*=>\s*import\(/, 'the page component is a lazy import');
    assert.match(route, /path:\s*"\/admin\/attendance"/);
    assert.match(route, /permissionUrl:\s*"attendance"/);
    assert.match(route, /breadcrumb:\s*"attendance"/);
    assert.match(route, /isFrontend:\s*false/);
    assert.match(route, /auth:\s*true/);

    // The router has to register the module, or the sidebar link opens the
    // app's own 404 (see adminMenuRoutes.test.js).
    const index = await read('resources/js/router/index.js');
    assert.match(index, /import attendanceRoutes from "\.\/modules\/attendanceRoutes"/);
    assert.match(index, /^\s*attendanceRoutes,?$/m);
});

test('the menu label is never merged into a locale that is not loaded', async () => {
    const { labels, mergeLabel } = await loadModule(FOLDER + 'attendanceMenuLabel.js');

    assert.deepEqual(Object.keys(plain(labels)).sort(), ['ar', 'bn', 'en']);

    const merged = [];
    const global = { availableLocales: ['en'], mergeLocaleMessage: (locale, messages) => merged.push([locale, messages]) };
    assert.equal(mergeLabel(global, 'bn'), false, 'bn is not loaded yet: merging would break loadLocale()');
    assert.equal(mergeLabel(global, 'en'), true);
    assert.deepEqual(plain(merged), [['en', { menu: { attendance: 'Attendance' } }]]);

    // An unknown code is simply nothing to do.
    assert.equal(mergeLabel(global, 'xx'), false);
    assert.equal(mergeLabel(global, undefined), false);
    assert.equal(merged.length, 1);

    // Once bn is loaded, the Bangla label goes in.
    const bnGlobal = { availableLocales: ['en', 'bn'], mergeLocaleMessage: (locale, messages) => merged.push([locale, messages]) };
    assert.equal(mergeLabel(bnGlobal, 'bn'), true);
    assert.deepEqual(plain(merged[1]), ['bn', { menu: { attendance: 'হাজিরা' } }]);

    // attendanceMenuLabel.js is the file the test above imports, so it must
    // stay free of imports: i18n, a .vue file or a JSON import would make it
    // unloadable here and would pull the admin chunk into the entry chunk.
    assert.doesNotMatch(await read(FOLDER + 'attendanceMenuLabel.js'), /^\s*(import|require)\b/m);
});

test('the menu module merges for English and on every locale change', async () => {
    const merged = [];
    const watched = [];
    const locale = { value: 'en' };
    await loadModule(FOLDER + 'attendanceMenu.js', {
        i18n: i18nStub({
            locale,
            availableLocales: ['en', 'bn'],
            mergeLocaleMessage: (code, messages) => merged.push([code, messages]),
        }),
        vue: { watch: (source, handler) => watched.push({ source, handler }) },
    });

    assert.deepEqual(merged.map(([code]) => code), ['en'], 'English is merged at load');
    assert.equal(watched.length, 1, 'the locale is watched');

    locale.value = 'bn';
    watched[0].handler('bn');
    assert.deepEqual(merged.map(([code]) => code), ['en', 'bn']);
});

test('the admin PIN is never put in storage or a URL', async () => {
    for (const file of [...SCREENS, ...MODULES]) {
        const source = await read(file);
        assert.doesNotMatch(source, /localStorage|sessionStorage|document\.cookie/, `${file} touches browser storage`);
        assert.doesNotMatch(source, /console\.(log|info|warn|error)/, `${file} logs to the console`);
    }

    // Every request carries its PIN in the body. A query string would put it
    // in the server's access log and in the browser's history.
    const http = await read(FOLDER + 'attendanceHttp.js');
    assert.doesNotMatch(http, /params\s*:/, 'attendanceHttp sends bodies, never query strings');
    assert.match(http, /axios\.post\(/);

    // The PIN lives in the admin component's own data and is handed to the
    // tabs as a prop; it is dropped on unmount, after five idle minutes, and
    // on any admin_ reason. No tab may keep a copy of its own.
    const admin = await read(FOLDER + 'AttendanceAdminComponent.vue');
    assert.match(admin, /beforeUnmount/);
    assert.match(admin, /IDLE_MS/);
    assert.match(admin, /indexOf\("admin_"\) === 0|startsWith\("admin_"\)/);

    for (const tab of ['AttendanceMonthTab.vue', 'AttendancePinsTab.vue', 'AttendanceSettingsTab.vue', 'AttendanceHistoryTab.vue']) {
        const source = await read(FOLDER + tab);
        assert.match(source, /pin:\s*\{\s*type:\s*String/, `${tab} takes the PIN as a prop`);
        // `new_pin: ""` is fine: that is a PIN being typed for an employee,
        // wiped the moment it is sent. A bare `pin: ""` would be a copy kept.
        assert.doesNotMatch(source, /[^_a-zA-Z]pin:\s*""/, `${tab} keeps no PIN of its own`);
    }

    // The board itself clears its timers when the page is left.
    assert.match(await read(FOLDER + 'AttendanceComponent.vue'), /beforeUnmount/);
});

test('every reason code has wording in both languages', async () => {
    const { text, reasonText } = await loadModule(FOLDER + 'attendanceText.js');

    for (const reason of REASONS) {
        for (const language of ['en', 'bn']) {
            const value = text[language]['reason_' + reason];
            assert.ok(typeof value === 'string' && value !== '', `${language}: reason_${reason}`);
        }
    }

    // Every key of the English block exists in Bangla, so no screen falls back
    // to English halfway through a sentence.
    const missing = Object.keys(text.en).filter(key => typeof text.bn[key] !== 'string' || text.bn[key] === '');
    assert.deepEqual(missing, []);

    // A throttle (429) and a validation error (422) arrive with no reason at
    // all, so they need a generic line of their own.
    assert.match(reasonText({ status: 429, reason: null, data: {} }), /\S/);
    assert.match(reasonText({ status: 422, reason: null, data: {} }), /\S/);
    assert.notEqual(
        reasonText({ status: 429, reason: null, data: {} }),
        reasonText({ status: 422, reason: null, data: {} }),
        'a throttle and a validation error do not read the same'
    );

    // The numbers the server sends are shown, and one try is not "1 tries".
    assert.match(reasonText({ status: 422, reason: 'wrong_pin', data: { tries_left: 1 } }), /1 try\b/);
    assert.match(reasonText({ status: 422, reason: 'wrong_pin', data: { tries_left: 2 } }), /2 tries\b/);
    assert.match(reasonText({ status: 429, reason: 'locked', data: { minutes_left: 15 } }), /15/);
    assert.match(reasonText({ status: 409, reason: 'not_open_yet', data: { opens_at: '06:00' } }), /6:00 AM/);
    assert.match(reasonText({ status: 409, reason: 'closed_for_today', data: { last_time: '10:15' } }), /10:15 AM/);
    assert.match(reasonText({ status: 409, reason: 'closed_day', data: { note: 'Eid' } }), /Eid/);
    assert.match(reasonText({ status: 422, reason: 'pin_format', data: { min: 4, max: 8 } }), /4.*8/);

    // An unknown reason falls back to the server's English message rather
    // than showing a code.
    assert.equal(reasonText({ status: 400, reason: 'something_new', message: 'Not allowed.', data: {} }), 'Not allowed.');
    assert.match(reasonText({ status: 500, reason: null, data: {} }), /\S/);
});

test('the attendance screens use no native pickers, d-block or blank glyphs', async () => {
    const iconly = await read('public/themes/default/fonts/iconly/iconly.min.css');
    const awesome = await read('public/themes/default/fonts/fontawesome/fontawesome.css');
    const families = new Set(['fa-solid', 'fa-regular', 'fa-brands', 'fa', 'fas', 'far', 'fab']);

    for (const file of SCREENS) {
        const source = await read(file);

        // custom.css restyles native date inputs, so the browser calendar
        // opens on every click (see the admin-avoid-native-date-inputs note).
        assert.doesNotMatch(source, /type="(date|time|month|datetime-local|week)"/, `${file} uses a native picker`);
        assert.doesNotMatch(source, /\bd-block\b/, `${file} uses the undefined d-block class`);

        for (const cls of new Set(source.match(/\blab-[a-z0-9-]+/g) || [])) {
            if (/^lab-font-/.test(cls)) continue;
            assert.ok(iconly.includes('.' + cls + ':'), `${file}: ${cls} has no Iconly glyph`);
        }
        for (const cls of new Set(source.match(/\bfa-[a-z0-9-]+/g) || [])) {
            if (families.has(cls)) continue;
            assert.ok(awesome.includes('.' + cls + ':') || awesome.includes('.' + cls + ','), `${file}: ${cls} has no Font Awesome glyph`);
        }
    }

    // Times of day are three selects; dates are the vuepic picker with the
    // truthy utc="false" string (a Date would reach PHP as 1970-01-01).
    const settings = await read(FOLDER + 'AttendanceSettingsTab.vue');
    assert.match(settings, /utc="false"/);
    assert.match(settings, /Datepicker/);
    assert.match(settings, /<select\b/);
});

test('every attendance screen compiles', async () => {
    for (const file of SCREENS) {
        const { descriptor } = parse(await read(file));
        const compiled = compileTemplate({ filename: file, id: 'attendance', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
        assert.deepEqual(compiled.errors, [], file);
    }
});

test('the http helper answers with ok, reason and data instead of throwing', async () => {
    const calls = [];
    const answers = [];
    const axios = {
        get(url, config) { calls.push({ method: 'get', url, config }); return answers.shift(); },
        post(url, body, config) { calls.push({ method: 'post', url, body, config }); return answers.shift(); },
    };
    const http = await loadModule(FOLDER + 'attendanceHttp.js', { axios });

    answers.push(Promise.resolve({ data: { status: true, data: { date: '2026-11-10' } } }));
    assert.deepEqual(plain(await http.get('board')), { ok: true, data: { date: '2026-11-10' } });
    assert.equal(calls[0].url, 'admin/attendance/board');

    // A refusal by the attendance rules: status, reason and data, no throw.
    const refused = new Error('Request failed');
    refused.response = { status: 422, data: { status: false, reason: 'wrong_pin', message: 'Wrong PIN.', data: { tries_left: 1 } } };
    answers.push(Promise.reject(refused));
    assert.deepEqual(plain(await http.post('sign-in', { employee_id: 3, pin: '0000' })), {
        ok: false, status: 422, reason: 'wrong_pin', message: 'Wrong PIN.', data: { tries_left: 1 },
    });
    assert.deepEqual(plain(calls[1].body), { employee_id: 3, pin: '0000' });
    assert.equal(calls[1].url, 'admin/attendance/sign-in');

    // Laravel validation: 422 with errors and no reason.
    const invalid = new Error('Request failed');
    invalid.response = { status: 422, data: { message: 'The month field is invalid.', errors: { month: ['bad'] } } };
    answers.push(Promise.reject(invalid));
    const validation = await http.post('admin/month', { month: '2026-13' });
    assert.deepEqual([validation.ok, validation.status, validation.reason], [false, 422, null]);
    assert.deepEqual(plain(validation.errors), { month: ['bad'] });

    // No answer at all (a dead line): a status of 0 and no reason.
    answers.push(Promise.reject(new Error('Network Error')));
    const dead = await http.post('board', {});
    assert.deepEqual([dead.ok, dead.status, dead.reason], [false, 0, null]);
});

test('a failed export is read back out of the blob so its reason shows', async () => {
    const answers = [];
    const axios = { post(url, body, config) { answers.push(config); return Promise.reject(blobFailure); } };
    const blobFailure = new Error('Request failed');
    blobFailure.response = {
        status: 422,
        data: { text: () => Promise.resolve(JSON.stringify({ status: false, reason: 'admin_wrong_pin', message: 'Wrong PIN.', data: { tries_left: 1 } })) },
    };
    const http = await loadModule(FOLDER + 'attendanceHttp.js', { axios });

    const result = await http.download('admin/export', { month: '2026-11', pin: '51920' }, 'Attendance-2026-11.xlsx');
    assert.equal(answers[0].responseType, 'blob');
    assert.deepEqual([result.ok, result.status, result.reason], [false, 422, 'admin_wrong_pin']);
});

test('times from the server are shown 12-hour and never rebuilt as a local Date', async () => {
    const time = await loadModule(FOLDER + 'attendanceTime.js');

    assert.equal(time.clockText('09:05:30'), '9:05 AM');
    assert.equal(time.clockText('10:15'), '10:15 AM');
    assert.equal(time.clockText('00:00:00'), '12:00 AM');
    assert.equal(time.clockText('12:00:00'), '12:00 PM');
    assert.equal(time.clockText('23:59:00'), '11:59 PM');
    assert.equal(time.clockText(null), '');

    // The three selects a time of day is typed with, and back again.
    assert.deepEqual(plain(time.toParts('06:00')), { hour: 6, minute: 0, ampm: 'AM' });
    assert.deepEqual(plain(time.toParts('13:45')), { hour: 1, minute: 45, ampm: 'PM' });
    assert.deepEqual(plain(time.toParts('00:30')), { hour: 12, minute: 30, ampm: 'AM' });
    assert.deepEqual(plain(time.toParts('12:05')), { hour: 12, minute: 5, ampm: 'PM' });
    assert.equal(time.fromParts({ hour: 6, minute: 0, ampm: 'AM' }), '06:00');
    assert.equal(time.fromParts({ hour: 12, minute: 30, ampm: 'AM' }), '00:30');
    assert.equal(time.fromParts({ hour: 12, minute: 0, ampm: 'PM' }), '12:00');
    assert.equal(time.fromParts({ hour: 1, minute: 45, ampm: 'PM' }), '13:45');
    for (const value of ['06:00', '00:00', '10:15', '12:00', '12:59', '23:59']) {
        assert.equal(time.fromParts(time.toParts(value)), value, value);
    }

    // The ticking clock: the server's stamp plus the seconds since it arrived,
    // worked out on the string so the device's zone never shifts the day.
    assert.equal(time.addSeconds('2026-11-10 09:05:30', 0), '2026-11-10 09:05:30');
    assert.equal(time.addSeconds('2026-11-10 09:05:30', 45), '2026-11-10 09:06:15');
    assert.equal(time.addSeconds('2026-11-10 23:59:30', 45), '2026-11-11 00:00:15');
    assert.equal(time.addSeconds('2026-12-31 23:59:59', 1), '2027-01-01 00:00:00');
    assert.equal(time.addSeconds('2026-02-28 23:59:59', 1), '2026-03-01 00:00:00');

    // Crossing a boundary is what makes the board re-read itself. The window
    // runs from the start of opens_at through the whole last_time minute:
    // 10:15:59 is still inside it, 10:16:00 is not (the server's own rule).
    assert.equal(time.passed('2026-11-10 10:15:59', '10:15'), false, 'the whole last minute is still open');
    assert.equal(time.passed('2026-11-10 10:16:00', '10:15'), true);
    assert.equal(time.reached('2026-11-10 05:59:59', '06:00'), false);
    assert.equal(time.reached('2026-11-10 06:00:00', '06:00'), true);
    assert.equal(time.windowState('2026-11-10 05:59:59', '06:00', '10:15'), 'before');
    assert.equal(time.windowState('2026-11-10 06:00:00', '06:00', '10:15'), 'open');
    assert.equal(time.windowState('2026-11-10 10:15:59', '06:00', '10:15'), 'open');
    assert.equal(time.windowState('2026-11-10 10:16:00', '06:00', '10:15'), 'after');

    // Months move without a Date, and may go past this month for planned leave.
    assert.equal(time.monthShift('2026-11', -1), '2026-10');
    assert.equal(time.monthShift('2026-01', -1), '2025-12');
    assert.equal(time.monthShift('2026-12', 1), '2027-01');
    assert.equal(time.monthOf('2026-11-10'), '2026-11');
    assert.equal(time.ymd(new Date(2026, 10, 10)), '2026-11-10', 'the picker hands back a local Date');
    assert.equal(time.ymd(null), '');
    assert.deepEqual(time.parseYmd('2026-11-10').getFullYear(), 2026);
    assert.equal(time.parseYmd('2026-11-10').getMonth(), 10);
    assert.equal(time.parseYmd('2026-11-10').getDate(), 10);
    assert.equal(time.parseYmd(''), null);
});

test('the board reads the server for its date, state and clock', async () => {
    require_attendanceText = await loadModule(FOLDER + 'attendanceText.js');
    require_attendanceTime = await loadModule(FOLDER + 'attendanceTime.js');
    require_attendanceHttp = await loadModule(FOLDER + 'attendanceHttp.js');

    const Board = await loadScript(FOLDER + 'AttendanceComponent.vue');
    const board = instance(Board);

    board.apply({
        now: '2026-11-10 09:52:00',
        date: '2026-11-10',
        weekday: 2,
        day: { kind: 'working', note: null },
        window: { opens_at: '06:00', last_time: '10:15', state: 'open' },
        max_tries: 2,
        device: { required: false, approved: false, name: null },
        employees: [
            { id: 1, name: 'Rahim', state: 'present', time: '09:41:00', by_admin: false, locked: false, minutes_left: 0 },
            { id: 2, name: 'Karim', state: 'waiting', time: null, by_admin: false, locked: false, minutes_left: 0 },
            { id: 3, name: 'Jannat', state: 'waiting', time: null, by_admin: false, locked: true, minutes_left: 12 },
        ],
    });

    assert.equal(board.date, '2026-11-10');
    assert.equal(board.clock, '9:52 AM', 'the clock is the server time, not the device clock');
    assert.equal(board.canSignIn({ id: 2, state: 'waiting', locked: false }), true);
    assert.equal(board.canSignIn({ id: 1, state: 'present', locked: false }), false, 'an employee already present has no button');
    assert.equal(board.canSignIn({ id: 3, state: 'waiting', locked: true }), false, 'a locked row has no button');

    // Off day, closed day and the two sides of the window all say so, and
    // nobody can sign in.
    board.apply({ ...board.boardData, window: { opens_at: '06:00', last_time: '10:15', state: 'before' } });
    assert.equal(board.canSignIn({ id: 2, state: 'waiting', locked: false }), false);
    assert.match(board.dayLine, /6:00 AM/);

    board.apply({ ...board.boardData, window: { opens_at: '06:00', last_time: '10:15', state: 'after' } });
    assert.equal(board.canSignIn({ id: 2, state: 'waiting', locked: false }), false);
    assert.match(board.dayLine, /10:15 AM/);

    board.apply({ ...board.boardData, day: { kind: 'off', note: null }, weekday: 1, window: { opens_at: '06:00', last_time: '10:15', state: 'open' } });
    assert.equal(board.canSignIn({ id: 2, state: 'waiting', locked: false }), false);

    board.apply({ ...board.boardData, day: { kind: 'closed', note: 'Eid' } });
    assert.equal(board.canSignIn({ id: 2, state: 'waiting', locked: false }), false);
    assert.match(board.dayLine, /Eid/);

    // With approved devices on and this browser unapproved: rows show, buttons
    // do not.
    board.apply({ ...board.boardData, day: { kind: 'working', note: null }, device: { required: true, approved: false, name: null } });
    assert.equal(board.canSignIn({ id: 2, state: 'waiting', locked: false }), false);
    assert.equal(board.employees.length, 3, 'the rows stay visible');

    board.apply({ ...board.boardData, device: { required: true, approved: true, name: 'Till' } });
    assert.equal(board.canSignIn({ id: 2, state: 'waiting', locked: false }), true);
});

test('the ticking clock reloads the board when it crosses a boundary', async () => {
    const Board = await loadScript(FOLDER + 'AttendanceComponent.vue');
    const board = instance(Board);
    const reloads = [];
    board.load = () => { reloads.push(board.clock); return Promise.resolve(); };

    board.apply({
        now: '2026-11-10 10:15:00',
        date: '2026-11-10',
        weekday: 2,
        day: { kind: 'working', note: null },
        window: { opens_at: '06:00', last_time: '10:15', state: 'open' },
        max_tries: 2,
        device: { required: false, approved: false, name: null },
        employees: [],
    });

    board.elapsed = 30;
    board.tick();
    assert.equal(reloads.length, 0, '10:15:30 is still inside the window');

    board.elapsed = 60;
    board.tick();
    assert.equal(reloads.length, 1, 'the end of the last_time minute re-reads the board');

    board.tick();
    assert.equal(reloads.length, 1, 'and only once');
});

test('the PIN pad is numeric, masked and counts the tries down', async () => {
    const Pad = await loadScript(FOLDER + 'AttendancePinPadComponent.vue');
    const source = await read(FOLDER + 'AttendancePinPadComponent.vue');

    // Big touch keys, never a text box the phone keyboard covers the row with.
    assert.match(source, /inputmode="numeric"|type="password"/);
    assert.match(source, /@click="press\('1'\)"/);
    assert.match(source, /aria-label/);

    const pad = instance(Pad, { employee: { id: 2, name: 'Karim' }, maxTries: 2, busy: false });
    pad.press('4');
    pad.press('3');
    pad.press('2');
    pad.press('1');
    assert.equal(pad.pin, '4321');
    assert.equal(pad.masked, '••••');
    pad.back();
    assert.equal(pad.pin, '432');
    pad.clear();
    assert.equal(pad.pin, '');

    // 8 digits is the server's maximum; a ninth is ignored rather than sent.
    for (let i = 0; i < 12; i += 1) {
        pad.press('9');
    }
    assert.equal(pad.pin, '99999999', 'a PIN is at most 8 digits');
    assert.equal(pad.ready, true);

    pad.clear();
    pad.press('1');
    assert.equal(pad.ready, false, 'fewer than 4 digits cannot be sent');
});

test('the month grid draws every kind of day and keeps the name column fixed', async () => {
    const Month = await loadScript(FOLDER + 'AttendanceMonthTab.vue');
    const source = await read(FOLDER + 'AttendanceMonthTab.vue');
    const sheet = {
        month: '2026-11',
        today: '2026-11-13',
        days: [
            { date: '2026-11-09', day: 9, weekday: 1, kind: 'off', note: null },
            { date: '2026-11-10', day: 10, weekday: 2, kind: 'working', note: null },
            { date: '2026-11-11', day: 11, weekday: 3, kind: 'working', note: null },
            { date: '2026-11-12', day: 12, weekday: 4, kind: 'working', note: null },
            { date: '2026-11-13', day: 13, weekday: 5, kind: 'working', note: null },
            { date: '2026-11-14', day: 14, weekday: 6, kind: 'working', note: null },
        ],
        rows: [{
            id: 1, name: 'Rima', active: true,
            cells: ['-', 'P', 'A', 'L', '.', ''],
            details: {
                '2026-11-10': { source: 'pin', time: '09:05:30', note: null, by: null, at: '2026-11-10 09:05:30' },
                '2026-11-11': { source: 'auto', time: null, note: null, by: null, at: '2026-11-11 10:16:00' },
                '2026-11-12': { source: 'admin', time: null, note: 'Sick', by: 'Owner', at: '2026-11-12 11:00:00' },
            },
            totals: { present: 1, absent: 1, leave: 1 },
        }],
    };

    const month = instance(Month, { pin: '51920', outlets: [], today: '2026-11-13' });
    month.sheet = sheet;

    // A mark the admin set must not look like a PIN sign-in or an automatic
    // absence (the spec leaves the marker to the builder, not whether there is one).
    const pinClass = month.cellClass(sheet.rows[0], sheet.days[1]);
    const autoClass = month.cellClass(sheet.rows[0], sheet.days[2]);
    const adminClass = month.cellClass(sheet.rows[0], sheet.days[3]);
    assert.notEqual(adminClass, pinClass);
    assert.notEqual(adminClass, autoClass);
    assert.match(adminClass, /ring|border-|outline|underline|font-/, 'the admin marker is a visible class');

    // The name column stays while the days scroll sideways.
    assert.match(source, /sticky/);
    assert.match(source, /overflow-x-auto|overflow-auto/);

    // A future date takes only Leave and Clear; today and the past take all four.
    assert.deepEqual(plain(month.choicesFor('2026-11-20')), ['leave', 'clear']);
    assert.deepEqual(plain(month.choicesFor('2026-11-13')), ['present', 'absent', 'leave', 'clear']);
    assert.deepEqual(plain(month.choicesFor('2026-11-10')), ['present', 'absent', 'leave', 'clear']);

    // Tapping a box opens it with who, when and the note already read.
    month.openCell(sheet.rows[0], sheet.days[3]);
    assert.equal(month.cell.date, '2026-11-12');
    assert.equal(month.cell.row.id, 1);
    assert.equal(month.cell.detail.by, 'Owner');
    assert.equal(month.form.note, 'Sick', 'the note is there to edit, not retyped');

    // Its own switcher, not MonthFilterComponent: a future month is allowed so
    // planned leave can be set.
    assert.doesNotMatch(source, /<MonthFilterComponent|from "[^"]*MonthFilterComponent"/);
    month.sheet = sheet;
    month.month = '2026-11';
    month.load = () => Promise.resolve();
    month.step(1);
    assert.equal(month.month, '2026-12');
    month.step(-1);
    month.step(-1);
    assert.equal(month.month, '2026-10');
});

test('turning a past off or closed day into a working day warns first', async () => {
    const Settings = await loadScript(FOLDER + 'AttendanceSettingsTab.vue');
    const settings = instance(Settings, { pin: '51920', state: { settings: { off_days: [1], opens_at: '06:00', last_time: '10:15', max_tries: 2, lock_minutes: 15, devices_only: false }, special_days: [], devices: [], today: '2026-11-13' }, today: '2026-11-13' });

    assert.equal(settings.needsWarning('2026-11-09', 'working'), true, 'a past Monday becoming working gives everyone an absence');
    assert.equal(settings.needsWarning('2026-11-20', 'working'), false, 'a future date simply waits');
    assert.equal(settings.needsWarning('2026-11-09', 'closed'), false);
    assert.equal(settings.needsWarning('2026-11-09', null), false);

    // The settings form reads and writes the contract's own field names.
    const source = await read(FOLDER + 'AttendanceSettingsTab.vue');
    for (const field of ['off_days', 'opens_at', 'last_time', 'max_tries', 'lock_minutes', 'devices_only']) {
        assert.ok(source.includes(field), `the settings form is missing ${field}`);
    }
});

test('the admin area drops its PIN on an admin_ reason and after five idle minutes', async () => {
    const Admin = await loadScript(FOLDER + 'AttendanceAdminComponent.vue');
    const source = await read(FOLDER + 'AttendanceAdminComponent.vue');

    const admin = instance(Admin, { maxTries: 2 });
    admin.pin = '51920';
    admin.state = { today: '2026-11-10', settings: {}, employees: [], devices: [], special_days: [], outlets: [] };

    admin.refused({ ok: false, status: 422, reason: 'admin_wrong_pin', data: { tries_left: 1 } });
    assert.equal(admin.pin, '', 'a wrong admin PIN closes the area');
    assert.equal(admin.state, null);
    assert.match(admin.message, /1 try/);

    admin.pin = '51920';
    admin.refused({ ok: false, status: 429, reason: 'admin_locked', data: { minutes_left: 15 } });
    assert.equal(admin.pin, '');

    // A refusal that is not about the PIN leaves the area open.
    admin.pin = '51920';
    admin.state = { today: '2026-11-10', settings: {}, employees: [], devices: [], special_days: [], outlets: [] };
    admin.refused({ ok: false, status: 404, reason: 'employee_not_found', data: {} });
    assert.equal(admin.pin, '51920');

    // The four tabs the spec names, and the idle timer.
    assert.deepEqual(plain(admin.tabs), ['month', 'pins', 'settings', 'history']);
    assert.match(source, /IDLE_MS|IDLE_MINUTES/);
    assert.match(source, /beforeUnmount/);

    // The five-minute timer `touch()` started would hold `node --test` open.
    clearTimeout(admin.idle);
});

test('the audit lists the attendance screens', async () => {
    const audit = await read('tests/js/adminSectionsAudit.test.js');
    for (const file of SCREENS) {
        assert.ok(audit.includes(file), `adminSectionsAudit.test.js does not audit ${file}`);
    }
});

test('the Employees header links to Attendance without importing it', async () => {
    const list = await read('resources/js/components/admin/employees/EmployeeListComponent.vue');
    assert.match(list, /permissionChecker\('attendance'\)/);
    assert.match(list, /\$t\('menu\.attendance'\)|\$t\("menu\.attendance"\)/);
    assert.match(list, /\/admin\/attendance/);
    assert.doesNotMatch(list, /from ["'][^"']*attendance\//, 'the Employees page must not pull the attendance chunk in');
});
