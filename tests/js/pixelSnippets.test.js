import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';

// The Meta and TikTok snippets in master.blade.php, run as a browser would run
// them, together with the helper that decides when their scripts are fetched
// (partials/pixel-start.blade.php, tested on its own in pixelStart.test.js).
//
// What must hold for the ad accounts: the pixels are set up and their first
// events queued the moment the page is read, exactly as before; an event the
// shop reports before a script has arrived is kept; and once the visitor is
// there each script is inserted, once. A slip in this wiring would not show on
// the page at all - the shop would simply stop being counted.

const view = (name) => fs.readFile(new URL(`../../resources/views/${name}`, import.meta.url), 'utf8');

const master = await view('master.blade.php');
const helperSource = (await view('partials/pixel-start.blade.php')).replace(/\{\{--[\s\S]*?--\}\}/g, '').trim();

const META = '1234567890123456';
const TIKTOK = 'DAS4C9RC77U88MSO82I0';

// The <script> that holds each snippet, as the template has it.
const metaBlade = master.match(/<script>\s*(!function\(f,b,e,v,n,t,s\)[\s\S]*?)<\/script>/)?.[1];
const tiktokBlade = master.match(/<script>\s*(!function \(w, d, t\) \{[\s\S]*?)<\/script>/)?.[1];

// The little Blade these two snippets use: comments, @if/@else/@endif on
// lines of their own, and the ids.
function render(blade, { landingId = null, autoEvents = false } = {}) {
    const holds = (condition) => {
        if (condition.includes("landingEvents['page_view']")) return landingId !== null;
        if (condition.includes('auto_events')) return condition.trim().startsWith('!') ? !autoEvents : autoEvents;
        throw new Error('a condition this test does not know: ' + condition);
    };

    const script = blade
        .replace(/\{\{--[\s\S]*?--\}\}/g, '')
        .replace(/@if \(([^\n]+)\)\n([\s\S]*?)(?:@else\n([\s\S]*?))?@endif/g, (all, condition, yes, no) => (holds(condition) ? yes : (no ?? '')))
        .replaceAll("{{ $metaPixel['id'] }}", META)
        .replaceAll("{{ $tiktokPixel['id'] }}", TIKTOK)
        .replaceAll("{{ $landingEvents['page_view'] }}", String(landingId));

    assert.doesNotMatch(script, /\{\{|@if|@else|@endif/, 'every piece of Blade in the snippet is rendered');

    return script;
}

// A page: a window that is also the global object (so `fbq(...)` finds
// window.fbq), a document that records the scripts inserted into it, a clock.
function page(options = {}) {
    const listeners = new Map();
    const timers = [];
    const inserted = [];
    let now = 0;

    const w = vm.createContext({});
    w.window = w;
    w.location = { search: options.search ?? '' };
    w.addEventListener = (type, fn) => {
        if (!listeners.has(type)) listeners.set(type, new Set());
        listeners.get(type).add(fn);
    };
    w.removeEventListener = (type, fn) => listeners.get(type)?.delete(fn);
    w.setTimeout = (fn, ms) => { timers.push({ at: now + ms, fn }); return timers.length; };
    w.document = {
        readyState: 'loading',
        createElement: (tag) => ({ tag }),
        getElementsByTagName: () => [{ parentNode: { insertBefore: (element) => inserted.push(element) } }],
    };

    vm.runInContext(`window.__pixelStart = (${helperSource})(window, document, ${options.wait ?? true});`, w);
    vm.runInContext(render(metaBlade, options), w);
    vm.runInContext(render(tiktokBlade, options), w);

    return {
        w,
        inserted,
        // Through JSON: what the snippets queue was made in the page's own
        // world, and is compared here as plain data.
        metaQueue: () => JSON.parse(JSON.stringify(Array.from(w.fbq.queue, (call) => Array.from(call)))),
        tiktokQueue: () => JSON.parse(JSON.stringify(Array.from(w.ttq, (call) => Array.from(call)))),
        happens(type) {
            for (const fn of [...(listeners.get(type) ?? [])]) fn({ type });
        },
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

test('the template still holds both snippets where this test looks for them', () => {
    assert.ok(metaBlade?.includes('connect.facebook.net/en_US/fbevents.js'), 'the Meta snippet');
    assert.ok(tiktokBlade?.includes('analytics.tiktok.com/i18n/pixel/events.js'), 'the TikTok snippet');
});

test('both pixels are set up and their first events queued as the page is read', () => {
    const p = page();

    assert.deepEqual(p.metaQueue(), [
        ['set', 'autoConfig', false, META],
        ['init', META],
        ['track', 'PageView'],
    ]);
    assert.ok(Array.isArray(p.w.ttq._i[TIKTOK]), 'ttq.load() has registered the pixel');
    assert.deepEqual(p.tiktokQueue(), [['page']]);
    assert.deepEqual(p.inserted, [], 'and nothing has been fetched');
});

test('the landing PageView keeps the id the server reported it under', () => {
    const p = page({ landingId: 'pv-0b9c3f1e' });

    assert.deepEqual(p.metaQueue().at(-1), ['track', 'PageView', {}, { eventID: 'pv-0b9c3f1e' }]);
});

test('with Meta\'s automatic events left on, the pixel is not told otherwise', () => {
    const p = page({ autoEvents: true });

    assert.deepEqual(p.metaQueue(), [['init', META], ['track', 'PageView']]);
});

test('the load alone fetches neither script', () => {
    const p = page();

    p.happens('load');
    p.passes(5000);

    assert.deepEqual(p.inserted, []);
});

test('the visitor\'s first touch after the load fetches each script, once', () => {
    const p = page();

    p.happens('load');
    p.happens('touchstart');
    p.happens('touchstart');
    p.happens('pointerdown');
    p.passes(60000);

    assert.deepEqual(p.inserted.map((script) => script.src), [
        'https://connect.facebook.net/en_US/fbevents.js',
        `https://analytics.tiktok.com/i18n/pixel/events.js?sdkid=${TIKTOK}&lib=ttq`,
    ]);
    assert.ok(p.inserted.every((script) => script.tag === 'script' && script.async === true), 'both are async <script> elements');
});

test('someone who only reads gets both ten seconds after the load', () => {
    const p = page();

    p.happens('load');
    p.passes(9999);
    assert.deepEqual(p.inserted, []);
    p.passes(1);
    assert.equal(p.inserted.length, 2);
});

test('an ad click gets both with the load, as before', () => {
    for (const search of ['?fbclid=IwAR0abcDEF_123', '?ttclid=E.C.P.abc123']) {
        const p = page({ search });

        p.happens('load');
        assert.equal(p.inserted.length, 2, search);
    }
});

test('what the shop reports before the scripts arrive is kept for them', () => {
    const p = page();

    // pixelService.track(), on a tap that came before the scripts.
    p.w.fbq('track', 'AddToCart', { value: 500, currency: 'BDT' }, { eventID: 'e-1' });
    p.w.ttq.track('AddToCart', { value: 500, currency: 'BDT' }, { event_id: 'e-1' });

    assert.deepEqual(p.metaQueue().at(-1), ['track', 'AddToCart', { value: 500, currency: 'BDT' }, { eventID: 'e-1' }]);
    assert.deepEqual(p.tiktokQueue().at(-1), ['track', 'AddToCart', { value: 500, currency: 'BDT' }, { event_id: 'e-1' }]);
    assert.equal(typeof p.w.fbq, 'function', 'pixelService finds fbq');
    assert.equal(typeof p.w.ttq.track, 'function', 'and ttq.track');
});

test('switched off, both start with the load', () => {
    const p = page({ wait: false });

    assert.deepEqual(p.inserted, []);
    p.happens('load');
    assert.equal(p.inserted.length, 2);
});
