import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    MAX_VARIANTS, validPrice, chosenGroups, combinations, variantRows, activeRows,
    variantPayload, lowestPrice, variantProblem, variantErrors, SUGGESTED_TYPES, sameName, suggestions,
} from '../../resources/js/services/productVariants.js';

// Settings -> Product Attributes as the API lists them. Color was made
// before Size here on purpose: the order follows the id, not the list.
const attributes = [
    { id: 7, name: 'Color', options: [{ id: 30, name: 'Red' }, { id: 31, name: 'Blue' }, { id: 32, name: 'Black' }] },
    { id: 4, name: 'Size', options: [{ id: 10, name: 'S' }, { id: 11, name: 'M' }, { id: 12, name: 'L' }] },
    { id: 9, name: 'Shade', options: [] },
];

const rowsFor = (ticked, state = {}, basePrice = '500') =>
    variantRows(combinations(chosenGroups(attributes, ticked)), state, basePrice);

test('nothing ticked gives no variants', () => {
    assert.deepEqual(chosenGroups(attributes, {}), []);
    assert.deepEqual(combinations([]), []);
    assert.deepEqual(rowsFor({ 4: [], 7: [] }), []);
});

test('sizes only: one variant per ticked size, in Settings order whatever order they were ticked in', () => {
    const rows = rowsFor({ 4: [12, 10] });
    assert.deepEqual(rows.map(row => [row.key, row.label, row.options]), [['10', 'S', [10]], ['12', 'L', [12]]]);
});

test('size and colour: every combination, the older type first', () => {
    const rows = rowsFor({ 7: [31, 30], 4: [10, 11] });
    assert.deepEqual(rows.map(row => row.label), ['S / Red', 'S / Blue', 'M / Red', 'M / Blue']);
    assert.deepEqual(rows.map(row => row.key), ['10-30', '10-31', '11-30', '11-31']);
    assert.deepEqual(rows[1].options, [10, 31]);
});

test('ids that arrive as text still match', () => {
    const rows = variantRows(combinations(chosenGroups(
        [{ id: 4, name: 'Size', options: [{ id: '10', name: 'S' }] }], { 4: ['10'] })), {}, 500);
    assert.deepEqual(rows.map(row => [row.key, row.options]), [['10', [10]]]);
});

test('a row follows the selling price until its own price is typed', () => {
    const state = { 11: { price: '650' } };
    assert.deepEqual(rowsFor({ 4: [10, 11] }, state, '500').map(row => [row.price, row.typed]), [['500', false], ['650', true]]);
    assert.deepEqual(rowsFor({ 4: [10, 11] }, state, '540').map(row => row.price), ['540', '650']);
    // No selling price typed yet: the row is empty, not "undefined".
    assert.deepEqual(variantRows(combinations(chosenGroups(attributes, { 4: [10] })), {}, undefined).map(row => row.price), ['']);
    assert.deepEqual(rowsFor({ 4: [10] }, {}, null).map(row => row.price), ['']);
});

test('a typed price that was cleared stays empty and is not refilled from the selling price', () => {
    const rows = rowsFor({ 4: [10] }, { 10: { price: '' } }, '500');
    assert.equal(rows[0].price, '');
    assert.equal(rows[0].typed, true);
});

test('ticking a colour afterwards keeps the price typed for each size', () => {
    const state = { 10: { price: '450', sku: '123' }, 11: { price: '480' } };
    const rows = rowsFor({ 4: [10, 11, 12], 7: [30, 31] }, state, '500');
    assert.deepEqual(rows.map(row => [row.label, row.price]), [
        ['S / Red', '450'], ['S / Blue', '450'], ['M / Red', '480'], ['M / Blue', '480'], ['L / Red', '500'], ['L / Blue', '500'],
    ]);
    // A SKU belongs to one variant only: it is never copied to the new rows.
    assert.deepEqual(rows.map(row => row.sku), ['', '', '', '', '', '']);
    // A price typed for the exact combination wins over the size's.
    const own = rowsFor({ 4: [10], 7: [30, 31] }, { ...state, '10-31': { price: '470' } }, '500');
    assert.deepEqual(own.map(row => row.price), ['450', '470']);
});

