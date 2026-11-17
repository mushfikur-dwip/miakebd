import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';

// Moving between listings inside the shop rewrites the canonical link and
// og:url in place (CollectionSeoComponent.applyHead). The path map knew only
// brand, product type and concern, so every other kind fell through to
// "/product-category/": /korean-skincare was given the canonical
// /product-category/korean-skincare and a "best ... for ..." page
// /product-category/sunscreen-for-oil-control - addresses that answer 404.
const source = fs.readFileSync(
    new URL('../../resources/js/components/frontend/product/CollectionSeoComponent.vue', import.meta.url),
    'utf8',
);

const pathFor = (type) => {
    const found = source.match(/const path = (\{[^}]*\})\[this\.type\] \|\| "([^"]+)";/);
    assert.ok(found, 'applyHead builds its address from one path map');

    return Function('return ' + found[1])()[type] || found[2];
};

test('every kind of listing keeps its own address as the canonical one', () => {
    assert.equal(pathFor('brand') + 'cosrx', '/brand/cosrx');
    assert.equal(pathFor('type') + 'serum', '/product-type/serum');
    assert.equal(pathFor('concern') + 'acne', '/concern/acne');
    assert.equal(pathFor('origin') + 'korean-skincare', '/korean-skincare');
    assert.equal(pathFor('best') + 'sunscreen-for-oil-control', '/best/sunscreen-for-oil-control');
    assert.equal(pathFor('category') + 'skin-care', '/product-category/skin-care');
});
