import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';

// ux-motion-3 and ux-motion-8: the cart drawer ran `transition-all` for 500 ms,
// so every add-to-cart waited half a second before the lines could be read, and
// the panels that drop open (the phone search sheet, the header language menu,
// the account action menus) animated scaleY from 0 - which squashes the text and
// icons inside while it runs - and opened on `group-hover`, which a tap latches
// on a touch screen. Transform and opacity only now, on the shared tokens.
const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');
const layouts = 'resources/js/components/layouts/frontend/';

test('the cart drawer fades its backdrop and slides its panel, nothing else', async () => {
    const source = (await read(`${layouts}FrontendCartComponent.vue`)).replace(/<!--[\s\S]*?-->/g, '');
    const head = source.slice(0, source.indexOf('panelReady'));
    assert.doesNotMatch(head, /duration-500/);
    assert.doesNotMatch(head, /transition-all/);
    const [backdrop, panel] = [...head.matchAll(/class="([^"]*)"/g)].map(match => match[1]);
    // The backdrop: opacity only. visibility stays a discrete change
    // (.canvas-active flips it), so the drawer is interactive at once.
    assert.match(backdrop, /\btransition-opacity\b/);
    assert.match(backdrop, /\bduration-ui\b/);
    assert.match(backdrop, /\bease-out-soft\b/);
    assert.match(backdrop, /\binvisible\b/);
    assert.match(backdrop, /\bopacity-0\b/);
    // The panel: transform only, so no layout and no paint of other properties.
    assert.match(panel, /\btransition-transform\b/);
    assert.match(panel, /\bduration-panel\b/);
    assert.match(panel, /\bease-out-soft\b/);
    assert.match(panel, /ltr:translate-x-full/);
    assert.match(panel, /rtl:-translate-x-full/);
});

test('app.css still opens the drawer through the same two hooks', async () => {
    // targetService toggles .canvas-active; the fix must not change that.
    const css = await read('resources/css/app.css');
    assert.match(css, /\.canvas-active \{ @apply !opacity-100 !visible \}/);
    assert.match(css, /\.canvas-active > div \{ @apply !translate-x-0 \}/);
});

test('.sf-pop fades and rises, and holds visibility back on the way out only', async () => {
    const css = await read('resources/css/app.css');
    const at = css.indexOf('.storefront-shell .sf-pop {');
    assert.ok(at > 0, 'the rule is scoped to the storefront, so admin panels are untouched');
    const base = css.slice(at, css.indexOf('}', at));
    assert.match(base, /opacity: 0;/);
    assert.match(base, /transform: translateY\(-8px\);/);
    assert.match(base, /visibility: hidden;/);
    assert.match(base, /transition: opacity var\(--dur-ui\) var\(--ease-out\), transform var\(--dur-ui\) var\(--ease-out\), visibility 0s linear var\(--dur-ui\);/);
    // Opening: no delay at all, or the panel would be unclickable for 200 ms.
    const open = css.slice(css.indexOf('.storefront-shell .sf-pop.search-active'));
    assert.match(open.slice(0, 400), /transition-delay: 0s;/);
    assert.match(open.slice(0, 400), /\.storefront-shell \.group:focus-within > \.sf-pop/);
    // No layout property is animated anywhere in the rule.
    assert.doesNotMatch(base, /height|padding|margin|width/);
});

test('hover opens these panels only where there is a real pointer', async () => {
    const css = await read('resources/css/app.css');
    const at = css.indexOf('.storefront-shell .group:hover > .sf-pop');
    assert.ok(at > 0);
    const before = css.slice(0, at);
    const media = before.lastIndexOf('@media');
    assert.match(before.slice(media), /@media \(hover: hover\) and \(pointer: fine\) \{/);
});

test('every squashing panel of the storefront now uses it', async () => {
    const files = [
        `${layouts}FrontendNavBarComponent.vue`,
        'resources/js/components/frontend/account/address/AddressComponent.vue',
        'resources/js/components/frontend/account/orderHistory/OrderHistoryComponent.vue',
        'resources/js/components/frontend/account/overview/OverviewComponent.vue',
    ];
    for (const file of files) {
        const source = await read(file);
        assert.doesNotMatch(source, /scale-y-0/, file);
        assert.doesNotMatch(source, /group-hover:scale-y-100/, file);
        assert.doesNotMatch(source, /group-focus-within:scale-y-100/, file);
        assert.match(source, /\bsf-pop\b/, file);
    }
    // The phone search sheet is one of them, and keeps the hook JS toggles.
    const header = await read(`${layouts}FrontendNavBarComponent.vue`);
    const form = header.slice(header.indexOf('id="search"'), header.indexOf('searchReady'));
    assert.match(form, /\bsf-pop\b/);
    assert.doesNotMatch(form, /duration-500/);
    assert.match(header, /hideTarget\('search', 'search-active'\)/);
});

// Reviewer: hover now opens these menus only where there is a real pointer, so
// on a phone the ONLY way in is :focus-within - and Safari does not focus a
// <button> when it is tapped (it is the long-standing WebKit behaviour; Chrome
// and Android do). Before this lane a tap latched :hover and opened the menu,
// so the trigger has to put the focus there itself or an iPhone customer can no
// longer reach View / Invoice / Edit on her account pages.
test('the action-menu triggers take focus on tap, so a touch shopper can open them', async () => {
    const files = [
        'resources/js/components/frontend/account/address/AddressComponent.vue',
        'resources/js/components/frontend/account/orderHistory/OrderHistoryComponent.vue',
        'resources/js/components/frontend/account/overview/OverviewComponent.vue',
    ];
    for (const file of files) {
        const source = await read(file);
        const at = source.indexOf('sf-pop');
        assert.ok(at > 0, file);
        // The trigger is the button right before the panel it opens.
        const before = source.slice(0, at);
        const trigger = before.slice(before.lastIndexOf('<button'));
        assert.match(trigger, /@click="\$event\.currentTarget\.focus\(\)"/, `${file}: ${trigger}`);
    }
});
