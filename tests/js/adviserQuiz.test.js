import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { fileURLToPath } from 'node:url';
import {
    SKIN_TYPES, SKIN_CONCERNS, HAIR_CONCERNS, BUDGETS, FIND_TYPES, MAX_CONCERNS,
    routineQuery, findQuery, addAllPlan,
} from '../../resources/js/services/adviser/adviserQuiz.js';

// The quiz's chips and what they send (2026-12-05). The chips are the
// browser's half of App\Support\Adviser\AdviserQuiz: a chip whose slug the
// server does not know is silently ignored there, so the two lists are
// pinned against the PHP files here.

const root = fileURLToPath(new URL('../../', import.meta.url));
const php = (file) => fs.readFileSync(root + file, 'utf8');

test('the skin routine sends the kind, the skin type, two concerns at most and the budget', () => {
    assert.deepEqual(
        routineQuery({ kind: 'skin', skin: 'oily', concerns: ['acne', 'brightening', 'hydration'], budget: 2500 }),
        { kind: 'skin', skin: 'oily', concern: 'acne.brightening', budget: 2500 },
    );
});

test('no limit sends no budget at all', () => {
    const query = routineQuery({ kind: 'skin', skin: 'dry', concerns: ['hydration'], budget: 0 });

    assert.equal('budget' in query, false);
    assert.deepEqual(query, { kind: 'skin', skin: 'dry', concern: 'hydration' });
});

test('a hair routine has no skin type, and "general" sends no concern', () => {
    assert.deepEqual(routineQuery({ kind: 'hair', skin: 'oily', concerns: ['hair-fall'], budget: 1000 }), { kind: 'hair', concern: 'hair-fall', budget: 1000 });
    assert.deepEqual(routineQuery({ kind: 'hair', concerns: [null], budget: 0 }), { kind: 'hair' });
    assert.deepEqual(routineQuery({ kind: 'hair' }), { kind: 'hair' });
});

test('finding one product sends its type, with the concern and budget only when chosen', () => {
    assert.deepEqual(findQuery({ type: 'serum', concerns: ['brightening'], budget: 1000 }), { type: 'serum', concern: 'brightening', budget: 1000 });
    assert.deepEqual(findQuery({ type: 'lipstick', concerns: [], budget: 0 }), { type: 'lipstick' });
});

test('the same concern tapped twice is sent once', () => {
    assert.equal(routineQuery({ kind: 'skin', skin: 'oily', concerns: ['acne', 'acne', 'soothing'], budget: 0 }).concern, 'acne.soothing');
});

test('the budgets are the three the server knows, and no limit', () => {
    assert.deepEqual(BUDGETS, [1000, 2500, 5000, 0]);
    assert.match(php('app/Support/Adviser/AdviserQuiz.php'), /BUDGETS\s*=\s*\[1000,\s*2500,\s*5000\]/);
    assert.equal(MAX_CONCERNS, 2);
});

test('every skin type chip is one the server weighs', () => {
    const quiz = php('app/Support/Adviser/AdviserQuiz.php');

    assert.deepEqual(SKIN_TYPES, ['oily', 'dry', 'combination', 'sensitive', 'unsure']);
    for (const skin of SKIN_TYPES) {
        assert.match(quiz, new RegExp(`'${skin}'\\s*=>`), skin);
    }
});

test('the six skin concerns map to the registry slugs', () => {
    assert.deepEqual(SKIN_CONCERNS, {
        acne: 'acne',
        dark_spots: 'brightening',
        dryness: 'hydration',
        oil_pores: 'oil-control',
        redness: 'soothing',
        fine_lines: 'anti-aging',
    });
});

test('every concern and type chip is in the product registry', () => {
    const registry = php('app/Support/ProductTypes.php');
    const slugs = [
        ...Object.values(SKIN_CONCERNS),
        ...Object.values(HAIR_CONCERNS).filter((slug) => slug !== null),
        ...FIND_TYPES.map((entry) => entry.type),
    ];

    assert.ok(FIND_TYPES.length >= 8, 'the finder offers the larger types');
    assert.ok(FIND_TYPES.some((entry) => entry.type === 'lipstick'), 'makeup included');
    for (const slug of slugs) {
        assert.match(registry, new RegExp(`^\\s*'${slug}'\\s*=>\\s*\\[`, 'm'), slug);
    }
});

test('the hair concerns are hair fall, dandruff and general', () => {
    assert.deepEqual(HAIR_CONCERNS, { hair_fall: 'hair-fall', dandruff: 'dandruff', general: null });
});

test('a type asks about concerns only where they apply', () => {
    const asks = Object.fromEntries(FIND_TYPES.map((entry) => [entry.type, entry.concerns]));

    assert.equal(asks.serum, 'skin');
    assert.equal(asks.shampoo, 'hair');
    assert.equal(asks.lipstick, null);
});

const pick = (id, extra = {}) => ({ id, name: 'Product ' + id, stock: 5, has_variations: false, ...extra });
const step = (...products) => ({ step: 'cleanser', fits: true, products });

test('"Add all" takes the first pick of every step', () => {
    const plan = addAllPlan([step(pick(1), pick(2)), step(pick(3))]);

    assert.deepEqual(plan.add.map((product) => product.id), [1, 3]);
    assert.deepEqual(plan.open, []);
});

test('a pick with sizes or shades is opened, not added', () => {
    const plan = addAllPlan([step(pick(1, { has_variations: true })), step(pick(3))]);

    assert.deepEqual(plan.add.map((product) => product.id), [3]);
    assert.deepEqual(plan.open.map((product) => product.id), [1]);
});

test('a pick that has run out goes nowhere, and an untracked one is added', () => {
    const plan = addAllPlan([step(pick(1, { stock: 0 })), step(pick(2, { stock: null })), step()]);

    assert.deepEqual(plan.add.map((product) => product.id), [2]);
    assert.deepEqual(plan.open, []);
});

test('the same product picked for two steps is added once', () => {
    const plan = addAllPlan([step(pick(7)), step(pick(7))]);

    assert.deepEqual(plan.add.map((product) => product.id), [7]);
});

test('an answer without steps adds nothing', () => {
    assert.deepEqual(addAllPlan(undefined), { add: [], open: [] });
    assert.deepEqual(addAllPlan([{ step: 'cleanser' }]), { add: [], open: [] });
});
