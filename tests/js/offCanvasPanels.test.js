import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import { parse } from '@vue/compiler-sfc';

// The storefront's off-canvas panels render their contents only once needed
// (services/whenPanelNeeded.js). targetService.showTarget finds a panel by id
// and slides in its first child, so those two elements must stay rendered from
// the start; only what is inside the sliding box waits.
const ELEMENT = 1;
const elements = (node) => (node.children || []).filter((child) => child.type === ELEMENT);
const prop = (node, name) => node.props.find((p) => p.name === name || p.arg?.content === name);
const vIf = (node) => node.props.find((p) => p.type === 7 && p.name === 'if');

function findById(node, id) {
    if (node.type === ELEMENT && prop(node, 'id')?.value?.content === id) return node;
    for (const child of node.children || []) {
        const found = findById(child, id);
        if (found) return found;
    }
    return null;
}

async function template(file) {
    const source = await fs.readFile(new URL('../../resources/js/components/layouts/frontend/' + file, import.meta.url), 'utf8');
    const { descriptor, errors } = parse(source);
    assert.deepEqual(errors, []);
    return { ast: descriptor.template.ast, script: descriptor.script.content };
}

const panels = [
    ['FrontendCartComponent.vue', 'cart-canvas'],
    ['FrontendMobileSideBarComponent.vue', 'mobile-sidebar-canvas'],
    ['FrontendMobileCategoryComponent.vue', 'mobile-category-canvas'],
    ['FrontendMobileAccountComponent.vue', 'mobile-profile-canvas'],
];

for (const [file, id] of panels) {
    test(`${id}: the panel and its sliding box are always there, the contents wait for panelReady`, async () => {
        const { ast, script } = await template(file);
        const roots = elements(ast);
        assert.equal(roots.length, 1, 'one root element, so lazyPanel can watch this.$el');
        const [panel] = roots;
        assert.equal(prop(panel, 'id')?.value?.content, id);
        assert.equal(vIf(panel), undefined);

        const [box, ...rest] = elements(panel);
        assert.equal(rest.length, 0);
        assert.equal(vIf(box), undefined, 'the sliding box must exist before the first open, or it has nothing to slide from');

        const inside = elements(box);
        assert.equal(inside.length, 1);
        assert.equal(inside[0].tag, 'template');
        assert.equal(vIf(inside[0])?.exp?.content, 'panelReady');

        assert.match(script, /import lazyPanel from "\.\.\/\.\.\/\.\.\/composables\/lazyPanel";/);
        assert.match(script, /mixins: \[lazyPanel\]/);
    });
}

test('search sheet: the form is always there, its contents wait for searchReady', async () => {
    const { ast, script } = await template('FrontendNavBarComponent.vue');
    const form = findById(ast, 'search');
    assert.ok(form);
    assert.equal(vIf(form), undefined);
    assert.equal(prop(form, 'ref')?.value?.content, 'searchForm');

    const inside = elements(form);
    assert.equal(inside.length, 1);
    assert.equal(inside[0].tag, 'template');
    assert.equal(vIf(inside[0])?.exp?.content, 'searchReady');

    assert.match(script, /whenPanelNeeded\(this\.\$refs\.searchForm, 'search-active'/);
    // Opening renders it straight away, so the input exists when focused.
    assert.match(script, /this\.searchOpen = true;[\s\S]{0,120}this\.searchReady = true;[\s\S]{0,40}this\.\$nextTick\(\(\) => this\.\$refs\.mobileSearchInput\?\.focus\(\)\)/);
});
