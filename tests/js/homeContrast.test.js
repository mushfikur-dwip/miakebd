import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import { parse } from '@vue/compiler-sfc';

// Words on the home page have to stand out from what they sit on by 4.5 to 1
// (WCAG AA) - the one thing PageSpeed's Accessibility score marked the home
// page down for (2026-11-11): the "Show More" pills were the rose (#C15246)
// on the cream chip (#FCF7F2), which is 4.32 to 1. The brand tile without a
// logo wore the same pair. On the chip the words are the deep rose
// (primary-dark, 6.4 to 1) now.
//
// The colours are read from where the shop keeps them - the palette in
// app.css, under the names tailwind.config.js gives them - so a palette change
// that makes a label hard to read fails here as well.

const root = new URL('../../', import.meta.url);
const folder = new URL('resources/js/components/frontend/home/', root);
const css = await fs.readFile(new URL('resources/css/app.css', root), 'utf8');
const { default: tailwind } = await import(new URL('tailwind.config.js', root));

// The storefront's palette: the first ":root {" block, "R G B" per variable.
// (":root.admin-theme {" is the admin panel's and never matches this.)
const start = css.indexOf(':root {');
assert.ok(start >= 0, 'the storefront palette is in app.css');
const palette = Object.fromEntries(
    [...css.slice(start, css.indexOf('}', start)).matchAll(/(--[a-z-]+):\s*(\d+ \d+ \d+);/g)]
        .map(([, name, value]) => [name, value.split(' ').map(Number)]),
);

// What a Tailwind colour name paints with: [r, g, b], or nothing for a name
// that is not one of the shop's colours ("text-sm", "bg-cover", "gray-800").
function colour(token) {
    if (token === 'white') return [255, 255, 255];
    if (token === 'black') return [0, 0, 0];
    const value = tailwind.theme.extend.colors[token];
    if (typeof value !== 'string') return undefined;
    const variable = value.match(/^rgb\(var\((--[a-z-]+)\) \/ <alpha-value>\)$/);
    if (variable) return palette[variable[1]];
    const hex = value.match(/^#([0-9a-f]{6})$/i);
    return hex ? [0, 2, 4].map(at => parseInt(hex[1].slice(at, at + 2), 16)) : undefined;
}

const linear = v => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; };
const luminance = ([r, g, b]) => 0.2126 * linear(r) + 0.7152 * linear(g) + 0.0722 * linear(b);
const contrast = (a, b) => { const x = luminance(a), y = luminance(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };

// Every class list in the home page's templates that names both a ground and
// a text colour, as the visitor meets it: at rest, under the pointer (hover:)
// and when the tile around it is under the pointer (group-hover:). A state
// that changes only one of the two keeps the other from rest. A colour with
// an opacity ("bg-primary/90") lets what is behind it through - on the hero
// that is a photograph - so that state is not judged.
const STATES = ['rest', 'hover', 'group-hover'];
const judged = [];

for (const name of (await fs.readdir(folder)).filter(name => name.endsWith('.vue')).sort()) {
    const source = await fs.readFile(new URL(name, folder), 'utf8');
    const template = parse(source).descriptor.template;
    const offset = template.loc.start.offset;

    for (const found of template.content.matchAll(/\bclass="([^"]*)"(\s*>\s*\{\{\s*\$t\('label\.show_more'\)\s*\}\})?/g)) {
        const named = Object.fromEntries(STATES.map(state => [state, {}]));
        for (const part of found[1].split(/\s+/)) {
            const [, state = 'rest', kind, token] = part.match(/^(?:(hover|group-hover):)?(bg|text)-(.+)$/) ?? [];
            if (!kind) continue;
            if (token.includes('/')) named[state].unknown = true;
            else if (colour(token)) named[state][kind] = token;
        }

        const line = source.slice(0, offset + found.index).split('\n').length;
        for (const state of STATES) {
            const here = named[state];
            if (here.unknown || (state !== 'rest' && !here.bg && !here.text)) continue;
            const bg = here.bg ?? named.rest.bg;
            const text = here.text ?? named.rest.text;
            if (!bg || !text) continue;
            judged.push({
                where: `${name}:${line}`, state, pair: `${text} on ${bg}`,
                ratio: Number(contrast(colour(text), colour(bg)).toFixed(2)),
                showMore: Boolean(found[2]),
            });
        }
    }
}

test('the palette says what PageSpeed measured: rose on the cream chip is too faint, deep rose is not', () => {
    assert.equal(Number(contrast(colour('primary'), colour('primary-slate')).toFixed(2)), 4.32);
    assert.ok(contrast(colour('primary-dark'), colour('primary-slate')) >= 4.5);
    assert.ok(contrast(colour('white'), colour('primary')) >= 4.5);
});

test('every "Show More" on the home page is judged, at rest and under the pointer', () => {
    const pills = judged.filter(entry => entry.showMore);
    assert.deepEqual(pills.filter(entry => entry.state === 'rest').map(entry => entry.where.split(':')[0]), [
        'FlashSaleComponent.vue', 'MostPopularComponent.vue', 'ProductBrandComponent.vue',
        'ProductSectionComponent.vue', 'ProductSectionComponent.vue',
    ]);
    assert.equal(pills.filter(entry => entry.state === 'hover').length, 5);
});

test('words on a coloured ground read at 4.5 to 1 in every home section', () => {
    assert.ok(judged.length >= 10, `${judged.length} colour pairs found`);
    assert.deepEqual(
        judged.filter(entry => entry.ratio < 4.5).map(({ where, state, pair, ratio }) => `${where} ${state}: ${pair} is ${ratio} to 1`),
        [],
    );
});
