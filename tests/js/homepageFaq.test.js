import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as renderer from 'vue/server-renderer';

const file = new URL('../../resources/js/components/frontend/home/HomepageFaqComponent.vue', import.meta.url);
const { descriptor } = parse(await fs.readFile(file, 'utf8'));
const script = { exports: {} };
vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs' })).code, {
    module: script, exports: script.exports,
});
const component = script.exports.default;
const compiled = compileTemplate({ filename: file.pathname, id: component.name, source: descriptor.template.content, ssr: true, ssrCssVars: [] });
assert.deepEqual(compiled.errors, []);
const template = { exports: {} };
vm.runInNewContext((await transform(compiled.code, { format: 'cjs' })).code, {
    module: template, exports: template.exports, require: name => name === 'vue' ? Vue : renderer,
});
const rendered = { ...component, ssrRender: template.exports.ssrRender };

async function render(props = {}) {
    return renderer.renderToString(Vue.createSSRApp({ render: () => Vue.h(rendered, props) }));
}

test('the homepage keeps every supplied question and answer in accessible details', async () => {
    const faqs = [
        { question: 'Where can I visit Suglow?', answer: 'See the addresses of our Rangpur stores.' },
        { question: 'Which brands are available?', answer: 'Check our current catalogue.' },
    ];
    const html = await render({ faqs });
    assert.match(html, /aria-labelledby="homepage-faq-heading"/);
    assert.match(html, /<h2[^>]*id="homepage-faq-heading"/);
    assert.equal((html.match(/<details/g) || []).length, 2);
    assert.match(html, /<details[^>]*open/);
    for (const faq of faqs) {
        assert.ok(html.includes(faq.question));
        assert.ok(html.includes(faq.answer));
    }
});

test('the homepage FAQ escapes text instead of treating it as markup', async () => {
    const html = await render({ faqs: [{ question: 'Brands & products?', answer: '<img src=x onerror=alert(1)>' }] });
    assert.ok(html.includes('Brands &amp; products?'));
    assert.ok(html.includes('&lt;img src=x onerror=alert(1)&gt;'));
    assert.ok(!html.includes('<img'));
});

test('missing or empty FAQ data does not render an empty heading', async () => {
    for (const props of [{}, { faqs: [] }, { faqs: null }]) {
        const html = await render(props);
        assert.ok(!html.includes('<section'));
        assert.ok(!html.includes('<h2'));
    }
});
