import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';
import { transform } from 'esbuild';
import { parse } from '@vue/compiler-sfc';
import * as Vue from 'vue';

// The storefront palette is taken from the Suglow logo (the live theme logo,
// sampled 2026-10-23): a rose-gold "S" (#CB9787 to #E5AF9F), a gold ring
// (#C69E5F), a blush ground (#EAC4BD) and a dark espresso wordmark (#312820).
// The admin panel keeps the colours it had before.
const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');
const css = await read('resources/css/app.css');

const LOGO = { rose: [203, 151, 135], gold: [198, 158, 95], blush: [234, 196, 189], wordmark: [49, 40, 32] };
const ADMIN = {
    '--primary': '169 97 107', '--primary-light': '249 233 227', '--primary-slate': '253 246 242',
    '--secondary': '31 31 57', '--heading': '31 31 57', '--text': '110 113 145', '--focus': '0 108 192',
    '--muted': '160 163 189', '--line': '217 219 233', '--line-strong': '198 199 207',
    '--cream': '247 247 252', '--cream-deep': '239 240 246',
};

function variables(selector) {
    const start = css.indexOf(`${selector} {`);
    assert.ok(start >= 0, `${selector} block exists`);
    const body = css.slice(start, css.indexOf('}', start));
    return Object.fromEntries([...body.matchAll(/(--[a-z-]+):\s*([^;]+);/g)].map(match => [match[1], match[2].trim()]));
}
const rgb = value => value.split(/\s+/).map(Number);
const linear = v => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; };
const luminance = ([r, g, b]) => 0.2126 * linear(r) + 0.7152 * linear(g) + 0.0722 * linear(b);
const contrast = (a, b) => { const x = luminance(a), y = luminance(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
const hue = ([r, g, b]) => {
    const max = Math.max(r, g, b), min = Math.min(r, g, b), d = max - min;
    let h = max === r ? ((g - b) / d) % 6 : max === g ? (b - r) / d + 2 : (r - g) / d + 4;
    h *= 60;
    return h < 0 ? h + 360 : h;
};
const WHITE = [255, 255, 255];
const storefront = variables(':root');
const admin = variables(':root.admin-theme');

test('the storefront palette is the Suglow logo', () => {
    assert.deepEqual(rgb(storefront['--secondary']), LOGO.wordmark);
    assert.deepEqual(rgb(storefront['--heading']), LOGO.wordmark);
    assert.deepEqual(rgb(storefront['--gold']), LOGO.gold);
    assert.deepEqual(rgb(storefront['--blush']), LOGO.blush);
    // The rose "S", deepened until white text on it is readable: same hue
    // family as the logo, not the old cooler pink.
    const primary = rgb(storefront['--primary']);
    assert.ok(Math.abs(hue(primary) - hue(LOGO.rose)) <= 10, `primary hue ${hue(primary).toFixed(0)} vs logo ${hue(LOGO.rose).toFixed(0)}`);
    assert.ok(luminance(primary) < luminance(LOGO.rose));
    assert.notEqual(storefront['--primary'], ADMIN['--primary']);
    for (const name of ['--primary-light', '--primary-slate', '--cream', '--cream-deep', '--line']) {
        const tone = rgb(storefront[name]);
        assert.ok(tone[0] >= tone[1] && tone[1] >= tone[2], `${name} is a warm tone`);
    }
});

test('palette text colours pass WCAG AA where they carry text', () => {
    const v = name => rgb(storefront[name]);
    assert.ok(contrast(WHITE, v('--primary')) >= 4.5, 'white on primary');
    assert.ok(contrast(WHITE, v('--primary-dark')) >= 4.5, 'white on primary-dark');
    assert.ok(contrast(WHITE, v('--secondary')) >= 4.5, 'white on secondary');
    assert.ok(contrast(v('--heading'), WHITE) >= 4.5, 'heading on white');
    assert.ok(contrast(v('--text'), WHITE) >= 4.5, 'text on white');
    assert.ok(contrast(v('--text'), v('--primary-slate')) >= 4.5, 'text on primary-slate');
    assert.ok(contrast(v('--text'), v('--cream')) >= 4.5, 'text on cream');
    assert.ok(contrast(v('--focus'), WHITE) >= 3, 'focus ring visible on white');
});

test('the admin panel keeps its own colours', () => {
    for (const [name, value] of Object.entries(ADMIN)) {
        assert.equal(admin[name], value, `${name} in admin`);
    }
    for (const name of Object.keys(storefront).filter(name => !name.endsWith('-font'))) {
        assert.ok(name in admin, `${name} is set for the admin as well`);
    }
});

test('Tailwind colour tokens read the palette variables', async () => {
    const { default: config } = await import(new URL('tailwind.config.js', root));
    const colors = config.theme.extend.colors;
    const tokens = {
        text: 'text', paragraph: 'text', heading: 'heading', focus: 'focus', secondary: 'secondary',
        primary: 'primary', 'primary-dark': 'primary-dark', 'primary-light': 'primary-light', 'primary-slate': 'primary-slate',
        muted: 'muted', line: 'line', 'line-strong': 'line-strong', cream: 'cream', 'cream-deep': 'cream-deep', gold: 'gold', blush: 'blush',
    };
    for (const [token, variable] of Object.entries(tokens)) {
        assert.equal(colors[token], `rgb(var(--${variable}) / <alpha-value>)`, token);
    }
    assert.match(config.theme.extend.boxShadow['btn-primary'], /var\(--primary\)/);
});

test('admin pages get the admin palette from the first paint and on navigation', async () => {
    const shell = await read('resources/views/master.blade.php');
    const htmlTag = shell.split('\n').find(line => line.startsWith('<html'));
    assert.ok(htmlTag.includes("@if (request()->is('admin', 'admin/*')) class=\"admin-theme\"@endif"), htmlTag);

    const { descriptor } = parse(await read('resources/js/components/DefaultComponent.vue'));
    const classes = new Set();
    const documentElement = {
        classList: { toggle: (name, on) => { if (on) classes.add(name); else classes.delete(name); } },
        setAttribute() {},
    };
    const module = { exports: {} };
    vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs' })).code, {
        module, exports: module.exports, document: { documentElement },
        require: name => name === 'vue' ? Vue : {},
    });
    const watcher = module.exports.default.watch.theme;
    const run = value => (typeof watcher === 'function' ? watcher : watcher.handler).call({}, value);
    run('backend');
    assert.ok(classes.has('admin-theme'));
    run('loading');
    assert.ok(classes.has('admin-theme'), 'the loading screen keeps what the server chose');
    run('frontend');
    assert.ok(!classes.has('admin-theme'));
    assert.equal(watcher.immediate, true);
});

