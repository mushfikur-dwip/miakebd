import { test } from 'node:test';
import assert from 'node:assert/strict';
import * as rules from '../../resources/js/services/priceSheetRules.js';
import { loadStoreModule, storeContext } from './helpers/loadStoreModule.js';
import { read, templateErrors, missingIcons, labelsUsed, missingLabels, loadScript, instance, fakeStore, settle } from './helpers/adminScreen.js';

// The Price Sheet (2026-11-16): "a box with product name, put the price there
// and it works" - one special price box per product, saved the moment it is
// left - and "price of all item can increase in one click and also can
// decrease one click", with a preview first and an undo after.

const SHEET = 'resources/js/components/admin/priceSheet/PriceSheetComponent.vue';
const DIALOG = 'resources/js/components/admin/priceSheet/PriceChangeModalComponent.vue';
const HISTORY = 'resources/js/components/admin/priceSheet/PriceChangeHistoryComponent.vue';
const SCREENS = [SHEET, DIALOG, HISTORY];

const plain = (value) => JSON.parse(JSON.stringify(value));

const appService = {
    currencyFormat: (amount, decimal, currency) => currency + parseFloat(amount).toFixed(decimal),
    requestHandler: () => '',
};
const alertService = { error() {}, success() {}, downloadError() {} };
const setting = { site_digit_after_decimal_point: 2, site_default_currency_symbol: '৳', site_currency_position: 5 };

const row = (id, price, special = '', more = {}) => ({
    id, name: 'Product ' + id, sku: '10' + id, cover: '', price: price.toFixed(2), special_price: special,
    has_variations: false, offer: null, ...more,
});

// ------------------------------------------------------------------ the rules

test('a typed box is read as a price whatever way it was typed', () => {
    assert.equal(rules.cleanPrice('499'), '499');
    assert.equal(rules.cleanPrice(' 499.50 '), '499.5');
    assert.equal(rules.cleanPrice('৳1,250.00'), '1250');
    assert.equal(rules.cleanPrice('৪৯৯'), '499', 'Bangla digits');
    assert.equal(rules.cleanPrice('499.999'), '500', 'kept to two places');
});

test('an empty box is empty and anything else is not a price', () => {
    assert.equal(rules.cleanPrice(''), '');
    assert.equal(rules.cleanPrice('   '), '');
    assert.equal(rules.cleanPrice(null), '');
    assert.equal(rules.cleanPrice('cheap'), null);
    assert.equal(rules.cleanPrice('0'), null);
    assert.equal(rules.cleanPrice('-5'), null);
    assert.equal(rules.cleanPrice('12.5.5'), null);
});

test('a box is unchanged when it holds the saved price, however it is written', () => {
    assert.equal(rules.sameBox('499', '499.00'), true);
    assert.equal(rules.sameBox('', ''), true);
    assert.equal(rules.sameBox('', '499.00'), false);
    assert.equal(rules.sameBox('450', '499.00'), false);
});

test('the saved price is shown without needless paisa', () => {
    assert.equal(rules.boxText('499.00'), '499');
    assert.equal(rules.boxText('499.50'), '499.5');
    assert.equal(rules.boxText(''), '');
});

test('the saving is a whole percent of the regular price', () => {
    assert.equal(rules.percentOff('550.00', '499'), 9);
    assert.equal(rules.percentOff('1000.00', '500'), 50);
    assert.equal(rules.percentOff('550.00', ''), null);
    assert.equal(rules.percentOff('550.00', 'cheap'), null);
    assert.equal(rules.percentOff('0.00', '10'), null);
});

test('a shop-wide price that is not lower is flagged before it is sent, and a steep one is questioned', () => {
    assert.equal(rules.boxWarning('550.00', '550', false), 'not_lower');
    assert.equal(rules.boxWarning('550.00', '700', false), 'not_lower');
    assert.equal(rules.boxWarning('550.00', '99', false), 'steep');
    assert.equal(rules.boxWarning('550.00', '499', false), '');
    assert.equal(rules.boxWarning('550.00', '', false), '');
});

test('a campaign price may be anything above zero', () => {
    assert.equal(rules.boxWarning('550.00', '700', true), '');
    assert.equal(rules.boxWarning('550.00', '99', true), 'steep');
});

