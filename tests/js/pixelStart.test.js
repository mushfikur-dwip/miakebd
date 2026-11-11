import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';

// When the Meta and TikTok pixel scripts are fetched (2026-11-12).
//
// Both used to be fetched as soon as the page had loaded. Measured on the home
// page they were two thirds of the time the page could not answer a tap while
// it was starting, and nobody had asked for anything yet. Now they are fetched
// when the visitor first does something - a touch, a key, the mouse - or ten
// seconds after the load for someone who only reads. `fbq` and `ttq` exist
// from the first line of the page and queue every call, so no event is lost:
// only the two downloads move.
//
// A visitor who arrives from an ad (?fbclid= / ?ttclid= in the address) keeps
// the old timing: the pixel reads the click id from the address of the page it
// starts on, and must start before the visitor moves on.
//
// The helper is resources/views/partials/pixel-start.blade.php: a Blade comment
// and one plain function, printed into the page by master.blade.php as
//   window.__pixelStart = <the function>(window, document, <wait>);
// and each pixel snippet hands it the function that inserts its <script>.

const file = new URL('../../resources/views/partials/pixel-start.blade.php', import.meta.url);
const printed = (await fs.readFile(file, 'utf8')).replace(/\{\{--[\s\S]*?--\}\}/g, '').trim();
const helper = vm.runInNewContext(`(${printed})`);

const SIGNS = ['pointerdown', 'touchstart', 'keydown', 'wheel', 'mousemove'];

// A page with a clock: what the helper may listen to and wait for.
function page({ search = '', readyState = 'loading', wait = true } = {}) {
    const listeners = new Map();
    const timers = [];
    let now = 0;

    const w = {
        location: { search },
        addEventListener(type, fn) {
            if (!listeners.has(type)) listeners.set(type, new Set());
            listeners.get(type).add(fn);
        },
        removeEventListener(type, fn) {
            listeners.get(type)?.delete(fn);
        },
        setTimeout(fn, ms) {
            timers.push({ at: now + ms, fn });
            return timers.length;
        },
    };

    const fetched = [];
    const start = helper(w, { readyState }, wait);
    start(() => fetched.push('meta'));
    start(() => fetched.push('tiktok'));

    return {
        start,
        fetched,
        listening: (type) => listeners.get(type)?.size ?? 0,
        // The browser fires an event: every listener for it runs.
        happens(type) {
            for (const fn of [...(listeners.get(type) ?? [])]) fn({ type });
        },
        // Time passes: every timer that falls due runs, in order.
        passes(ms) {
            const until = now + ms;
            for (;;) {
                const due = timers.filter((t) => t.at <= until).sort((a, b) => a.at - b.at)[0];
                if (!due) break;
                timers.splice(timers.indexOf(due), 1);
                now = due.at;
                due.fn();
            }
            now = until;
        },
    };
}

test('nothing is fetched while the page is still loading, whatever the visitor does', () => {
    const p = page();

    p.happens('touchstart');
    p.passes(1000);
    assert.deepEqual(p.fetched, [], 'a touch during the load starts nothing yet');

    p.happens('load');
    assert.deepEqual(p.fetched, ['meta', 'tiktok'], 'the touch is remembered: both start with the load');
});

test('a visitor who only reads: both are fetched ten seconds after the page has loaded', () => {
    const p = page();

    p.passes(1200);
    p.happens('load');
    assert.deepEqual(p.fetched, []);

    p.passes(9999);
    assert.deepEqual(p.fetched, [], 'not before the ten seconds are up');

    p.passes(1);
    assert.deepEqual(p.fetched, ['meta', 'tiktok']);
});

for (const sign of SIGNS) {
    test(`the visitor's first ${sign} after the load fetches both at once`, () => {
        const p = page();

        p.happens('load');
        p.passes(2000);
        assert.deepEqual(p.fetched, []);

        p.happens(sign);
        assert.deepEqual(p.fetched, ['meta', 'tiktok']);
    });
}

