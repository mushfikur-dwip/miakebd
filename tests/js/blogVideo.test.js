import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as renderer from 'vue/server-renderer';
import * as helpers from '../../resources/js/services/blogVideo.js';

const empty = { render: () => null };
async function load(name, children = {}) {
    const path = new URL(`../../resources/js/components/${name}`, import.meta.url);
    const { descriptor } = parse(await fs.readFile(path, 'utf8'));
    const script = await transform(descriptor.script.content, { format: 'cjs' });
    const module = { exports: {} };
    vm.runInNewContext(script.code, {
        module, exports: module.exports, URL, FormData, window: { location: { origin: 'https://suglow.com' } },
        require: name => name.endsWith('/blogVideo.js') ? helpers : (name === 'vue' ? Vue : {
            default: empty, ACTIVE: 5, INACTIVE: 10, successFlip() {}, useHead() {},
        }),
    });
    const component = module.exports.default;
    const compiled = compileTemplate({ filename: path.pathname, source: descriptor.template.content, id: component.name, ssr: true, ssrCssVars: [] });
    assert.deepEqual(compiled.errors, []);
    const template = { exports: {} };
    vm.runInNewContext((await transform(compiled.code, { format: 'cjs' })).code, {
        module: template, exports: template.exports,
        require: name => name === 'vue' ? Vue : renderer,
    });
    return {
        ...component,
        components: Object.fromEntries(Object.keys(component.components || {}).map(key => [key, children[key] || empty])),
        ssrRender: template.exports.ssrRender,
    };
}

const player = await load('frontend/blog/BlogVideoEmbed.vue');
const editor = await load('admin/blog/BlogVideoEditor.vue', { BlogVideoEmbed: player });
const form = await load('admin/blog/BlogCreateComponent.vue');
const details = await load('frontend/blog/BlogDetailsComponent.vue', { BlogVideoEmbed: player });
const translate = (key, values = {}) => key === 'blog_video.watch_on' ? `Watch on ${values.provider}` : key;
const video = helpers.previewBlogVideo({ url: 'https://youtu.be/M7lc1UVf-VE', title: 'Routine', transcript: '<script>alert(1)</script>\nমুখ ধোয়ার নিয়ম' });

async function render(component, props = {}, globals = {}) {
    const app = Vue.createSSRApp({ render: () => Vue.h(component, props) });
    app.config.globalProperties.$t = translate;
    Object.assign(app.config.globalProperties, globals);
    app.component('router-link', { props: ['to'], template: '<a><slot /></a>' });
    return renderer.renderToString(app);
}

test('preview accepts all three providers, Shorts, portrait and explicit landscape overrides', () => {
    const cases = [
        ['https://youtu.be/M7lc1UVf-VE?si=test', 'auto', '16:9', 'youtube-nocookie.com'],
        ['https://www.youtube.com/shorts/M7lc1UVf-VE', 'auto', '9:16', 'youtube-nocookie.com'],
        ['https://www.youtube.com/live/M7lc1UVf-VE', '4:3', '4:3', 'youtube-nocookie.com'],
        ['https://www.facebook.com/reel/1234567890/', 'auto', '9:16', 'facebook.com'],
        ['https://www.facebook.com/page/videos/1234567890/', 'auto', '16:9', 'facebook.com'],
        ['https://www.tiktok.com/@demo/video/6718335390845095173', '16:9', '16:9', 'tiktok.com'],
        ['https://www.tiktok.com/player/v1/6718335390845095173', '1080:1920', '1080:1920', 'tiktok.com'],
    ];
    for (const [url, aspect_ratio, expected, host] of cases) {
        const result = helpers.previewBlogVideo({ url, aspect_ratio });
        assert.ok(result, url);
        assert.equal(result.aspect_ratio, expected);
        assert.ok(new URL(result.embed_url).hostname.endsWith(host));
    }
});

test('preview never renders untrusted hosts, script URLs or arbitrary embed markup', () => {
    for (const url of [
        'javascript:alert(1)', '<iframe src="https://youtube.com/embed/M7lc1UVf-VE"></iframe>',
        'https://youtube.com.evil.com/watch?v=M7lc1UVf-VE', 'https://youtube.com@evil.com/watch?v=M7lc1UVf-VE',
        'http://youtube.com/watch?v=M7lc1UVf-VE', 'https://youtube.com:444/watch?v=M7lc1UVf-VE',
        'https://www.facebook.com/plugins/video.php?href=https%3A%2F%2Fevil.com',
        'https://vm.tiktok.com/short', 'https://facebook.com/share/v/opaque/',
    ]) assert.equal(helpers.previewBlogVideo({ url }), null, url);
    for (const aspect_ratio of ['0:16', '-9:16', '9:0', '10001:5', '1:100', '9:16;color:red', 'NaN:9']) {
        assert.equal(helpers.previewBlogVideo({ url: video.url, aspect_ratio }), null);
    }
});

