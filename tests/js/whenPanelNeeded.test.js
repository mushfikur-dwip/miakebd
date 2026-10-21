import { test } from 'node:test';
import assert from 'node:assert/strict';
import whenPanelNeeded from '../../resources/js/services/whenPanelNeeded.js';

// A panel element whose class list can be changed the way targetService does,
// with a MutationObserver stand-in that reports class changes to it.
function fakePanel() {
    const classes = new Set();
    const observers = [];
    const element = {
        classList: {
            add: (c) => { classes.add(c); observers.forEach((o) => o.active && o.callback([{ attributeName: 'class' }])); },
            remove: (c) => { classes.delete(c); observers.forEach((o) => o.active && o.callback([{ attributeName: 'class' }])); },
            contains: (c) => classes.has(c),
        },
    };
    class MutationObserver {
        constructor(callback) { this.callback = callback; this.active = false; observers.push(this); }
        observe(target, options) { assert.equal(target, element); assert.deepEqual(options.attributeFilter, ['class']); this.active = true; }
        disconnect() { this.active = false; }
    }
    return { element, MutationObserver, observers };
}

// The page's load event and idle slots, run by hand.
function fakeWindow({ loaded = false } = {}) {
    const loadListeners = [];
    const idle = [];
    return {
        idle,
        document: { readyState: loaded ? 'complete' : 'loading' },
        addEventListener: (type, cb) => { if (type === 'load') loadListeners.push(cb); },
        requestIdleCallback: (cb) => idle.push(cb),
        load() { this.document.readyState = 'complete'; loadListeners.splice(0).forEach((cb) => cb()); },
        runIdle() { const cb = idle.shift(); cb?.(); },
    };
}

test('renders on the first open, not before', () => {
    const { element, MutationObserver } = fakePanel();
    const win = fakeWindow();
    let rendered = 0;
    whenPanelNeeded(element, 'canvas-active', () => rendered++, { MutationObserver, win });

    element.classList.add('something-else');
    assert.equal(rendered, 0);
    element.classList.add('canvas-active');
    assert.equal(rendered, 1);
});

test('renders once: closing, reopening and the idle slot do not render again', () => {
    const { element, MutationObserver, observers } = fakePanel();
    const win = fakeWindow();
    let rendered = 0;
    whenPanelNeeded(element, 'canvas-active', () => rendered++, { MutationObserver, win });

    element.classList.add('canvas-active');
    element.classList.remove('canvas-active');
    element.classList.add('canvas-active');
    win.load();
    win.runIdle();
    assert.equal(rendered, 1);
    assert.equal(observers[0].active, false, 'stops watching once rendered');
});

test('unopened panels are rendered after the page has loaded, one per idle slot', () => {
    const win = fakeWindow();
    const log = [];
    for (const name of ['cart', 'menu']) {
        const { element, MutationObserver } = fakePanel();
        whenPanelNeeded(element, 'canvas-active', () => log.push(name), { MutationObserver, win });
    }

    assert.equal(win.idle.length, 0, 'nothing is queued before the load event');
    win.load();
    win.runIdle();
    assert.deepEqual(log, ['cart']);
    win.runIdle();
    assert.deepEqual(log, ['cart', 'menu']);
});

test('a panel mounted after the load event still gets its idle slot', () => {
    const { element, MutationObserver } = fakePanel();
    const win = fakeWindow({ loaded: true });
    let rendered = 0;
    whenPanelNeeded(element, 'canvas-active', () => rendered++, { MutationObserver, win });

    win.runIdle();
    assert.equal(rendered, 1);
});

test('prerender: false leaves the panel to its first open', () => {
    const { element, MutationObserver } = fakePanel();
    const win = fakeWindow();
    let rendered = 0;
    whenPanelNeeded(element, 'canvas-active', () => rendered++, { MutationObserver, win, prerender: () => false });

    win.load();
    win.runIdle();
    assert.equal(rendered, 0);
    element.classList.add('canvas-active');
    assert.equal(rendered, 1);
});

test('stop() cancels both the open watch and the idle render', () => {
    const { element, MutationObserver } = fakePanel();
    const win = fakeWindow();
    let rendered = 0;
    const stop = whenPanelNeeded(element, 'canvas-active', () => rendered++, { MutationObserver, win });

    stop();
    element.classList.add('canvas-active');
    win.load();
    win.runIdle();
    assert.equal(rendered, 0);
});

test('without requestIdleCallback (Safari) the idle render falls back to a timeout', () => {
    const { element, MutationObserver } = fakePanel();
    const timeouts = [];
    const win = { document: { readyState: 'complete' }, addEventListener() {}, setTimeout: (cb) => timeouts.push(cb) };
    let rendered = 0;
    whenPanelNeeded(element, 'canvas-active', () => rendered++, { MutationObserver, win });

    timeouts.shift()();
    assert.equal(rendered, 1);
});

test('without an element (or MutationObserver) it renders straight away', () => {
    let rendered = 0;
    whenPanelNeeded(null, 'canvas-active', () => rendered++, { MutationObserver: undefined, win: fakeWindow() });
    assert.equal(rendered, 1);
});