test('a combination that was taken out is not sent, and comes back as it was', () => {
    const state = { '10-31': { price: '460', sku: '555', removed: true } };
    const rows = rowsFor({ 4: [10], 7: [30, 31] }, state, '500');
    assert.deepEqual(activeRows(rows).map(row => row.label), ['S / Red']);
    assert.deepEqual(variantPayload(rows), [{ options: [10, 30], price: '500', sku: '' }]);

    state['10-31'].removed = false;
    assert.deepEqual(variantPayload(rowsFor({ 4: [10], 7: [30, 31] }, state, '500'))[1], { options: [10, 31], price: '460', sku: '555' });
});

test('the payload trims what was typed', () => {
    const rows = rowsFor({ 4: [10] }, { 10: { price: ' 450 ', sku: ' 8801234567893 ' } });
    assert.deepEqual(variantPayload(rows), [{ options: [10], price: '450', sku: '8801234567893' }]);
});

test('the lowest price is taken from the rows that will be saved', () => {
    const state = { 10: { price: '450' }, 11: { price: '90', removed: true }, 12: { price: 'abc' } };
    assert.equal(lowestPrice(rowsFor({ 4: [10, 11, 12] }, state, '500')), 450);
    assert.equal(lowestPrice(rowsFor({ 4: [10] }, { 10: { price: '' } }, '500')), null);
    assert.equal(lowestPrice([]), null);
});

test('prices follow the server rule', () => {
    for (const good of ['450', '450.5', '0.01', 450, ' 12 ']) assert.equal(validPrice(good), true, String(good));
    for (const bad of ['', '0', '0.00', '-5', 'abc', '1e3', '12.', '.5', '1.1234567', null, undefined]) assert.equal(validPrice(bad), false, String(bad));
});

test('a save with variants switched on needs at least one, each with a price', () => {
    assert.deepEqual(variantProblem([], '111'), { code: 'pick_first', keys: [] });
    assert.deepEqual(variantProblem(rowsFor({ 4: [10] }, { 10: { removed: true } }), '111'), { code: 'pick_first', keys: [] });
    assert.deepEqual(variantProblem(rowsFor({ 4: [10, 11] }, { 11: { price: '0' } }), '111'), { code: 'price_needed', keys: ['11'] });
    assert.equal(variantProblem(rowsFor({ 4: [10, 11] }, {}, ''), '111').code, 'price_needed');
    assert.equal(variantProblem(rowsFor({ 4: [10, 11] }), '111'), null);
});

test('a SKU is refused before sending when it is the product\'s own or used twice', () => {
    assert.deepEqual(variantProblem(rowsFor({ 4: [10, 11] }, { 11: { sku: ' 111 ' } }), '111'), { code: 'sku_is_product', keys: ['11'] });
    assert.deepEqual(variantProblem(rowsFor({ 4: [10, 11, 12] }, { 10: { sku: '9' }, 12: { sku: '9' } }), '111'),
        { code: 'sku_repeated', keys: ['10', '12'] });
    // Empty SKUs are made by the server: any number of rows may leave it empty.
    assert.equal(variantProblem(rowsFor({ 4: [10, 11, 12] }), ''), null);
    // A row that was taken out cannot clash.
    assert.equal(variantProblem(rowsFor({ 4: [10, 11] }, { 10: { sku: '9' }, 11: { sku: '9', removed: true } }), '111'), null);
});

test('more rows than the server takes are stopped on the page', () => {
    const many = Array.from({ length: MAX_VARIANTS + 1 }, (_, n) => ({ key: String(n), options: [n], price: '5', sku: '', removed: false }));
    assert.deepEqual(variantProblem(many, ''), { code: 'too_many', keys: [] });
    assert.equal(variantProblem(many.slice(1), ''), null);
});