test('a pasted column becomes one price per row, and a blank line skips its row', () => {
    assert.deepEqual(rules.parsePaste('499\n450\n\n300'), ['499', '450', undefined, '300']);
    assert.deepEqual(rules.parsePaste('499\r\n450\r\n'), ['499', '450']);
    assert.deepEqual(rules.parsePaste('499\t550\n450\t600'), ['499', '450'], 'the first column of a pasted block');
    assert.deepEqual(rules.parsePaste('৳1,250.00\ncheap'), ['1250', null]);
});

test('a single pasted value is left to the browser', () => {
    assert.deepEqual(rules.parsePaste('499'), []);
    assert.deepEqual(rules.parsePaste('499\n'), []);
});

// ------------------------------------------------------------------ the store

async function sheetStore(axios) {
    const { priceSheet } = await loadStoreModule(new URL('../../resources/js/store/modules/priceSheet.js', import.meta.url), {
        axios,
        appService: { requestHandler: (payload) => '?' + new URLSearchParams(payload).toString() },
    });

    return priceSheet;
}

test('the store asks the sheet, its options and the history from the price-sheet API', async () => {
    const calls = [];
    const axios = {
        get: (url) => { calls.push(['get', url]); return Promise.resolve({ data: { data: [], meta: { from: 1, to: 1, total: 1 } } }); },
        post: (url, body) => { calls.push(['post', url, body]); return Promise.resolve({ data: { data: {} } }); },
    };
    const module = await sheetStore(axios);
    const context = storeContext(module);

    await module.actions.lists(context, { page: 2, campaign_id: 7 });
    await module.actions.options(context);
    await module.actions.history(context);
    await module.actions.preview(context, { amount: 10 });
    await module.actions.saveBoxes(context, { campaign_id: 7, rows: [{ product_id: 1, special_price: '499' }] });
    await module.actions.change(context, { amount: 10 });
    await module.actions.undo(context, 5);

    assert.deepEqual(plain(calls), [
        ['get', 'admin/price-sheet?page=2&campaign_id=7'],
        ['get', 'admin/price-sheet/options'],
        ['get', 'admin/price-sheet/change'],
        ['get', 'admin/price-sheet/change/preview?amount=10'],
        ['post', 'admin/price-sheet/special', { campaign_id: 7, rows: [{ product_id: 1, special_price: '499' }] }],
        ['post', 'admin/price-sheet/change', { amount: 10 }],
        ['post', 'admin/price-sheet/change/5/undo', null],
    ]);
});

test('an answered row takes the price and offer now in force', async () => {
    const module = await sheetStore({});
    const state = { lists: [row(1, 550), row(2, 900)] };

    module.mutations.answer(state, { product_id: 2, special_price: '800.00', offer: { typed: true } });

    assert.equal(state.lists[1].special_price, '800.00');
    assert.deepEqual(plain(state.lists[1].offer), { typed: true });
    assert.equal(state.lists[0].special_price, '');
});

// ------------------------------------------------------------------ the sheet

async function sheet({ rows, answer, query = {} } = {}) {
    const component = await loadScript(SHEET, { priceSheetRules: rules, appService, alertService });
    const store = fakeStore({
        'priceSheet/lists': rows || [row(1, 550, '499.00'), row(2, 900), row(3, 1200, '', { has_variations: true })],
        'priceSheet/options': { categories: [], brands: [], campaigns: [{ id: 7, name: 'Eid Sale', running: true }] },
        'priceSheet/pagination': {},
        'priceSheet/page': {},
        'frontendSetting/lists': setting,
    }, answer || ((name, payload) => {
        if (name !== 'priceSheet/saveBoxes') return { data: { data: [] } };
        return { data: { data: { rows: payload.rows.map((sent) => ({
            product_id: sent.product_id,
            status: sent.special_price === '' ? 'cleared' : 'saved',
            reason: null,
            special_price: sent.special_price === '' ? '' : Number(sent.special_price).toFixed(2),
            offer: sent.special_price === '' ? null : { typed: true },
        })) } } };
    }));
    const page = instance(component, { store, route: { query } });
    page.focused = [];
    page.focusBox = (index) => page.focused.push(index);
    page.fillBoxes();

    return { page, store };
}

