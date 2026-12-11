import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import { loadVueComponent } from './helpers/loadVueComponent.js';

// ux-motion-10: saving a product popped the heart on the listing card (a scoped
// rule inside ProductListComponent) but not on the product page, where the glyph
// just swapped and read as a rendering glitch. One definition in app.css now,
// bound in both places.
// ux-motion-11: the search suggestion rows tweened `hover:px-2` through
// `transition-all`, so every hovered row relayouted for 300 ms and - being
// `text-ellipsis` - visibly re-clipped its label. Transform instead.
const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');
const card = 'resources/js/components/frontend/components/ProductListComponent.vue';
const page = 'resources/js/components/frontend/product/ProductDetailsComponent.vue';
const navbar = 'resources/js/components/layouts/frontend/FrontendNavBarComponent.vue';

test('the heart pop is defined once, in app.css, transform only', async () => {
    const css = await read('resources/css/app.css');
    assert.match(css, /\.heart-pop \{\s*animation: heart-pop/);
    const frames = css.slice(css.indexOf('@keyframes heart-pop'));
    const block = frames.slice(0, frames.indexOf('\n}'));
    assert.match(block, /transform: scale\(1\.35\)/);
    assert.doesNotMatch(block, /height|width|padding|margin|top|left/);
    // The card's scoped copy is gone, so the winner cannot depend on the order
    // the styles are injected in.
    const source = await read(card);
    const scoped = (await read(card)).slice(source.indexOf('<style scoped>')).replace(/\/\*[\s\S]*?\*\//g, '');
    assert.doesNotMatch(scoped, /@keyframes heart-pop/);
    assert.doesNotMatch(scoped, /animation: heart-pop/);
    // ... while the card's markup still asks for the same class.
    assert.match(source, /popped === product\.id \? 'heart-pop' : ''/);
});

test('the product page binds the same pop on its favourite button', async () => {
    const source = await read(page);
    const at = source.indexOf('$t(\'button.favorite\')');
    assert.ok(at > 0, 'the favourite button is still there');
    const button = source.slice(at, at + 800);
    assert.match(button, /popped \? 'heart-pop' : ''/);
    // The glyph pops; the button's own box keeps its colour transition only.
    assert.match(button, /lab-fill-heart/);
});

test('the product page pops when a product is saved and not when it is removed', async () => {
    const component = await loadVueComponent(new URL(`../../${page}`, import.meta.url));
    const product = { id: 7, wishlist: false, name: 'Serum' };
    const context = {
        ...component.data(),
        ...component.methods,
        product,
        $store: { dispatch: () => Promise.resolve() },
    };
    assert.equal(context.popped, false, 'nothing pops before a tap');

    context.wishlist(true);
    assert.equal(context.popped, true, 'saving pops the heart');

    const removing = { ...context, popped: false };
    removing.wishlist(false);
    assert.equal(removing.popped, false, 'un-saving does not pop');

    clearTimeout(context.popTimer);
});

test('the search suggestion rows move with a transform, not with padding', async () => {
    const source = await read(navbar);
    const row = [...source.matchAll(/class="py-1[^"]*"/g)].map(match => match[0]);
    assert.equal(row.length, 1, 'the one suggestion row');
    assert.match(row[0], /\bhover:translate-x-1\b/);
    assert.match(row[0], /\btransition-transform\b/);
    assert.match(row[0], /\bduration-ui\b/);
    assert.doesNotMatch(row[0], /transition-all/);
    // No layout property may be hovered anywhere in the storefront layouts.
    for (const file of await fs.readdir(new URL('resources/js/components/layouts/frontend/', root))) {
        const layout = await read(`resources/js/components/layouts/frontend/${file}`);
        assert.doesNotMatch(layout, /hover:p[xytblr]?-/, file);
    }
});