test('a server error lands on the row it was sent as, counting only the rows that were sent', () => {
    const rows = rowsFor({ 4: [10, 11, 12] }, { 10: { removed: true } });
    const sorted = variantErrors({
        name: ['The name has already been taken.'],
        'variations.1.sku': ['Variant 2: that SKU already belongs to another product or variant.'],
        'variations.1.price': 'The price of variant 2 field is required.',
        'variations.0.options.0': ['gone'],
        'variations.7.price': ['no such row'],
        variations: ['A product can be saved with at most 100 variants at once.'],
    }, rows);

    assert.deepEqual(sorted.byKey, {
        12: ['Variant 2: that SKU already belongs to another product or variant.', 'The price of variant 2 field is required.'],
        11: ['gone'],
    });
    assert.deepEqual(sorted.fields, { 12: ['sku', 'price'], 11: ['options'] });
    assert.deepEqual(sorted.general, ['no such row', 'A product can be saved with at most 100 variants at once.']);
    assert.deepEqual(variantErrors({}, rows), { byKey: {}, fields: {}, general: [] });
    assert.deepEqual(variantErrors(undefined, rows), { byKey: {}, fields: {}, general: [] });
});

test('the shop\'s usual sizes are recommended: 50 ml, 100 ml, 200 ml', () => {
    assert.deepEqual(SUGGESTED_TYPES.map(type => [type.name, type.values]), [['Size', ['50 ml', '100 ml', '200 ml']]]);
});

test('a name is the same whatever its case or spacing', () => {
    assert.equal(sameName('50 ml', '50ML'), true);
    assert.equal(sameName(' Size ', 'size'), true);
    assert.equal(sameName('50 ml', '500 ml'), false);
    assert.equal(sameName(null, ''), true);
});

test('recommended values sit under the Size type, only the ones it does not have yet', () => {
    // Size has S, M, L: all three are offered.
    assert.deepEqual(suggestions(attributes), [{ type: 'Size', attributeId: 4, values: ['50 ml', '100 ml', '200 ml'] }]);

    // "100ML" was added by hand before: it is not offered a second time.
    const some = [{ id: 4, name: 'size', options: [{ id: 10, name: '100ML' }, { id: 11, name: '50 ml' }] }];
    assert.deepEqual(suggestions(some), [{ type: 'Size', attributeId: 4, values: ['200 ml'] }]);

    // All there already: nothing to offer, and no empty entry.
    const all = [{ id: 4, name: 'Size', options: [{ id: 1, name: '50 ml' }, { id: 2, name: '100 ml' }, { id: 3, name: '200 ml' }] }];
    assert.deepEqual(suggestions(all), []);
});

test('with no Size type in Settings the recommendation offers to make it', () => {
    const colourOnly = [{ id: 7, name: 'Color', options: [{ id: 30, name: 'Red' }] }];
    assert.deepEqual(suggestions(colourOnly), [{ type: 'Size', attributeId: null, values: ['50 ml', '100 ml', '200 ml'] }]);
    assert.deepEqual(suggestions([]), [{ type: 'Size', attributeId: null, values: ['50 ml', '100 ml', '200 ml'] }]);
    assert.deepEqual(suggestions(undefined), [{ type: 'Size', attributeId: null, values: ['50 ml', '100 ml', '200 ml'] }]);
});

test('a Volume type is the home of the ml values when the shop has one, before Size', () => {
    const both = [
        { id: 4, name: 'Size', options: [{ id: 10, name: 'S' }] },
        { id: 8, name: 'Volume', options: [{ id: 40, name: '50 ml' }] },
    ];
    assert.deepEqual(suggestions(both), [{ type: 'Size', attributeId: 8, values: ['100 ml', '200 ml'] }]);
});

test('the recommended list can be handed in, and the built-in one is not changed by use', () => {
    const own = [{ name: 'Shade', aliases: ['shade'], values: ['Light', 'Dark'] }];
    assert.deepEqual(suggestions(attributes, own), [{ type: 'Shade', attributeId: 9, values: ['Light', 'Dark'] }]);
    suggestions([])[0].values.push('1 litre');
    assert.deepEqual(SUGGESTED_TYPES[0].values, ['50 ml', '100 ml', '200 ml']);
});