const saves = (store) => store.dispatched.filter(([name]) => name === 'priceSheet/saveBoxes').map(([, payload]) => plain(payload));

test('each box opens holding the price in force', async () => {
    const { page } = await sheet();

    assert.equal(page.boxes[1].text, '499');
    assert.equal(page.boxes[2].text, '');
    assert.equal(page.boxes[1].state, '');
});

test('leaving a box that was not changed sends nothing', async () => {
    const { page, store } = await sheet();

    page.commit(0);
    page.boxes[1].text = '499.00';
    page.commit(0);
    await settle();

    assert.deepEqual(saves(store), []);
});

test('a typed price is saved when its box is left, and the box says so', async () => {
    const { page, store } = await sheet();

    page.boxes[2].text = '800';
    page.commit(1);
    assert.equal(page.boxes[2].state, 'saving');
    await settle();

    assert.deepEqual(saves(store), [{ rows: [{ product_id: 2, special_price: '800' }] }]);
    assert.equal(page.boxes[2].state, 'saved');
    assert.equal(page.boxes[2].saved, '800.00');
    assert.equal(page.boxes[2].text, '800');
    assert.deepEqual(plain(store.committed[0]), ['priceSheet/answer', { product_id: 2, special_price: '800.00', offer: { typed: true } }]);
});

test('emptying a box ends the special price', async () => {
    const { page, store } = await sheet();

    page.boxes[1].text = '';
    page.commit(0);
    await settle();

    assert.deepEqual(saves(store), [{ rows: [{ product_id: 1, special_price: '' }] }]);
    assert.equal(page.boxes[1].saved, '');
});

test('something that is not a price is said so in the row and never sent', async () => {
    const { page, store } = await sheet();

    page.boxes[2].text = 'cheap';
    page.commit(1);
    await settle();

    assert.deepEqual(saves(store), []);
    assert.equal(page.boxes[2].state, 'error');
    assert.equal(page.boxes[2].reason, 'not_a_price');
});

test('a price the shop refuses keeps what was typed, with the reason beside it', async () => {
    const { page } = await sheet({
        answer: (name, payload) => ({ data: { data: { rows: [{ product_id: payload.rows[0].product_id, status: 'error', reason: 'not_lower', special_price: '499.00', offer: { typed: true } }] } } }),
    });

    page.boxes[1].text = '700';
    page.commit(0);
    await settle();

    assert.equal(page.boxes[1].state, 'error');
    assert.equal(page.boxes[1].reason, 'not_lower');
    assert.equal(page.boxes[1].text, '700', 'still there to be corrected');
    assert.equal(page.boxes[1].saved, '499.00', 'what is really in force');
});

test('a save that never reached the shop is not shown as saved', async () => {
    const { page } = await sheet({ answer: () => { throw new Error('offline'); } });

    page.boxes[2].text = '800';
    page.commit(1);
    await settle();

    assert.equal(page.boxes[2].state, 'error');
    assert.equal(page.boxes[2].reason, 'failed');
    assert.equal(page.boxes[2].saved, '');
});

test('a box corrected before its first save came back is saved again afterwards, never twice at once', async () => {
    const waiting = [];
    const { page } = await sheet({
        answer: (name, payload) => (name === 'priceSheet/saveBoxes'
            ? new Promise((resolve) => waiting.push({ resolve, payload }))
            : { data: { data: [] } }),
    });
    const answer = ({ resolve, payload }) => resolve({ data: { data: { rows: [{
        product_id: 2, status: 'saved', reason: null, special_price: Number(payload.rows[0].special_price).toFixed(2), offer: { typed: true },
    }] } } });

    // Typed, left, corrected and left again before the first save came back.
    // Two saves of one box on the way at once could reach the shop in either
    // order, and the shop would keep whichever arrived last.
    page.boxes[2].text = '800';
    page.commit(1);
    page.boxes[2].text = '820';
    page.commit(1);
    assert.equal(waiting.length, 1, 'the correction waits for the first answer');

    answer(waiting[0]);
    await settle();
    assert.equal(waiting.length, 2, 'and is sent as soon as it arrives');
    assert.deepEqual(plain(waiting[1].payload), { rows: [{ product_id: 2, special_price: '820' }] });
    assert.equal(page.boxes[2].text, '820', 'what was typed last is still in the box');

    answer(waiting[1]);
    await settle();
    assert.equal(page.boxes[2].saved, '820.00');
    assert.equal(page.boxes[2].text, '820');
    assert.equal(page.boxes[2].state, 'saved');
});

