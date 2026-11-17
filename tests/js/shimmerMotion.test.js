import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';

// Orchestrator addition D: the placeholder shimmer under every product photo
// animated `background-position`, which the browser cannot hand to the
// compositor - so a listing of a dozen cards repainted each frame on the main
// thread while the photos were on their way. A translated pseudo-element
// instead: transform only, and off entirely for prefers-reduced-motion.
const file = new URL('../../resources/js/components/frontend/components/ProductImage.vue', import.meta.url);

test('the shimmer moves a pseudo-element with a transform', async () => {
    const source = await fs.readFile(file, 'utf8');
    const style = source.slice(source.indexOf('<style scoped>')).replace(/\/\*[\s\S]*?\*\//g, '');

    assert.doesNotMatch(style, /background-position/, 'nothing animates background-position any more');
    const sweep = style.slice(style.indexOf('.pi-waiting::before'));
    const block = sweep.slice(0, sweep.indexOf('\n}'));
    assert.match(block, /content: ""/);
    assert.match(block, /position: absolute/);
    assert.match(block, /animation: pi-shimmer/);
    assert.match(block, /linear-gradient/);

    const frames = style.slice(style.indexOf('@keyframes pi-shimmer'));
    const keyframes = frames.slice(0, frames.indexOf('\n}'));
    assert.match(keyframes, /transform: translateX\(/);
    // No property the browser would have to lay out or paint per frame.
    assert.doesNotMatch(keyframes, /background|width|height|left|right|margin|padding/);
});

test('the box itself still reserves its space and keeps the photo on top', async () => {
    const source = await fs.readFile(file, 'utf8');
    // aspect-ratio, so nothing shifts when the photo lands.
    assert.match(source, /aspectRatio: `\$\{width\} \/ \$\{height\}`/);
    // overflow-hidden on the box clips the sweeping element.
    assert.match(source, /class="pi relative overflow-hidden bg-gray-100"/);
});

test('a shopper who asked for less motion gets a still placeholder', async () => {
    const source = await fs.readFile(file, 'utf8');
    const reduced = source.slice(source.indexOf('@media (prefers-reduced-motion: reduce)'));
    assert.match(reduced, /\.pi-waiting::before \{\s*animation: none;/);
    assert.match(reduced, /\.pi-img \{\s*opacity: 1;/);
});
