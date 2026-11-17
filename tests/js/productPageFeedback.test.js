import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';

// ux-motion-1: the product page is the highest-intent Add to Cart on the site
// and the one place a variation and a quantity were chosen, yet it answered a
// tap with nothing under the thumb - the only confirmation was a toast in the
// top-right corner, far from where the thumb is on a 360px phone. The product
// CARD already had the whole confirmation (green fill, a tick that draws
// itself, "Added"); the page now shows the same one.
const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');
const page = 'resources/js/components/frontend/product/ProductDetailsComponent.vue';
const card = 'resources/js/components/frontend/components/ProductListComponent.vue';

test('the page button turns into the Added state, exactly as the card does', async () => {
    const source = await read(page);
    const row = source.slice(source.indexOf('<div :ref="watchCartButtons"'), source.indexOf('</div>', source.indexOf('button.buy_now')));
    assert.match(row, /added \? 'bg-success text-white'/, 'the same green fill as the card');
    assert.match(row, /<template v-if="added">/);
    assert.match(row, /cart-btn-tick/, 'the same self-drawing tick');
    assert.match(row, /\$t\('label\.added'\)/);
    // The label is announced, not only drawn.
    assert.match(row, /:aria-label="added \? \$t\('label\.added'\)/);
    // The colours may no longer be hard-wired in the static class list, or the
    // green would never show.
    const addButton = row.slice(0, row.indexOf('</button>'));
    assert.doesNotMatch(addButton, /\sclass="[^"]*bg-primary-light/);
    assert.doesNotMatch(addButton, /\sclass="[^"]*text-primary-dark/);
});

test('the state is set on success only, and cleared again', async () => {
    const source = await read(page);
    assert.match(source, /\n            added: false,/, 'added in data()');
    assert.match(source, /\n            addedTimer: null,/);
    // Set where the toast is raised: the success path of addToCart that stays
    // on the page (Buy Now navigates away instead).
    const success = source.slice(source.indexOf("alertService.success(this.$t('message.add_to_cart'))"));
    assert.match(success.slice(0, 400), /this\.added = true;/);
    assert.match(source, /clearTimeout\(this\.addedTimer\)/);
    // Not left running when the shopper leaves the page.
    const unmount = source.slice(source.indexOf('beforeUnmount()'), source.indexOf('methods: {'));
    assert.match(unmount, /clearTimeout\(this\.addedTimer\)/);
});

test('the tick is defined once, in app.css, for both the card and the page', async () => {
    const css = await read('resources/css/app.css');
    assert.match(css, /\.cart-btn-tick path \{/);
    assert.match(css, /@keyframes cart-tick/);
    // Gone from the card's scoped block, or the page would have no tick while
    // the card had two definitions of it.
    const source = await read(card);
    const scoped = source.slice(source.indexOf('<style scoped>'));
    assert.doesNotMatch(scoped, /\.cart-btn-tick path \{/);
    assert.doesNotMatch(scoped, /@keyframes cart-tick/);
    // The card still asks for it in its markup.
    assert.match(source, /class="cart-btn-tick/);
});