test('emptying the box of a percent offer from the product page asks before it ends the offer', async () => {
    const { page, store } = await sheet({ rows: [
        row(1, 550, '440.00', { offer: { typed: false, percent: 20, running: true, starts: '14-11-2026', ends: '28-11-2026' } }),
        row(2, 900, '800.00', { offer: { typed: true } }),
    ] });

    // A dated offer, flash sale flag and all, cannot be brought back from
    // here - and moving down the sheet selects each box's text, so one stray
    // Backspace would have ended it.
    page.boxes[1].text = '';
    page.commit(0);
    await settle();
    assert.deepEqual(saves(store), [], 'nothing is sent yet');
    assert.equal(page.boxes[1].state, 'confirm');
    assert.match(page.note(page.rows[0]).text, /price_sheet\.clear_offer_confirm .*20/);
    assert.equal(page.note(page.rows[0]).confirm, true);

    page.keepOffer(page.rows[0]);
    assert.equal(page.boxes[1].text, '440');
    assert.equal(page.boxes[1].state, '');
    assert.deepEqual(saves(store), []);

    page.boxes[1].text = '';
    page.commit(0);
    page.endOffer(page.rows[0]);
    await settle();
    assert.deepEqual(saves(store), [{ rows: [{ product_id: 1, special_price: '' }] }]);

    // A price typed in the sheet is the owner's own: emptying it needs no question.
    page.boxes[2].text = '';
    page.commit(1);
    await settle();
    assert.equal(saves(store).length, 2);
});

test('typing a price over a percent offer needs no question: that is a decision', async () => {
    const { page, store } = await sheet({ rows: [
        row(1, 550, '440.00', { offer: { typed: false, percent: 20, running: true, starts: '14-11-2026', ends: '28-11-2026' } }),
    ] });

    page.boxes[1].text = '399';
    page.commit(0);
    await settle();

    assert.deepEqual(saves(store), [{ rows: [{ product_id: 1, special_price: '399' }] }]);
});

test('Enter saves the box and moves to the next one, and the blur that follows does not save twice', async () => {
    const { page, store } = await sheet();

    page.boxes[1].text = '450';
    page.commit(0, 1);
    page.commit(0);
    await settle();

    assert.equal(saves(store).length, 1);
    assert.deepEqual(page.focused, [1]);
});

test('the arrow keys move between the boxes and stop at the ends', async () => {
    const { page } = await sheet();

    page.move(0, 1);
    page.move(1, -1);
    page.move(0, -1);
    page.move(2, 1);

    assert.deepEqual(page.focused, [1, 0]);
});

test('a column pasted into a box fills the rows below and is saved in one request', async () => {
    const { page, store } = await sheet({ rows: [row(1, 550), row(2, 900), row(3, 1200), row(4, 300)] });
    const event = { clipboardData: { getData: () => '499\n800\n\n250' }, prevented: false, preventDefault() { this.prevented = true; } };

    page.paste(event, 0);
    await settle();

    assert.equal(event.prevented, true);
    assert.deepEqual(saves(store), [{ rows: [
        { product_id: 1, special_price: '499' },
        { product_id: 2, special_price: '800' },
        { product_id: 4, special_price: '250' },
    ] }]);
    assert.equal(page.boxes[3].text, '', 'the blank line skipped its row');
});

test('a single pasted price is an ordinary paste', async () => {
    const { page, store } = await sheet();
    const event = { clipboardData: { getData: () => '499' }, prevented: false, preventDefault() { this.prevented = true; } };

    page.paste(event, 1);
    await settle();

    assert.equal(event.prevented, false);
    assert.deepEqual(saves(store), []);
});