test('each is fetched once, and the page stops listening', () => {
    const p = page();

    for (const sign of SIGNS) assert.equal(p.listening(sign), 1, `listens for ${sign}`);

    p.happens('load');
    p.happens('pointerdown');
    p.happens('pointerdown');
    p.happens('keydown');
    p.passes(60000);

    assert.deepEqual(p.fetched, ['meta', 'tiktok'], 'never twice');
    for (const sign of SIGNS) assert.equal(p.listening(sign), 0, `no longer listens for ${sign}`);

    // A snippet that asks afterwards is not left waiting.
    p.start(() => p.fetched.push('late'));
    assert.deepEqual(p.fetched, ['meta', 'tiktok', 'late']);
});

test('a page that is slow to load is waited for 3.5 seconds, as before', () => {
    const tapped = page();
    tapped.happens('touchstart');
    tapped.passes(3499);
    assert.deepEqual(tapped.fetched, []);
    tapped.passes(1);
    assert.deepEqual(tapped.fetched, ['meta', 'tiktok'], 'the load event never came: 3.5 s is long enough');

    const reading = page();
    reading.passes(3500 + 9999);
    assert.deepEqual(reading.fetched, []);
    reading.passes(1);
    assert.deepEqual(reading.fetched, ['meta', 'tiktok'], 'and the ten seconds count from there');
});

test('a visitor from an ad starts as before: with the load, or after 3.5 seconds', () => {
    for (const search of ['?fbclid=IwAR0abcDEF_123', '?utm_source=tiktok&ttclid=E.C.P.abc123', '?a=1&fbclid=x&b=2']) {
        const p = page({ search });

        for (const sign of SIGNS) assert.equal(p.listening(sign), 0, `${search}: nothing to listen for`);
        p.passes(800);
        assert.deepEqual(p.fetched, [], `${search}: not during the load`);
        p.happens('load');
        assert.deepEqual(p.fetched, ['meta', 'tiktok'], `${search}: with the load, no tap needed`);

        const slow = page({ search });
        slow.passes(3500);
        assert.deepEqual(slow.fetched, ['meta', 'tiktok'], `${search}: or after 3.5 s`);
    }

    // Only those two parameters, and only as parameters.
    for (const search of ['', '?q=fbclid', '?xfbclid=1', '?ttclidx=1', '?utm_source=facebook']) {
        const p = page({ search });
        p.happens('load');
        assert.deepEqual(p.fetched, [], `"${search}" is not an ad click`);
    }
});

test('switched off, both start with the load as they always did', () => {
    const p = page({ wait: false });

    for (const sign of SIGNS) assert.equal(p.listening(sign), 0);
    p.happens('load');
    assert.deepEqual(p.fetched, ['meta', 'tiktok']);
});

test('on a page that has already loaded only the visitor is waited for', () => {
    const tapped = page({ readyState: 'complete' });
    assert.deepEqual(tapped.fetched, []);
    tapped.happens('keydown');
    assert.deepEqual(tapped.fetched, ['meta', 'tiktok']);

    const reading = page({ readyState: 'complete' });
    reading.passes(10000);
    assert.deepEqual(reading.fetched, ['meta', 'tiktok']);

    const fromAnAd = page({ readyState: 'complete', search: '?fbclid=abc' });
    assert.deepEqual(fromAnAd.fetched, ['meta', 'tiktok']);
});

test('one pixel failing to start does not keep the other from starting', () => {
    const p = page({ wait: false });
    const started = [];
    p.start(() => { throw new Error('blocked'); });
    p.start(() => started.push('after the failure'));

    assert.doesNotThrow(() => p.happens('load'));
    assert.deepEqual(started, ['after the failure']);
});

test('the file is one plain function: nothing for Blade to compile, nothing that ends the <script>', () => {
    assert.match(printed, /^function \(w, d, wait\) \{/);
    assert.doesNotMatch(printed, /@|\{\{|\{!!|<\//);
    assert.equal(typeof helper, 'function');
});
