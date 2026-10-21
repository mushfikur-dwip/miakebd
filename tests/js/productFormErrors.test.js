import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as renderer from 'vue/server-renderer';
import * as errors from '../../resources/js/services/productFormErrors.js';

const file = new URL('../../resources/js/components/admin/products/ProductCreateComponent.vue', import.meta.url);
const { descriptor } = parse(await fs.readFile(file, 'utf8'));
const options = { exports: {} };
const closed = [];
vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs' })).code, {
    module: options, exports: options.exports,
    require(name) {
        if (name.endsWith('/productFormErrors.js')) return errors;
        if (name.endsWith('/canvas')) return { useCanvas: () => ({ closeCanvas: name => closed.push(name) }) };
        if (name.endsWith('/alertService')) return { successFlip() {} };
        return { ACTIVE: 5, INACTIVE: 10, YES: 5, NO: 10, ENABLE: 5, DISABLE: 10 };
    },
});
const component = options.exports.default;
const compiled = compileTemplate({ filename: file.pathname, id: component.name, source: descriptor.template.content, ssr: true, ssrCssVars: [] });
assert.deepEqual(compiled.errors, []);
const template = { exports: {} };
vm.runInNewContext((await transform(compiled.code, { format: 'cjs' })).code, {
    module: template, exports: template.exports,
    require: name => name === 'vue' ? Vue : renderer,
});
const empty = { render: () => null };
const rendered = { ...component, ssrRender: template.exports.ssrRender,
    components: Object.fromEntries(Object.keys(component.components).map(name => [name, empty])) };

function context(dispatch) {
    const props = { form: { name: 'Saved data', sku: '00123456789012345678', convertTags: [], description: '<p>Keep this description</p>' } };
    const notices = [];
    const ctx = {
        ...component.data.call({ $t: key => key }), ...component.methods,
        props, $props: { props }, $t: key => key,
        $store: { getters: { 'product/temp': { temp_id: null } }, dispatch },
        $nextTick: callback => Promise.resolve().then(callback),
        $refs: { errorSummary: { focus: () => notices.push('focus'), scrollIntoView: () => notices.push('scroll') } },
        getSku() {},
    };
    Object.defineProperty(ctx, 'errorItems', { get: () => component.computed.errorItems.call(ctx) });
    return { ctx, notices, initialForm: props.form };
}

test('422 field errors stay visible and keep the complete unsaved product', async () => {
    const error = { response: { status: 422, data: { message: 'The given data was invalid.', errors: {
        sku: ['The sku has already been taken.'], 'tax_id.0': ['The selected tax is invalid.'],
    } } } };
    const { ctx, notices, initialForm } = context(() => Promise.reject(error));
    await ctx.save();
    assert.equal(ctx.props.form, initialForm);
    assert.equal(ctx.props.form.description, '<p>Keep this description</p>');
    assert.equal(ctx.errorItems.length, 2);
    assert.deepEqual(notices, ['focus', 'scroll']);
    assert.equal(ctx.saving, false);
    assert.equal(ctx.loading.isActive, false);
});

test('server failures without fields and network errors get a persistent message', async () => {
    const { ctx } = context(() => Promise.reject({ response: { status: 422, data: { message: 'Barcode could not be written.' } } }));
    await ctx.save();
    assert.equal(ctx.saveError, 'Barcode could not be written.');
    ctx.$store.dispatch = () => Promise.reject(new Error('Network Error'));
    await ctx.save();
    assert.equal(ctx.saveError, 'message.something_went_wrong');
    assert.equal(ctx.errorItems.length, 0);
    assert.equal(ctx.saving, false);
});

test('repeated clicks send only one product request and corrected retry succeeds', async () => {
    let reject, count = 0;
    const { ctx } = context(() => { count++; return new Promise((resolve, fail) => { reject = fail; }); });
    const saving = ctx.save();
    assert.equal(ctx.saving, true);
    ctx.loading.isActive = false; // A pending dropdown request finishes during save.
    assert.equal(component.computed.displayLoading.call(ctx).isActive, true);
    const pendingForm = ctx.props.form;
    ctx.reset();
    assert.equal(ctx.props.form, pendingForm);
    await ctx.save();
    assert.equal(count, 1);
    reject({ response: { data: { message: 'Choose a brand', errors: { product_brand_id: ['Choose a brand'] } } } });
    await saving;
    ctx.$store.dispatch = () => { count++; return Promise.resolve({ data: { data: { id: 1 } } }); };
    ctx.props.form.product_brand_id = 1;
    await ctx.save();
    assert.equal(count, 2);
    assert.equal(ctx.saveError, '');
    assert.equal(ctx.errorItems.length, 0);
    assert.equal(ctx.props.form.name, '');
    assert.ok(closed.includes('sidebar'));
});

test('unexpected error payloads cannot throw inside the error handler', () => {
    for (const input of [undefined, null, {}, { response: { data: '<html>Error</html>' } }, { response: { data: { errors: ['bad'] } } }]) {
        assert.equal(errors.productFormErrors(input, 'Try again').message, 'Try again');
    }
    assert.deepEqual(errors.productFormErrors({ response: { data: { errors: { name: 'Required', sku: [null, {}, 'Duplicate'], empty: [] } } } }, 'Try again').fields, { name: ['Required'], sku: ['Duplicate'] });
});

test('error links find nested select fields without interpreting server field names as selectors', () => {
    const { ctx } = context();
    const actions = [];
    ctx.$refs.productForm = { querySelectorAll: () => [{ id: 'tax_id', matches: () => false,
        querySelector: () => ({ focus: () => actions.push('focus') }), scrollIntoView: () => actions.push('scroll'),
    }] };
    ctx.focusError('tax_id.0');
    assert.deepEqual(actions, ['scroll', 'focus']);
    assert.doesNotThrow(() => ctx.focusError('unexpected[bad]'));
});

test('production template renders accessible summary with every message and disables save during request', async () => {
    const props = { form: { convertTags: [] } };
    const app = Vue.createSSRApp({ render: () => Vue.h(rendered, { props }) });
    app.config.globalProperties.$t = key => key;
    app.component('vue-select', empty);
    app.mixin({ created() { if (this.$options.name === component.name) {
        this.saveError = 'Validation failed'; this.errors = { sku: ['Duplicate SKU'], name: ['<b>Required</b>'] }; this.saving = true;
    } } });
    const html = await renderer.renderToString(app);
    assert.ok(html.includes('role="alert" tabindex="-1"'));
    assert.ok(html.includes('Duplicate SKU'));
    assert.ok(html.includes('&lt;b&gt;Required&lt;/b&gt;'));
    assert.match(html, /type="submit" disabled/);
});