// The template's navy, bluish greys, indigo and blue, which fought the logo.
const RETIRED = [
    '1F1F39', '6E7191', 'D9DBE9', 'A0A3BD', 'F7F7FC', 'EFF0F6', '8A8CA3', 'F1F1F6', 'F1F2F6', 'F8F8FB', 'ECECF2',
    'F3F4F7', 'F0F1F4', 'E4E5EA', 'E8E9EE', 'C6C7CF', 'C9CAD2', 'D4D5DC', 'F5F5F9', 'F6F6FA', 'FAFAFC', 'F7F8FA',
    '1A1A20', '006CC0', '20548A', 'F4F8FD', 'DCE9F7', '6366F1', '5558E3', 'E0E7FF', 'EEF2FF', '007FE3', 'EEF7FF',
    // The old primary, hard-coded where the variable belongs.
    'A9616B',
];
const retired = new RegExp(`#(?:${RETIRED.join('|')})\\b|rgb\\((?:31 31 57|17 17 34)\\b`, 'i');

async function files(dir) {
    const out = [];
    for (const entry of await fs.readdir(new URL(dir, root), { withFileTypes: true })) {
        const child = `${dir}/${entry.name}`;
        if (entry.isDirectory()) out.push(...await files(child));
        else if (/\.(vue|js)$/.test(entry.name)) out.push(child);
    }
    return out;
}

test('storefront components use the palette, not the template colours', async () => {
    const list = [
        ...await files('resources/js/components/frontend'),
        ...await files('resources/js/components/layouts/frontend'),
        'resources/js/components/DefaultComponent.vue',
    ];
    assert.ok(list.length > 50);
    const offenders = [];
    for (const file of list) {
        const source = await read(file);
        source.split('\n').forEach((line, index) => { if (retired.test(line)) offenders.push(`${file}:${index + 1}: ${line.trim()}`); });
    }
    assert.deepEqual(offenders, []);
});

test('storefront rules in app.css use the palette', () => {
    // Checkout (co-*), the order bridge (ob*), the storefront shell, the
    // footer and the customer order tracker. Admin rules (db-*, chat,
    // installer) are left alone.
    const offenders = [];
    let selector = '';
    for (const [index, line] of css.split('\n').entries()) {
        const open = line.match(/^\s*([^{}@][^{}]*)\{/);
        if (open) selector = open[1];
        const storefrontRule = /\.(co-|ob\b|ob-|storefront-|order-track-|art-|site-footer|footer-)/.test(selector);
        if (storefrontRule && retired.test(line)) offenders.push(`${index + 1}: ${line.trim()}`);
        if (line.includes('}')) selector = '';
    }
    assert.deepEqual(offenders, []);
});