test('a product with variations is read-only for the whole shop and open for a campaign', async () => {
    const { page } = await sheet();
    const sized = page.rows[2];

    assert.equal(page.readOnly(sized), true);
    page.search.campaign_id = 7;
    assert.equal(page.readOnly(sized), false);
});

test('choosing a campaign reloads the sheet for it and saves its boxes to it', async () => {
    const { page, store } = await sheet();

    page.search.campaign_id = 7;
    page.switchTarget();
    await settle();
    const [, listPayload] = store.dispatched.find(([name]) => name === 'priceSheet/lists');
    assert.equal(listPayload.campaign_id, 7);
    assert.equal(listPayload.page, 1);

    page.boxes[2].text = '700';
    page.commit(1);
    await settle();
    assert.deepEqual(saves(store), [{ campaign_id: 7, rows: [{ product_id: 2, special_price: '700' }] }]);
});

test('a campaign named in the address opens the sheet on that campaign', async () => {
    const component = await loadScript(SHEET, { priceSheetRules: rules, appService, alertService });
    const store = fakeStore({ 'priceSheet/lists': [], 'priceSheet/options': { categories: [], brands: [], campaigns: [] }, 'priceSheet/pagination': {}, 'priceSheet/page': {}, 'frontendSetting/lists': setting });
    const page = instance(component, { store, route: { query: { campaign: '7' } } });

    component.mounted.call(page);
    await settle();

    assert.equal(page.search.campaign_id, 7);
    assert.equal(store.dispatched.find(([name]) => name === 'priceSheet/lists')[1].campaign_id, 7);
});

test('the saving column shows the percent and warns before a slip is sent', async () => {
    const { page } = await sheet();

    assert.equal(page.percentOff(page.rows[0]), 9);
    page.boxes[1].text = '99';
    assert.equal(page.warning(page.rows[0]), 'steep');
    page.boxes[1].text = '600';
    assert.equal(page.warning(page.rows[0]), 'not_lower');
});

test('one line under the box says the most pressing thing about it', async () => {
    const { page } = await sheet({ rows: [
        row(1, 550, '499.00'),
        row(2, 900, '720.00', { offer: { typed: false, percent: 20, running: true, starts: '14-11-2026', ends: '28-11-2026' } }),
        row(3, 1200, '', { has_variations: true }),
        row(4, 300, '270.00', { offer: { typed: false, percent: 10, running: false, starts: '19-11-2026', ends: '26-11-2026' } }),
    ] });

    assert.equal(page.note(page.rows[0]), null, 'a typed price that is fine needs no note');
    assert.match(page.note(page.rows[1]).text, /price_sheet\.percent_offer .*28-11-2026/);
    assert.match(page.note(page.rows[2]).text, /price_sheet\.has_variations/);
    assert.match(page.note(page.rows[3]).text, /price_sheet\.percent_offer_waiting .*19-11-2026/);

    // More than half off is questioned; not lower than the regular price is refused.
    page.boxes[1].text = '99';
    assert.match(page.note(page.rows[0]).text, /price_sheet\.warn_steep/);
    assert.equal(page.note(page.rows[0]).alert, false);
    page.boxes[1].text = '600';
    assert.match(page.note(page.rows[0]).text, /price_sheet\.error_not_lower/);

    // What the shop said about the last save comes before anything else.
    page.boxes[1].state = 'error';
    page.boxes[1].reason = 'failed';
    assert.match(page.note(page.rows[0]).text, /price_sheet\.error_failed/);
    assert.equal(page.note(page.rows[0]).alert, true);

    // Typing over a percent offer's price: its "20% offer until" no longer describes the box.
    page.boxes[2].text = '700';
    assert.equal(page.note(page.rows[1]), null);
});

