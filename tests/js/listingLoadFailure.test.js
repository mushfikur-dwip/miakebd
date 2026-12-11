import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse } from '@vue/compiler-sfc';

// ux-funnel-2, leftover from the review: both `.catch` paths of the listing set
// `resultsLoaded = true`, so a request that FAILED (mobile data dropping, the
// CDN challenging) painted "No products found" - a statement the shop cannot
// make - with "Clear all filters" as the only way on, which re-runs the same
// failing request. A short "could not load, try again" line with a retry
// instead.
// H: `button.show_n_products` read "Show 1 products" for a single result.
const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');
const listing = 'resources/js/components/frontend/product/ProductComponent.vue';

async function component() {
    const { descriptor } = parse(await read(listing));
    const script = { exports: {} };
    vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs' })).code, {
        module: script,
        exports: script.exports,
        require: () => ({}),
    });
    return script.exports.default;
}

test('a failed listing request is reported as a failure, not as an empty shelf', async () => {
    const source = await read(listing);
    const template = source.slice(0, source.indexOf('<script>'));
    // The failure block comes before the "nothing matched" one, so a shopper
    // whose request died never reads "No products found".
    const failed = template.indexOf('loadFailed');
    const empty = template.indexOf('label.no_products_found');
    assert.ok(failed > 0, 'the listing has a failure state');
    assert.ok(failed < empty, 'and it is checked first');
    const block = template.slice(failed - 200, empty);
    assert.match(block, /message\.could_not_load_products/);
    assert.match(block, /button\.try_again/);
    // The empty state only shows when the request really answered.
    assert.match(template.slice(empty - 400, empty), /!loadFailed/);
});

test('the retry runs the same query again and clears the failure', async () => {
    const listingComponent = await component();
    assert.equal(listingComponent.data().loadFailed, false, 'nothing is wrong to start with');

    const calls = [];
    const context = {
        ...listingComponent.data(),
        ...listingComponent.methods,
        productSearchForm: { page: 1 },
        loadingContent: { isActive: false },
        loading: { isActive: false },
        $store: {
            dispatch: (action, payload) => {
                calls.push([action, payload && payload.page]);
                return calls.length === 1 ? Promise.reject(new Error('network')) : Promise.resolve({ data: { data: {} } });
            },
        },
    };

    await context.products(2);
    assert.equal(context.loadFailed, true, 'a dropped request is remembered');
    assert.equal(context.resultsLoaded, false, 'and is not reported as "no products"');
    assert.equal(context.loadingContent.isActive, false, 'the spinner stops either way');

    await context.retryProducts();
    assert.equal(context.loadFailed, false, 'the retry clears it');
    assert.equal(context.resultsLoaded, true);
    assert.equal(calls.length, 2);
    assert.equal(calls[1][0], 'frontendProduct/categoryWiseProducts');
    assert.equal(calls[1][1], 2, 'the same page is asked for again');
});

test('one result reads "Show 1 product"', async () => {
    const [en, bn, ar] = await Promise.all([
        read('resources/js/languages/en.json').then(JSON.parse),
        read('resources/js/languages/bn.json').then(JSON.parse),
        read('resources/js/languages/ar.json').then(JSON.parse),
    ]);
    // vue-i18n picks the form before / after the pipe from the plural argument.
    assert.equal(en.button.show_n_products, 'Show {count} product | Show {count} products');
    const source = await read(listing);
    assert.match(source, /\$t\('button\.show_n_products', \{ count: resultTotal \}, resultTotal\)/,
        'the count is passed as the plural choice as well');
    // Bangla and Arabic do not inflect this noun by count, so they keep one form.
    for (const bundle of [bn, ar]) {
        assert.match(bundle.button.show_n_products, /\{count\}/);
        assert.doesNotMatch(bundle.button.show_n_products, /\|/);
    }
});

test('the failure line and the retry button exist in all three languages', async () => {
    for (const locale of ['en', 'bn', 'ar']) {
        const bundle = JSON.parse(await read(`resources/js/languages/${locale}.json`));
        assert.ok((bundle.message.could_not_load_products || '').trim() !== '', `message in ${locale}`);
        assert.ok((bundle.button.try_again || '').trim() !== '', `button in ${locale}`);
        if (locale !== 'en') {
            assert.doesNotMatch(bundle.message.could_not_load_products, /[A-Za-z]{4}/, `${locale} is really translated`);
        }
    }
});
