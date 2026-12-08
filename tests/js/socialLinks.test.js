import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as renderer from 'vue/server-renderer';

// The shop's social profiles (Admin -> Settings -> Social Media) shown as
// round icons at the top-right of the header, as on the owner's reference,
// and with the same component in the footer and the phone menu.
const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');
const file = 'resources/js/components/frontend/components/SocialLinksComponent.vue';
const { descriptor } = parse(await read(file));

const script = { exports: {} };
vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs' })).code, { module: script, exports: script.exports, require: () => ({}) });
const component = script.exports.default;
const compiled = compileTemplate({ filename: file, id: 'social', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
assert.deepEqual(compiled.errors, []);
const template = { exports: {} };
vm.runInNewContext((await transform(compiled.code, { format: 'cjs' })).code, { module: template, exports: template.exports, require: name => name === 'vue' ? Vue : renderer });

async function render(props) {
    const app = Vue.createSSRApp({ ...component, ssrRender: template.exports.ssrRender }, props);
    return renderer.renderToString(app);
}

const ALL = {
    social_media_facebook: 'https://www.facebook.com/share/1Ng2pYXPBw/',
    social_media_instagram: 'https://www.instagram.com/suglow',
    social_media_youtube: 'https://www.youtube.com/@suglow01',
    social_media_tiktok: 'https://www.tiktok.com/@suglow',
    social_media_twitter: 'https://x.com/suglow',
};

test('every saved profile opens in a new tab, in a fixed order', async () => {
    const html = await render({ setting: ALL, linkClass: 'icon-link' });
    const links = [...html.matchAll(/<a\b([^>]*)>/g)].map(match => match[1]);
    assert.deepEqual(links.map(attrs => attrs.match(/aria-label="([^"]*)"/)[1]), ['Facebook', 'Instagram', 'YouTube', 'TikTok', 'X']);
    for (const attrs of links) {
        assert.match(attrs, /target="_blank"/);
        assert.match(attrs, /rel="noopener noreferrer"/);
        assert.match(attrs, /class="icon-link"/);
    }
    assert.match(html, /href="https:\/\/www\.tiktok\.com\/@suglow"[^>]*>\s*<svg/);
});

test('only real links are shown, and nothing at all when none are saved', async () => {
    const html = await render({ setting: { social_media_facebook: ALL.social_media_facebook, social_media_youtube: ALL.social_media_youtube, social_media_instagram: null, social_media_tiktok: '@suglow', social_media_twitter: ' ' } });
    assert.deepEqual([...html.matchAll(/aria-label="([^"]*)" title/g)].map(match => match[1]), ['Facebook', 'YouTube']);
    assert.equal((await render({ setting: {} })).replace(/<!--[sS]*?-->/g, ''), '');
});

test('the icons exist in the icon font, and TikTok draws its own', async () => {
    const font = await read('public/themes/default/fonts/iconly/iconly.css');
    const icons = descriptor.script.content.match(/\blab-[a-z-]+/g);
    assert.deepEqual([...new Set(icons)].sort(), ['lab-fill-facebook', 'lab-fill-instagram', 'lab-fill-x', 'lab-fill-youtube']);
    for (const icon of icons) assert.ok(font.includes(`.${icon}:before`), icon);
});

test('the header shows them at its top-right corner on desktop', async () => {
    const header = await read('resources/js/components/layouts/frontend/FrontendNavBarComponent.vue');
    const row = header.slice(header.indexOf('storefront-header-row'), header.indexOf('</header>'));
    // The LAST one: the phone header carries its own compact cluster
    // earlier in the row (see the test below).
    const at = row.lastIndexOf('<SocialLinksComponent');
    assert.ok(at > 0, 'social links in the header row');
    assert.ok(at > row.indexOf('<!-- Card Button End -->'), 'after the cart: the right-hand end of the row');
    assert.match(row.slice(at, row.indexOf('/>', at)), /hidden lg:flex/);
    assert.match(header, /import SocialLinksComponent from/);
});

test('the phone header clusters tap-to-call and the first profiles beside search', async () => {
    const header = await read('resources/js/components/layouts/frontend/FrontendNavBarComponent.vue');
    const cluster = header.slice(header.indexOf('storefront-header-quick'), header.indexOf('Logo & Mobile Responsive End'));
    assert.match(cluster, /:href="helplineDial"/, 'a tap dials the 24/7 number');
    // lab-line-call has no glyph in the icon font; -calling is the real one.
    assert.match(cluster, /lab-line-call-calling/);
    assert.match(cluster, /<SocialLinksComponent/);
    assert.match(cluster, /ref="mobileSearchButton"/, 'search stays in the cluster');
    // At most two profiles beside search, or a 360px header overflows.
    const css = await read('resources/css/app.css');
    assert.match(css, /\.storefront-header-quick nav a:nth-child\(n\+3\) \{ display: none; \}/);
});

test('the footer and the phone menu use the same links, TikTok included', async () => {
    for (const layout of ['FrontendFooterComponent', 'FrontendMobileSideBarComponent']) {
        const source = await read(`resources/js/components/layouts/frontend/${layout}.vue`);
        assert.match(source, /<SocialLinksComponent\b/, layout);
        assert.doesNotMatch(source, /setting\.social_media_/, `${layout} has no hand-made social links left`);
    }
});

test('the owner can enter the TikTok link in admin settings', async () => {
    const form = await read('resources/js/components/admin/settings/SocialMedia/SocialMediaComponent.vue');
    assert.match(form, /v-model="form\.social_media_tiktok"/);
    assert.match(form, /social_media_tiktok: res\.data\.data\.social_media_tiktok/);
    for (const language of ['en', 'bn', 'ar']) {
        const strings = JSON.parse(await read(`resources/js/languages/${language}.json`));
        assert.ok(strings.label.tiktok, `label.tiktok in ${language}`);
    }
});
