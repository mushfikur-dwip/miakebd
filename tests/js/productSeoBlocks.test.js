import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as renderer from 'vue/server-renderer';

// ProductSeoBlocks renders the about block, the fact table and the questions
// the product API now sends (ProductSeoContent), instead of parsing the SEO
// description itself.
const file = new URL('../../resources/js/components/frontend/product/ProductSeoBlocks.vue', import.meta.url);
const { descriptor } = parse(await fs.readFile(file, 'utf8'));
const script = { exports: {} };
vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs' })).code, {
    module: script, exports: script.exports, require: () => ({}),
});
const component = script.exports.default;
const compiled = compileTemplate({ filename: file.pathname, id: component.name, source: descriptor.template.content, ssr: true, ssrCssVars: [] });
assert.deepEqual(compiled.errors, []);
const template = { exports: {} };
vm.runInNewContext((await transform(compiled.code, { format: 'cjs' })).code, {
    module: template, exports: template.exports, require: name => name === 'vue' ? Vue : renderer,
});
const rendered = { ...component, ssrRender: template.exports.ssrRender };

// A router-link stand-in: the real router is not needed to see the href.
const RouterLink = {
    props: ['to'],
    setup(props, { slots }) {
        return () => Vue.h('a', { href: typeof props.to === 'string' ? props.to : '#', 'data-router': '1' }, slots.default ? slots.default() : []);
    },
};

async function render(props) {
    const app = Vue.createSSRApp({ render: () => Vue.h(rendered, props) });
    app.component('router-link', RouterLink);
    app.config.globalProperties.$t = key => key;
    return renderer.renderToString(app);
}

const content = {
    name: 'Body lotion',
    about: ['Buy Body lotion in Bangladesh at ৳1,290.', 'Order online with cash on delivery.'],
    facts: [
        { key: 'Brand', value: 'Enchanteur', url: 'https://suglow.com/brand/enchanteur' },
        { key: 'Size', value: '250ml', url: null },
        { key: 'Returns', value: '7 days, free returns', url: 'https://example.org/policy' },
    ],
    faqs: [
        { question: 'What is the price of Body lotion in Bangladesh?', answer: 'Body lotion costs ৳1,290 at Suglow.' },
        { question: 'Is Body lotion in stock?', answer: 'Yes, it is in stock now and ships within a day.' },
    ],
};

test('about, facts and questions render from the API fields', async () => {
    const html = await render(content);
    assert.match(html, /<h2[^>]*>About Body lotion<\/h2>/);
    assert.match(html, /<p[^>]*>Buy Body lotion in Bangladesh at ৳1,290\.<\/p>/);
    assert.match(html, /<dt[^>]*>Brand<\/dt>/);
    assert.match(html, /<a[^>]+href="\/brand\/enchanteur"[^>]*data-router="1"[^>]*>Enchanteur<\/a>/, 'site URLs become in-app links');
    assert.match(html, /<a[^>]+href="https:\/\/example.org\/policy"[^>]*>7 days, free returns<\/a>/, 'other URLs stay plain links');
    assert.match(html, /<dd[^>]*>[\s\S]*?250ml[\s\S]*?<\/dd>/);
    assert.match(html, /<details[^>]*open[^>]*>[\s\S]*What is the price of Body lotion in Bangladesh\?/);
    assert.match(html, /Is Body lotion in stock\?/);
    assert.equal((html.match(/<details/g) || []).length, 2);
});

test('nothing renders when the product has no content', async () => {
    const html = await render({ name: 'Bare', about: [], facts: [], faqs: [] });
    assert.ok(!html.includes('<section'), html);
    assert.ok(!html.includes('<h2'), html);
});

test('a missing prop is treated as empty rather than breaking the page', async () => {
    const html = await render({ name: 'Bare' });
    assert.ok(!html.includes('<h2'), html);
});
