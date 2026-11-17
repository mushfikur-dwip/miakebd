import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';

// ux-motion-12: `cart-btn` and `buy-btn` were names in the markup with no rule
// anywhere behind them, so every copy of the pair re-stated its own geometry -
// 40px pills on the card, 48px 12px-radius buttons on the product page, 44px
// 12px-radius ones in the sticky bar, and three different disabled styles. The
// hooks now carry the shape; each copy sets only its palette and its text size.
const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');
const card = 'resources/js/components/frontend/components/ProductListComponent.vue';
const page = 'resources/js/components/frontend/product/ProductDetailsComponent.vue';

// Every class list that names one of the two hooks (static attribute only).
// (?![-\w]) so the tick's own class, .cart-btn-tick, is not mistaken for one.
const pairs = source => [...source.matchAll(/\sclass="([^"]*\b(?:cart-btn|buy-btn)(?![-\w])[^"]*)"/g)].map(match => match[1]);

test('app.css gives the two hooks a real shape', async () => {
    const css = await read('resources/css/app.css');
    const at = css.indexOf('.storefront-shell :is(.cart-btn, .buy-btn) {');
    assert.ok(at > 0, 'scoped to the storefront, so admin buttons are untouched');
    const block = css.slice(at, css.indexOf('\n}', at));
    assert.match(block, /min-height: 44px;/, 'the phone tap-target floor');
    assert.match(block, /border-radius: 999px;/);
    assert.match(block, /width: 100%;/);
    assert.match(block, /font-weight: 700;/);
    assert.match(block, /transform var\(--dur-press\) var\(--ease-out\)/);
    // Press feedback and one disabled style for every copy.
    assert.match(css.slice(at), /:is\(\.cart-btn, \.buy-btn\):active:not\(:disabled\) \{ transform: scale\(0\.98\); \}/);
    assert.match(css.slice(at), /:is\(\.cart-btn, \.buy-btn\):disabled \{[^}]*opacity: \.5;[^}]*cursor: not-allowed;/s);
});

test('no copy restates height, radius, press or disabled any more', async () => {
    for (const file of [card, page]) {
        const lists = pairs(await read(file));
        assert.ok(lists.length >= 4, `${file}: both copies of the pair`);
        for (const list of lists) {
            assert.doesNotMatch(list, /\bh-\d+\b/, list);
            assert.doesNotMatch(list, /\brounded-\w+\b/, list);
            assert.doesNotMatch(list, /\bactive:scale-/, list);
            assert.doesNotMatch(list, /\bdisabled:/, list);
            assert.doesNotMatch(list, /\bw-full\b/, list);
            assert.doesNotMatch(list, /\bfont-bold\b/, list);
        }
    }
});

test('the palette of each copy is untouched', async () => {
    const cardLists = pairs(await read(card)).join(' ');
    assert.match(cardLists, /bg-primary-light/);
    assert.match(cardLists, /hover:bg-primary\b/);
    assert.match(cardLists, /bg-primary text-white/);
    assert.match(cardLists, /hover:shadow-btn-primary/);
    const pageSource = await read(page);
    // The page's Add to Cart carries its colours in :class (the Added state).
    assert.match(pageSource, /added \? 'bg-success text-white' : 'bg-primary-light text-primary-dark/);
    assert.match(pairs(pageSource).join(' '), /bg-primary text-white/);
    assert.match(pairs(pageSource).join(' '), /shadow-btn-primary/);
});

test('the sticky bar is the third copy and uses the same hooks', async () => {
    const source = await read(page);
    const bar = source.slice(source.indexOf('w-[248px]'));
    assert.match(bar.slice(0, 1200), /class="cart-btn/);
    assert.match(bar.slice(0, 1200), /class="buy-btn/);
});

test('the out-of-stock button keeps the card rows the same height', async () => {
    // It is not one of the pair (a disabled 50% opacity would fade its label),
    // but it stands where they stand, so it has to be as tall.
    const source = await read(card);
    const stockOut = source.slice(source.indexOf('<button v-if="isStockOut(product)" type="button" disabled'));
    assert.match(stockOut.slice(0, 400), /\bh-11\b/);
});
