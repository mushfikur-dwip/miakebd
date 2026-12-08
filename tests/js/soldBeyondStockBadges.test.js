import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import { parse, compileTemplate } from '@vue/compiler-sfc';

// Sold beyond stock (2026-10-31): the order lists and order pages carry a red
// badge when an order sold units beyond stock. The badges are plain v-if
// markup on the API's beyond_stock; this guards that the four templates still
// compile after the change.

const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');

test('the order lists, order pages and till components still compile', async () => {
    for (const file of [
        'resources/js/components/admin/pos/ProductListComponent.vue',
        'resources/js/components/admin/pos/ProductDetailsComponent.vue',
        'resources/js/components/admin/pos/BarcodeProductComponent.vue',
        'resources/js/components/admin/posOrders/PosOrderListComponent.vue',
        'resources/js/components/admin/posOrders/PosOrderShowComponent.vue',
        'resources/js/components/admin/onlineOrders/OnlineOrderListComponent.vue',
        'resources/js/components/admin/onlineOrders/OnlineOrderShowComponent.vue',
    ]) {
        const { descriptor } = parse(await read(file));
        const compiled = compileTemplate({ filename: file, id: 'sold-beyond', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
        assert.deepEqual(compiled.errors, [], file);
    }
});