test('portrait, landscape, square and custom players preserve shape without fixed page width', async () => {
    for (const [aspect_ratio, expected] of [['9:16', '9 / 16'], ['16:9', '16 / 9'], ['1:1', '1 / 1'], ['4:5', '4 / 5'], ['1080:1920', '1080 / 1920']]) {
        const html = await render(player, { video: { ...video, aspect_ratio } });
        assert.ok(html.includes(`aspect-ratio:${expected}`), html);
        assert.ok(html.includes('loading="lazy"'));
        assert.ok(html.includes('allowfullscreen'));
        assert.ok(html.includes('referrerpolicy="strict-origin-when-cross-origin"'));
        assert.ok(html.includes('Watch on YouTube'));
        assert.ok(html.includes('&lt;script&gt;alert(1)&lt;/script&gt;'));
        assert.ok(!html.includes('<script>alert(1)</script>'));
        const style = helpers.videoFrameStyle(aspect_ratio);
        const parsed = helpers.parseVideoRatio(aspect_ratio);
        for (const containerWidth of [280, 320, 390, 768, 1200]) {
            const actualWidth = Math.min(containerWidth, Number.parseFloat(style.maxWidth));
            assert.ok(actualWidth <= containerWidth);
            assert.ok(actualWidth / parsed.ratio <= 721);
        }
    }
});

test('editor can add, edit, remove and clear videos without mutating existing values', () => {
    let current = [];
    const ctx = { ...editor.methods, opened: {}, get modelValue() { return current; }, $emit: (_, value) => { current = value; } };
    ctx.add();
    ctx.change(0, 'url', video.url);
    ctx.chooseRatio(0, '9:16');
    const first = current[0];
    ctx.change(0, 'aspect_ratio', '1080:1920');
    assert.equal(first.aspect_ratio, '9:16');
    assert.equal(ctx.ratioChoice(current[0]), 'custom');
    assert.equal(current[0].aspect_ratio, '1080:1920');
    ctx.togglePreview(0, true);
    ctx.change(0, 'aspect_ratio', '');
    assert.equal(ctx.ratioChoice(current[0]), 'custom');
    assert.equal(ctx.opened[0], false);
    for (let n = 0; n < 12; n++) ctx.add();
    assert.equal(current.length, 10);
    while (current.length) ctx.remove(0);
    assert.equal(current.length, 0);
});

test('editor explains short links and renders nested validation errors with custom ratio input', async () => {
    const html = await render(editor, {
        modelValue: [{ ...helpers.emptyBlogVideo(), url: 'https://vm.tiktok.com/short', aspect_ratio: '1080:1920' }],
        errors: { 'videos.0.url': ['Please copy the full video URL.'] },
    });
    assert.ok(html.includes('Please copy the full video URL.'));
    assert.ok(html.includes('blog_video.full_url_hint'));
    assert.ok(html.includes('value="1080:1920"'));
    assert.ok(!html.includes('<iframe'));
});

test('admin loads saved videos and sends multipart JSON on edit including explicit removal', async () => {
    let sent;
    const post = { id: 7, title: 'Saved post', videos: [{ ...helpers.emptyBlogVideo(), url: video.url, aspect_ratio: '9:16' }] };
    const ctx = {
        ...form.data(), ...form.methods, isEditing: true, $route: { params: { id: 7 } },
        $t: translate, $router: { push() {} },
        $store: { dispatch(action, payload) {
            if (action === 'blogPost/show') return Promise.resolve({ data: { data: post } });
            if (action === 'blogPost/save') sent = payload.form;
            return Promise.resolve();
        } },
    };
    ctx.loadPost();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(ctx.form.videos[0].aspect_ratio, '9:16');
    ctx.save();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(JSON.parse(sent.get('videos'))[0].url, video.url);
    ctx.form.videos = [];
    ctx.save();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(sent.get('videos'), '[]');
});

test('public article shows videos and transcripts above the original article body', async () => {
    const html = await render(details, {}, {
        $store: { getters: { 'frontendBlog/show': { id: 1, title: 'Demo article', content: '<p>Article body</p>', videos: [video, { ...video, aspect_ratio: '9:16' }] }, 'frontendBlog/related': [] } },
    });
    assert.equal((html.match(/<iframe/g) || []).length, 2);
    assert.ok(html.includes('id="video-1"') && html.includes('id="video-2"'));
    assert.ok(html.indexOf('মুখ ধোয়ার নিয়ম') < html.indexOf('Article body'));
});
