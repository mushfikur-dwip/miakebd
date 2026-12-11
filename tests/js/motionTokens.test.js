import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';

// ux-motion-4: the storefront mixed 200/300/500/700 ms and ease-linear, so two
// controls side by side answered at visibly different speeds and every new
// component picked a number by hand. One set of values in :root, reachable
// from markup through Tailwind, is the reference every later motion item uses.
const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');

const TOKENS = {
    '--dur-press': '110ms',
    '--dur-ui': '200ms',
    '--dur-panel': '260ms',
    '--ease-out': 'cubic-bezier(0.16, 1, 0.3, 1)',
    '--ease-spring': 'cubic-bezier(0.2, 1.6, 0.4, 1)',
};

test('the five motion tokens are in :root', async () => {
    const css = await read('resources/css/app.css');
    const rootBlock = css.slice(css.indexOf(':root {'), css.indexOf(':root.admin-theme'));
    for (const [name, value] of Object.entries(TOKENS)) {
        assert.ok(rootBlock.includes(`${name}: ${value};`), `${name}: ${value}`);
    }
});

test('the admin override does not redefine them', async () => {
    // :root.admin-theme gives the admin panel its old palette back; motion is
    // shared, so nothing of the sort may be repeated there.
    const css = await read('resources/css/app.css');
    const admin = css.slice(css.indexOf(':root.admin-theme'));
    const block = admin.slice(0, admin.indexOf('}'));
    for (const name of Object.keys(TOKENS)) assert.ok(!block.includes(name), name);
});

test('markup can say duration-ui / ease-out-soft', async () => {
    const config = await read('tailwind.config.js');
    const extend = config.slice(config.indexOf('extend: {'));
    for (const pair of [
        "press: 'var(--dur-press)'",
        "ui: 'var(--dur-ui)'",
        "panel: 'var(--dur-panel)'",
        "'out-soft': 'var(--ease-out)'",
        "spring: 'var(--ease-spring)'",
    ]) assert.ok(extend.includes(pair), pair);
    assert.match(extend, /transitionDuration: \{/);
    assert.match(extend, /transitionTimingFunction: \{/);
});

test('the OS reduced-motion setting still switches everything off', async () => {
    // Every animation added by this lane leans on the one global block instead
    // of carrying its own media query.
    const css = await read('resources/css/app.css');
    const at = css.indexOf('@media (prefers-reduced-motion: reduce) {\n    *,');
    assert.ok(at > 0, 'the global reduced-motion block is there');
    const block = css.slice(at, css.indexOf('}\n}', at));
    assert.match(block, /animation-duration: 0\.01ms !important/);
    assert.match(block, /transition-duration: 0\.01ms !important/);
});
