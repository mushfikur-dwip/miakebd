import { test } from 'node:test';
import assert from 'node:assert/strict';
import whenVisitorIsHere from '../../resources/js/services/visitorHere.js';

// "The visitor is here": the first touch, scroll, key or mouse movement, or
// ten seconds after the page has loaded for someone who only looks
// (2026-11-12). The home page's banner waits for it before it starts turning
// by itself - a banner that changed every 2.5 s while the page was loading
// was most of its Speed Index (5.6 s on PageSpeed, the last score under 100).

const SIGNS = ['pointerdown', 'touchstart', 'keydown', 'wheel', 'scroll', 'mousemove'];

function page({ readyState = 'complete' } = {}) {
    const listeners = new Map();
    const timers = [];
    let now = 0;
    const target = {
        addEventListener(type, fn) { if (!listeners.has(type)) listeners.set(type, new Set()); listeners.get(type).add(fn); },
        removeEventListener(type, fn) { listeners.get(type)?.delete(fn); },
    };
    return {
        win: { ...target, setTimeout(fn, ms) { const t = { at: now + ms, fn }; timers.push(t); return t; }, clearTimeout(t) { const i = timers.indexOf(t); if (i > -1) timers.splice(i, 1); } },
        doc: { readyState },
        listeners,
        listening: (type) => listeners.get(type)?.size ?? 0,
        happens(type) { for (const fn of [...(listeners.get(type) ?? [])]) fn({ type }); },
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

for (const sign of SIGNS) {
    test(`a ${sign} means the visitor is here`, () => {
        const p = page();
        let calls = 0;
        whenVisitorIsHere(() => calls++, { win: p.win, doc: p.doc });

        p.passes(3000);
        assert.equal(calls, 0, 'nothing happens by itself before then');
        p.happens(sign);
        assert.equal(calls, 1);
    });
}

test('someone who only looks is counted as here ten seconds after the page has loaded', () => {
    const p = page({ readyState: 'loading' });
    let calls = 0;
    whenVisitorIsHere(() => calls++, { win: p.win, doc: p.doc });

    p.passes(20000);
    assert.equal(calls, 0, 'the ten seconds start at the load');
    p.happens('load');
    p.passes(9999);
    assert.equal(calls, 0);
    p.passes(1);
    assert.equal(calls, 1);
});

test('on a page that has already loaded the ten seconds start at once', () => {
    const p = page();
    let calls = 0;
    whenVisitorIsHere(() => calls++, { win: p.win, doc: p.doc });

    p.passes(10000);
    assert.equal(calls, 1);
});

test('called once, and every listener and timer is gone afterwards', () => {
    const p = page();
    let calls = 0;
    whenVisitorIsHere(() => calls++, { win: p.win, doc: p.doc });

    p.happens('touchstart');
    p.happens('scroll');
    p.passes(60000);

    assert.equal(calls, 1);
    for (const sign of SIGNS) assert.equal(p.listening(sign), 0, sign);
});

test('cancelled before the visitor arrives: never called, nothing left behind', () => {
    const p = page({ readyState: 'loading' });
    let calls = 0;
    const cancel = whenVisitorIsHere(() => calls++, { win: p.win, doc: p.doc });

    cancel();
    p.happens('load');
    p.happens('pointerdown');
    p.passes(60000);

    assert.equal(calls, 0);
    for (const sign of [...SIGNS, 'load']) assert.equal(p.listening(sign), 0, sign);
});

test('listens without slowing the page down: passive, and before the page sees the event', () => {
    const seen = [];
    const win = {
        addEventListener: (type, fn, options) => seen.push({ type, options }),
        removeEventListener() {},
        setTimeout: () => 0,
        clearTimeout() {},
    };
    whenVisitorIsHere(() => {}, { win, doc: { readyState: 'complete' } });

    for (const sign of SIGNS) {
        const found = seen.find((s) => s.type === sign);
        assert.ok(found, sign);
        assert.equal(found.options.passive, true, `${sign} is passive`);
        assert.equal(found.options.capture, true, `${sign} is heard first`);
    }
});
