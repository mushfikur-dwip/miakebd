import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';

// Colour contrast (axe-core, 11 Nov): `text-primary` on `bg-primary-slate` is
// 4.32:1, just under the 4.5:1 that AA asks for normal text. `text-primary-dark`
// on the same background is 6.43:1 and is what the home page already uses, so
// the pair must not come back anywhere in the storefront.
// (components/frontend/home/** has its own test, tests/js/homeContrast.test.js,
//  and belongs to the home-speed release.)
const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');
const dir = new URL('resources/js/components/frontend/', root);

async function vueFiles(from) {
    const out = [];
    for (const entry of await fs.readdir(from, { withFileTypes: true })) {
        const next = new URL(`${entry.name}${entry.isDirectory() ? '/' : ''}`, from);
        if (entry.isDirectory()) out.push(...await vueFiles(next));
        else if (entry.name.endsWith('.vue')) out.push(next);
    }
    return out;
}

// Both colours named inside one class string - the text sits on that very
// background. `hover:`/`group-hover:` variants count: the pair is on screen
// while the pointer rests on the element.
const PAIR = /(?:\b|:)text-primary(?![-\w])/;
const SLATE = /(?:\b|:)bg-primary-slate\b/;

// Every single-line quoted string: a `class="..."` attribute as well as the
// class lists inside a `:class` binding.
function offenders(source) {
    return [...source.matchAll(/(['"])([^'"\n]*)\1/g)]
        .map(match => match[2])
        .filter(value => PAIR.test(value) && SLATE.test(value));
}

test('the primary-on-slate pair is gone from the storefront components', async () => {
    const files = await vueFiles(dir);
    assert.ok(files.length > 40, 'the storefront components were found');
    const bad = [];
    for (const file of files) {
        const relative = path.posix.join('resources/js/components/frontend', file.href.slice(dir.href.length));
        if (relative.includes('/home/')) continue;   // homeContrast.test.js owns those
        for (const value of offenders(await fs.readFile(file, 'utf8'))) bad.push(`${relative}: ${value}`);
    }
    assert.deepEqual(bad, []);
});

test('text-primary-dark is a real utility', async () => {
    const config = await read('tailwind.config.js');
    assert.match(config, /"primary-dark":\s*"rgb\(var\(--primary-dark\)/);
    const css = await read('resources/css/app.css');
    assert.match(css, /--primary-dark:/);
});