test('a note wraps under its box instead of pushing the sheet off the screen', async () => {
    const source = await read(SHEET);

    // .db-table is white-space: nowrap; a sentence in a cell widened the table
    // until the Saving column ran off the card.
    assert.match(source, /class="price-box-note[^"]*\bwhitespace-normal\b[^"]*\bmax-w-/);
    assert.doesNotMatch(source, /<td[^>]*>\s*<span[^>]*>\s*\{\{ \$t\('price_sheet\.error_not_lower'\) \}\}/, 'the Saving column holds the percent only');
});

// ------------------------------------------------------------------ the change dialog

async function dialog(direction = 'increase', answer) {
    const component = await loadScript(DIALOG, { priceSheetRules: rules, appService, alertService });
    const store = fakeStore({ 'frontendSetting/lists': setting }, answer || ((name) => {
        if (name === 'priceSheet/preview') return { data: { data: { changed: 1565, unchanged: 0, skipped: 2, below_cost: 0, specials: { kept: 3, moved: 0, dropped: 0 }, samples: [] } } };
        return { data: { data: { id: 9, changed: 1565 } } };
    }));
    const box = instance(component, { store, props: { direction, options: { categories: [{ id: 3, label: 'Skin Care' }], brands: [{ id: 5, name: 'Cosrx' }] } } });

    return { box, store };
}

test('the dialog will not change prices before it has shown what will change', async () => {
    const { box } = await dialog();

    assert.equal(box.canApply, false);
    box.form.amount = '10';
    assert.equal(box.canApply, false, 'typed, but not previewed yet');

    box.loadPreview();
    await settle();

    assert.equal(box.canApply, true);
    assert.match(box.applyLabel, /1565/);
});

test('changing any figure asks for a new preview before the button works again', async () => {
    const { box } = await dialog();
    box.form.amount = '10';
    box.loadPreview();
    await settle();

    box.form.amount = '50';

    assert.equal(box.canApply, false);
});

test('the preview is asked for exactly what the form says', async () => {
    const { box, store } = await dialog('decrease');
    box.form.amount = '5';
    box.form.mode = 'fixed';
    box.form.round_to = 5;
    box.form.scope = 'brand';
    box.form.scope_id = 5;
    box.form.move_special = true;

    box.loadPreview();
    await settle();

    assert.deepEqual(plain(store.dispatched[0]), ['priceSheet/preview', {
        direction: 'decrease', mode: 'fixed', amount: 5, round_to: 5, scope: 'brand', scope_id: 5, move_special: 1,
    }]);
});

test('an amount that cannot be right is never sent', async () => {
    const { box, store } = await dialog('decrease');

    for (const amount of ['', '0', 'ten', '95']) {
        box.form.amount = amount;
        assert.equal(box.valid, false, 'amount ' + amount);
    }
    box.loadPreview();
    await settle();
    assert.equal(store.dispatched.length, 0);

    box.form.amount = '90';
    assert.equal(box.valid, true);
    box.form.scope = 'category';
    assert.equal(box.valid, false, 'no category chosen');
});

test('one click changes the prices and tells the page', async () => {
    const { box, store } = await dialog();
    box.form.amount = '10';
    box.loadPreview();
    await settle();

    box.apply();
    await settle();

    assert.deepEqual(plain(store.dispatched[1]), ['priceSheet/change', {
        direction: 'increase', mode: 'percent', amount: 10, round_to: 1, scope: 'all', move_special: 0,
    }]);
    assert.deepEqual(plain(box.emitted), [['changed', { id: 9, changed: 1565 }]]);
});

test('a refused change says why and changes nothing on the page', async () => {
    const { box } = await dialog('increase', (name) => {
        if (name === 'priceSheet/preview') return { data: { data: { changed: 5, unchanged: 0, skipped: 0, below_cost: 0, specials: { kept: 0, moved: 0, dropped: 0 }, samples: [] } } };
        throw { response: { data: { message: 'Another price change is being saved. Wait a moment and try again.' } } };
    });
    box.form.amount = '10';
    box.loadPreview();
    await settle();

    box.apply();
    await settle();

    assert.match(box.error, /Another price change/);
    assert.equal(box.emitted.some(([name]) => name === 'changed'), false);
    assert.equal(box.saving, false);
});

test('a change that failed has to be looked at again before it can be tried again', async () => {
    // A request can time out on the way back while the shop has already made
    // the change. A second click must not raise every price a second time.
    const { box, store } = await dialog('increase', (name) => {
        if (name === 'priceSheet/preview') return { data: { data: { changed: 5, unchanged: 0, skipped: 0, below_cost: 0, specials: { kept: 0, moved: 0, dropped: 0 }, samples: [] } } };
        throw { response: { status: 504, data: {} } };
    });
    const applies = () => store.dispatched.filter(([name]) => name === 'priceSheet/change').length;
    box.form.amount = '10';
    box.loadPreview();
    await settle();

    box.apply();
    await settle();

    assert.equal(box.canApply, false, 'the button is off');
    assert.equal(box.mustLookAgain, true);
    assert.deepEqual(plain(box.emitted), [['failed']], 'the page is told, so it reads the prices and the history again');

    box.apply();
    await settle();
    assert.equal(applies(), 1, 'a second click sends nothing');

    box.loadPreview();
    await settle();
    assert.equal(box.mustLookAgain, false);
    assert.equal(box.canApply, true, 'a fresh look at what will change arms it again');
});

test('the failure is no longer on screen once the dialog has looked again', async () => {
    // Seen in the browser: "Server Error" stayed in red beside a button that
    // was armed again, as if the new look had failed too.
    const { box } = await dialog('increase', (name) => {
        if (name === 'priceSheet/preview') return { data: { data: { changed: 5, unchanged: 0, skipped: 0, below_cost: 0, specials: { kept: 0, moved: 0, dropped: 0 }, samples: [] } } };
        throw { response: { status: 504, data: { message: 'Server Error' } } };
    });
    box.form.amount = '10';
    box.loadPreview();
    await settle();
    box.apply();
    await settle();
    assert.equal(box.error, 'Server Error');

    box.loadPreview();
    await settle();

    assert.equal(box.error, '');
    assert.equal(box.canApply, true);
});

test('the page reads the prices and the history again when a change failed', async () => {
    const { page, store } = await sheet();
    page.changeDirection = 'increase';

    page.changeFailed();
    await settle();

    assert.equal(page.historyKey, 1);
    assert.equal(store.dispatched.filter(([name]) => name === 'priceSheet/lists').length, 1);
    assert.equal(page.changeDirection, 'increase', 'the dialog stays open on its message');
});

// ------------------------------------------------------------------ the history

async function history(changes, answer) {
    const component = await loadScript(HISTORY, { priceSheetRules: rules, appService, alertService });
    const store = fakeStore({ 'priceSheet/history': changes, 'frontendSetting/lists': setting }, answer || (() => ({ data: { data: { id: 2, restored: 1560, left_alone: 5 } } })));

    return { list: instance(component, { store, props: { reload: 0 } }), store };
}

const change = (id, more = {}) => ({
    id, direction: 'increase', mode: 'percent', amount: 10, round_to: 1, scope: 'all', scope_name: null,
    changed: 1565, by: 'Owner', at: '03:40 PM, 16-11-2026', undone: false, can_undo: false, ...more,
});

test('undo asks first, and only then puts the prices back', async () => {
    const { list, store } = await history([change(2, { can_undo: true }), change(1)]);

    list.askUndo(list.changes[0]);
    assert.equal(list.confirming, 2);
    assert.equal(store.dispatched.filter(([name]) => name === 'priceSheet/undo').length, 0);

    list.undo(list.changes[0]);
    await settle();

    assert.deepEqual(plain(store.dispatched.find(([name]) => name === 'priceSheet/undo')), ['priceSheet/undo', 2]);
    assert.equal(list.confirming, null);
    assert.deepEqual(plain(list.emitted), [['undone', { id: 2, restored: 1560, left_alone: 5 }]]);
});

test('the undo message mentions prices left alone only when some were', async () => {
    const { list } = await history([]);

    assert.doesNotMatch(list.undoneMessage({ restored: 1565, left_alone: 0 }), /undone_left/);
    assert.match(list.undoneMessage({ restored: 1565, left_alone: 0 }), /price_sheet\.undone_done .*1565/);
    assert.match(list.undoneMessage({ restored: 1560, left_alone: 5 }), /price_sheet\.undone_left .*5/);
});

test('saying no to undo leaves everything as it is', async () => {
    const { list, store } = await history([change(2, { can_undo: true })]);

    list.askUndo(list.changes[0]);
    list.cancelUndo();

    assert.equal(list.confirming, null);
    assert.equal(store.dispatched.filter(([name]) => name === 'priceSheet/undo').length, 0);
});

test('a history line says what was done to which products', async () => {
    const { list } = await history([]);

    assert.match(list.line(change(1)), /price_sheet\.history_increase/);
    assert.match(list.line(change(1)), /10%/);
    assert.match(list.line(change(1, { direction: 'decrease', mode: 'fixed', amount: 50 })), /৳50/);
    assert.match(list.line(change(1, { scope: 'brand', scope_name: 'Cosrx' })), /Cosrx/);
});

// ------------------------------------------------------------------ the screens themselves

test('the price sheet screens compile', async () => {
    for (const file of SCREENS) {
        assert.deepEqual(await templateErrors(file), [], file);
    }
});

test('every icon the price sheet screens name has a glyph', async () => {
    for (const file of SCREENS) {
        assert.deepEqual(await missingIcons(file), [], file);
    }
});

test('no price sheet screen leans on the undefined d-block class or a native date box', async () => {
    for (const file of SCREENS) {
        const source = await read(file);
        assert.doesNotMatch(source, /\bd-block\b/, file);
        assert.doesNotMatch(source, /type="date"/, file);
    }
});

test('every label the price sheet prints exists in English, Bangla and Arabic', async () => {
    const labels = ['menu.price_sheet'];
    for (const file of SCREENS) {
        labels.push(...await labelsUsed(file, ['price_sheet']));
    }
    assert.ok(labels.length > 30, 'the labels were found');

    for (const language of ['en', 'bn', 'ar']) {
        assert.deepEqual(await missingLabels(language, labels), [], language);
    }
});

test('the dialogs say they are working in the reader language, not through a label Bangla and Arabic lack', async () => {
    // label.loading exists in English only; the fallback printed "Loading"
    // in the middle of a Bangla screen.
    for (const file of [DIALOG, 'resources/js/components/admin/wishlistBox/WishlistAddModalComponent.vue']) {
        assert.doesNotMatch(await read(file), /label\.loading/, file);
    }
});

test('the box is a text box that brings up the number pad, never a spinner', async () => {
    const source = await read(SHEET);

    // type="number" swallows a pasted "৳1,250" whole and scrolls the price
    // away under the mouse wheel.
    assert.doesNotMatch(source, /<input[^>]*type="number"/);
    assert.match(source, /<input[^>]*id="'price-box-' \+ index"[^>]*type="text"[^>]*inputmode="decimal"/);
});

test("the product page's Offer tab says when its offer is a price typed in the sheet", async () => {
    const source = await read('resources/js/components/admin/products/ProductShowComponent.vue');

    // Otherwise the tab shows a typed 1490 as "9.7% until 31-12-2099", and
    // pressing Save there quietly turns it into 1489.95.
    assert.match(source, /v-if="typedSpecial"[\s\S]{0,400}\$t\('price_sheet\.offer_tab_note', \{ price: typedSpecial \}\)/);
    assert.match(source, /this\.typedSpecial = res\.data\.data\.special_price/);
    assert.equal((source.match(/this\.typedSpecial = null;/g) || []).length, 2, 'forgotten after an offer is saved and after it is cleared');

    for (const language of ['en', 'bn', 'ar']) {
        assert.deepEqual(await missingLabels(language, ['price_sheet.offer_tab_note']), [], language);
    }
});

test('the campaign products page links to the sheet for that campaign', async () => {
    const source = await read('resources/js/components/admin/campaigns/product/CampaignProductListComponent.vue');

    assert.match(source, /name:\s*'admin\.priceSheet'/);
    assert.match(source, /query:\s*\{\s*campaign:\s*campaign\s*\}/);
});

test('the page and its store module are registered', async () => {
    assert.match(await read('resources/js/store/adminModules.js'), /import \{ priceSheet \} from "\.\/modules\/priceSheet";/);
    assert.match(await read('resources/js/router/modules/priceSheetRoutes.js'), /path:\s*"\/admin\/price-sheet"/);
    assert.match(await read('resources/js/router/modules/priceSheetRoutes.js'), /permissionUrl:\s*"price-sheet"/);
});
