import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';

// ux-motion-7: the same kind of block - the schema-backed FAQ that seo:generate
// writes - looked like two different components. The product and collection
// pages styled <details> as .cseo-q (hidden marker, a plus that rotates into a
// minus), each from its own scoped copy of the rules; the home page used the
// browser's own triangle, another weight and another border. And the storefront
// focus ring did not cover <summary>, so the product and collection FAQ rows
// fell back to the browser's ring.
const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');
const seoBlocks = 'resources/js/components/frontend/product/ProductSeoBlocks.vue';
const collection = 'resources/js/components/frontend/product/CollectionSeoComponent.vue';

test('one definition in app.css covers all three FAQ blocks', async () => {
    const css = await read('resources/css/app.css');
    const at = css.indexOf('.storefront-shell :is(.faq-q, .cseo-q,');
    assert.ok(at > 0, 'the rule is scoped to the storefront');
    const rules = css.slice(at, css.indexOf('/* One short pop', at));
    assert.ok(rules.length > 0 && rules.length < 4000, 'one block of rules');
    // .cseo-q stays an alias, so the existing markup and
    // tests/js/productSeoBlocks.test.js keep working.
    assert.match(rules, /\.cseo-q/);
    assert.match(rules, /\.faq-q/);
    // The home page's block is reached by its own landmark, because
    // components/frontend/home/** belongs to the home-speed release.
    assert.match(rules, /\[aria-labelledby="homepage-faq-heading"\] details/);
    // The affordance: the browser's marker off, a plus that turns into a minus.
    assert.match(rules, /list-style: none;/);
    assert.match(rules, /summary::-webkit-details-marker \{\s*display: none;/);
    assert.match(rules, /transform: rotate\(90deg\);/);
    assert.match(rules, /\[open\]\) summary::after \{\s*transform: rotate\(0deg\);/);
    assert.match(rules, /transition: transform var\(--dur-ui\) var\(--ease-out\);/);
    // Not an open/close height animation: that would animate layout.
    assert.doesNotMatch(rules, /grid-template-rows|max-height|transition:[^;]*height/);
});

test('the two scoped copies are gone, so one rule decides the look', async () => {
    for (const file of [seoBlocks, collection]) {
        const source = await read(file);
        const scoped = source.slice(source.indexOf('<style'));
        assert.doesNotMatch(scoped, /\.cseo-q summary \{/, file);
        assert.doesNotMatch(scoped, /\.cseo-q\[open\]/, file);
        // The markup still asks for the class.
        assert.match(source, /<details[^>]*class="cseo-q"/, file);
    }
});

test('the hover colour of a FAQ row is behind a pointer query', async () => {
    const css = await read('resources/css/app.css');
    const at = css.indexOf('summary:hover');
    assert.ok(at > 0);
    const before = css.slice(0, at);
    assert.match(before.slice(before.lastIndexOf('@media')), /@media \(hover: hover\) and \(pointer: fine\) \{/);
});

test('the storefront focus ring now covers summary', async () => {
    const css = await read('resources/css/app.css');
    assert.match(css, /\.storefront-shell :is\(a, button, summary, input, select, textarea\):focus-visible \{/);
});
