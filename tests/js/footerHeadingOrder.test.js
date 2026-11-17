import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';

// Heading order on the storefront (axe-core, 11 Nov): the page sections are
// h2, so the footer's seven h4 column titles jumped a level (h2 -> h4) and
// scored an accessibility failure on the home page. The look comes from
// .footer-heading, not from the tag, so the tag can be h2.
const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');
const file = 'resources/js/components/layouts/frontend/FrontendFooterComponent.vue';

test('every footer column title is an h2, not an h4', async () => {
    const source = await read(file);
    const headings = [...source.matchAll(/<h([1-6])\s[^>]*class="footer-heading"/g)].map(m => m[1]);
    assert.equal(headings.length, 7, 'seven column titles');
    assert.deepEqual([...new Set(headings)], ['2']);
    assert.doesNotMatch(source, /<h4\b/, 'no h4 left in the footer');
    assert.doesNotMatch(source, /<\/h4>/);
});

test('the footer titles are still styled by the class, not by the tag', async () => {
    const css = await read('resources/css/app.css');
    assert.match(css, /\.footer-heading \{/, 'the class carries the look');
    // Nothing in the footer's own CSS may key off the tag, or the swap would
    // change how the titles are drawn.
    assert.doesNotMatch(css, /footer[^\n{]*h[1-6]\b[^\n{]*\{/);
    const source = await read(file);
    assert.doesNotMatch(source, /<style/, 'the component has no scoped style to update');
});
