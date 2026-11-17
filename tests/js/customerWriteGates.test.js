import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import { parse, compileTemplate } from '@vue/compiler-sfc';

// Setting a customer's password or photo asks for customers_edit (it used to
// sit behind the read-only `customers`). The buttons on the customer detail
// screen have to ask for the same tick, or a read-only clerk sees a form that
// answers 403.

const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');
const SCREEN = 'resources/js/components/admin/customers/CustomerShowComponent.vue';

test('the customer detail screen still compiles', async () => {
    const { descriptor } = parse(await read(SCREEN));
    const compiled = compileTemplate({ filename: SCREEN, id: 'customer-show', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
    assert.deepEqual(compiled.errors, [], SCREEN);
});

test('the photo form, the security tab and the security panel are gated on customers_edit', async () => {
    const source = await read(SCREEN);

    for (const line of [
        '<form @submit.prevent="saveImage" v-if="permissionChecker(\'customers_edit\')">',
        '<div id="security" class="profile-tabDiv" v-if="permissionChecker(\'customers_edit\')">',
    ]) {
        assert.ok(source.includes(line), line);
    }

    const tab = source.slice(source.indexOf('\'#security\'') - 400, source.indexOf('\'#security\''));
    assert.match(tab, /v-if="permissionChecker\('customers_edit'\)"/);
});

test('the screen resolves permissionChecker exactly once', async () => {
    const source = await read(SCREEN);

    assert.equal((source.match(/permissionChecker: function/g) || []).length, 1);
    assert.match(source, /import appService from/);
});
