import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';

// ux-motion-5: the card's lift and its photo zoom were gated by `sm:`, a
// min-width of 640px - not by a pointer query. On a tablet or a 640px-plus
// Android in landscape a tap latched :hover, so the card stayed lifted and its
// photo stayed zoomed after the tap, often still looking hovered on the way
// back from the product page. The same file's shine effect was already moved
// inside @media (hover: hover) for exactly that reason.
const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');
const articleTag = source => {
    const at = source.indexOf('<article');
    const classAt = source.indexOf('class="', at);
    return source.slice(at, source.indexOf('"', classAt + 7) + 1);
};
const card = 'resources/js/components/frontend/components/ProductListComponent.vue';

test('the card no longer asks for a hover at a breakpoint', async () => {
    const source = await read(card);
    assert.doesNotMatch(source, /sm:hover:/, 'a breakpoint is not a pointer query');
    assert.doesNotMatch(source, /hover:-translate-y/);
    assert.doesNotMatch(source, /group-hover:scale-/);
    assert.doesNotMatch(source, /duration-500/, 'the photo zoom was past the 300 ms ceiling');
    // The two hooks the stylesheet drives instead.
    const article = articleTag(source);
    assert.match(article, /\bcard-lift\b/);
    assert.match(source, /img-class="[^"]*\bcard-zoom\b/);
});

test('the lift and the zoom only exist where a real pointer does', async () => {
    const css = await read('resources/css/app.css');
    const at = css.indexOf('.storefront-shell .card-lift {');
    assert.ok(at > 0, 'the rule is scoped to the storefront');
    const query = css.slice(0, at);
    assert.match(query.slice(query.lastIndexOf('@media')), /@media \(hover: hover\) and \(pointer: fine\) \{/);
    const block = css.slice(at, css.indexOf('\n}\n', at));
    // Transform and box-shadow only, on the shared tokens.
    assert.match(block, /transition: transform var\(--dur-ui\) var\(--ease-out\), box-shadow var\(--dur-ui\) var\(--ease-out\);/);
    assert.match(block, /\.card-lift:hover \{ transform: translateY\(-4px\)/);
    assert.match(block, /\.card-lift:hover \.card-zoom \{ transform: scale\(1\.05\); \}/);
    assert.match(block, /\.card-zoom \{ transition: transform var\(--dur-panel\) var\(--ease-out\); \}/);
});

test('the card keeps the shadow and the radius it always had', async () => {
    // Only the hover state moved; a touch shopper must see the same card.
    const source = await read(card);
    const article = articleTag(source);
    for (const kept of ['storefront-product-card', 'rounded-2xl', 'bg-white', 'shadow-card', 'group']) {
        assert.ok(article.includes(kept), kept);
    }
});
