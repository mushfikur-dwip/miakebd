import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import { parse } from '@vue/compiler-sfc';

// The wide banner under the hero (2026-11-03): shown whole on every screen.
// A 300px strip with a centre crop cut the top and bottom off 1689x600
// artwork - the pre-winter banner lost its badge and its 80% seal.

const source = await fs.readFile(new URL('../../resources/js/components/frontend/home/HomeBannerComponent.vue', import.meta.url), 'utf8');
const template = parse(source).descriptor.template.content;
const wide = template.match(/<img\b[^>]*banner\.image[^>]*>/s)?.[0] ?? '';

test('the wide banner is not cropped on any screen', () => {
    assert.ok(wide, 'the wide banner image is in the template');
    assert.doesNotMatch(wide, /max-h-|object-cover/);
});

test('its 1689x600 box is held before the lazy image arrives, so the page does not jump', () => {
    assert.match(wide, /width="1689"/);
    assert.match(wide, /height="600"/);
    assert.match(wide, /\bh-auto\b/);
});
