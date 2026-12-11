import { test } from 'node:test';
import assert from 'node:assert/strict';
import { loadStoreModule, storeContext } from './helpers/loadStoreModule.js';
import { read, templateErrors, missingIcons, labelsUsed, missingLabels, loadScript, instance, fakeStore, settle } from './helpers/adminScreen.js';

// The Wishlist Box (2026-11-16): "make wishlist box where can see customer
// wishlist and manual wishlist can be add" - the hearts customers pressed on
// the website and the wishes staff note down by hand, in one list.

const BOX = 'resources/js/components/admin/wishlistBox/WishlistBoxComponent.vue';
const ADD = 'resources/js/components/admin/wishlistBox/WishlistAddModalComponent.vue';
const SCREENS = [BOX, ADD];

const plain = (value) => JSON.parse(JSON.stringify(value));

const appService = {
    requestHandler: () => '',
    destroyConfirmation: () => Promise.resolve(),
    permissionChecker: () => true,
};
const alertService = { error() {}, success() {}, downloadError() {} };

const heart = { key: 'website-4', id: 4, source: 'website', customer_name: 'Rima Akter', product_id: 12, product_name: 'Aloe Gel', can_delete: false };
const note = { key: 'staff-4', id: 4, source: 'staff', customer_name: 'Mita', product_id: null, product_name: 'Laneige Lip Mask', can_delete: true };

// ------------------------------------------------------------------ the store

test('the store reads the box, its suggestions, and adds and removes a staff note', async () => {
    const calls = [];
    const axios = {
        get: (url) => { calls.push(['get', url]); return Promise.resolve({ data: { data: [], meta: { from: 1, to: 1, total: 1 } } }); },
        post: (url, body) => { calls.push(['post', url, body]); return Promise.resolve({ data: { data: {} } }); },
        delete: (url) => { calls.push(['delete', url]); return Promise.resolve({ data: {} }); },
    };
    const { wishlistBox } = await loadStoreModule(new URL('../../resources/js/store/modules/wishlistBox.js', import.meta.url), {
        axios,
        appService: { requestHandler: (payload) => '?' + new URLSearchParams(payload).toString() },
    });
    const context = storeContext(wishlistBox);

    await wishlistBox.actions.lists(context, { page: 1, source: 'staff' });
    await wishlistBox.actions.customers(context, 'rima akter');
    await wishlistBox.actions.products(context, 'aloe & more');
    await wishlistBox.actions.save(context, { customer_name: 'Mita', product_name: 'Lip Mask' });
    await wishlistBox.actions.destroy(context, { id: 4, search: { page: 1 } });

    assert.deepEqual(plain(calls.slice(0, 5)), [
        ['get', 'admin/wishlist-box?page=1&source=staff'],
        ['get', 'admin/wishlist-box/customers?search=rima%20akter'],
        ['get', 'admin/wishlist-box/products?search=aloe%20%26%20more'],
        ['post', 'admin/wishlist-box', { customer_name: 'Mita', product_name: 'Lip Mask' }],
        ['delete', 'admin/wishlist-box/4'],
    ]);
    assert.deepEqual(plain(calls[5]), ['get', 'admin/wishlist-box?page=1'], 'the list is read again after a delete');
});

// ------------------------------------------------------------------ the list

async function box(rows = [heart, note], answer) {
    const component = await loadScript(BOX, { appService, alertService });
    const store = fakeStore({
        'wishlistBox/lists': rows, 'wishlistBox/pagination': {}, 'wishlistBox/page': {},
    }, answer || (() => ({ data: { data: [] } })));

    return { page: instance(component, { store }), store };
}

test('the box opens on every wish, newest first as the server sends them', async () => {
    const { page, store } = await box();

    page.list();
    await settle();

    assert.deepEqual(plain(store.dispatched[0]), ['wishlistBox/lists', { paginate: 1, page: 1, per_page: 10, search: '', source: 'all' }]);
});

test('choosing a source or searching starts again from the first page', async () => {
    const { page, store } = await box();
    page.search.page = 3;

    page.search.source = 'staff';
    page.filter();
    await settle();

    assert.equal(store.dispatched[0][1].page, 1);
    assert.equal(store.dispatched[0][1].source, 'staff');
});

test('a staff note can be removed after a yes', async () => {
    const { page, store } = await box();

    page.destroy(note);
    await settle();

    assert.deepEqual(plain(store.dispatched[0]), ['wishlistBox/destroy', { id: 4, search: plain(page.search) }]);
});

test('a customer own heart is never removed from here', async () => {
    const { page, store } = await box();

    page.destroy(heart);
    await settle();

    assert.equal(store.dispatched.length, 0);
});

test('a wish for a product on the list links to that product, a typed one does not', async () => {
    const { page } = await box();

    assert.deepEqual(plain(page.productLink(heart)), { name: 'admin.product.show', params: { id: 12 } });
    assert.equal(page.productLink(note), null);
});

test('someone who may not open product pages gets the product name without a link', async () => {
    // The Wishlist Box is given to every staff role; the product page is
    // not. A cashier who followed the link was bounced by the route guard.
    const component = await loadScript(BOX, { appService: { ...appService, permissionChecker: (name) => name !== 'products' }, alertService });
    const page = instance(component, { store: fakeStore({ 'wishlistBox/lists': [heart], 'wishlistBox/pagination': {}, 'wishlistBox/page': {} }) });

    assert.equal(page.productLink(heart), null);
});

test('a saved wish closes the form and shows the list again', async () => {
    const { page, store } = await box();
    page.adding = true;

    page.added();
    await settle();

    assert.equal(page.adding, false);
    assert.equal(store.dispatched[0][0], 'wishlistBox/lists');
});

// ------------------------------------------------------------------ the add form

async function form(answer) {
    const component = await loadScript(ADD, { appService, alertService });
    const store = fakeStore({}, answer || ((name) => {
        if (name === 'wishlistBox/customers') return { data: { data: [{ id: 21, name: 'Rima Akter', phone: '+8801711111111' }] } };
        if (name === 'wishlistBox/products') return { data: { data: [{ id: 12, name: 'Aloe Gel', sku: '100012' }] } };
        return { data: { data: { key: 'staff-9' } } };
    }));

    return { modal: instance(component, { store }), store };
}

test('a typed customer and a typed product are sent as their names', async () => {
    const { modal } = await form();
    modal.form.customer_name = ' Mita ';
    modal.form.customer_phone = '01811111111';
    modal.form.product_name = 'Laneige Lip Mask';
    modal.form.note = 'the 20g jar';

    assert.deepEqual(plain(modal.payload()), {
        customer_name: 'Mita', customer_phone: '01811111111', product_name: 'Laneige Lip Mask', note: 'the 20g jar',
    });
});

test('a customer and a product picked from the suggestions are sent by id', async () => {
    const { modal, store } = await form();

    modal.form.customer_name = 'rim';
    modal.findCustomers();
    await settle();
    assert.deepEqual(plain(store.dispatched[0]), ['wishlistBox/customers', 'rim']);
    modal.pickCustomer(modal.customerOptions[0]);

    modal.form.product_name = 'alo';
    modal.findProducts();
    await settle();
    modal.pickProduct(modal.productOptions[0]);

    assert.equal(modal.form.customer_name, 'Rima Akter');
    assert.equal(modal.form.customer_phone, '+8801711111111');
    assert.equal(modal.form.product_name, 'Aloe Gel');
    assert.deepEqual(plain(modal.customerOptions), []);
    assert.deepEqual(plain(modal.payload()), { user_id: 21, product_id: 12 });
});

test('typing over a picked name lets go of the pick', async () => {
    const { modal } = await form();
    modal.pickCustomer({ id: 21, name: 'Rima Akter', phone: '+8801711111111' });
    modal.pickProduct({ id: 12, name: 'Aloe Gel', sku: '100012' });

    modal.form.customer_name = 'Rima Akter (sister)';
    modal.customerTyped();
    modal.form.product_name = 'Aloe Gel 300ml';
    modal.productTyped();

    assert.equal(modal.customer, null);
    assert.equal(modal.product, null);
    assert.deepEqual(plain(modal.payload()), {
        customer_name: 'Rima Akter (sister)', customer_phone: '+8801711111111', product_name: 'Aloe Gel 300ml',
    });
});

test('fewer than two letters asks for no suggestions', async () => {
    const { modal, store } = await form();

    modal.form.customer_name = 'r';
    modal.findCustomers();
    modal.form.product_name = ' ';
    modal.findProducts();
    await settle();

    assert.equal(store.dispatched.length, 0);
});

test('saving sends the wish and tells the page', async () => {
    const { modal, store } = await form();
    modal.form.customer_name = 'Mita';
    modal.form.product_name = 'Lip Mask';

    modal.submit();
    await settle();

    assert.deepEqual(plain(store.dispatched[0]), ['wishlistBox/save', { customer_name: 'Mita', product_name: 'Lip Mask' }]);
    assert.deepEqual(plain(modal.emitted), [['saved', { key: 'staff-9' }]]);
    assert.equal(modal.saving, false);
});

test('what the shop refuses is shown under its field', async () => {
    const { modal } = await form(() => {
        throw { response: { data: { errors: { customer_name: ['The customer name field is required when user id is not present.'] } } } };
    });

    modal.submit();
    await settle();

    assert.match(modal.errors.customer_name[0], /required/);
    assert.deepEqual(modal.emitted, []);
    assert.equal(modal.saving, false);
});

// ------------------------------------------------------------------ the screens themselves

test('the wishlist box screens compile', async () => {
    for (const file of SCREENS) {
        assert.deepEqual(await templateErrors(file), [], file);
    }
});

test('every icon the wishlist box screens name has a glyph', async () => {
    for (const file of SCREENS) {
        assert.deepEqual(await missingIcons(file), [], file);
    }
});

test('no wishlist box screen leans on the undefined d-block class', async () => {
    for (const file of SCREENS) {
        assert.doesNotMatch(await read(file), /\bd-block\b/, file);
    }
});

test('every label the wishlist box prints exists in English, Bangla and Arabic', async () => {
    const labels = ['menu.wishlist_box'];
    for (const file of SCREENS) {
        labels.push(...await labelsUsed(file, ['wishlist_box']));
    }
    assert.ok(labels.length > 15, 'the labels were found');

    for (const language of ['en', 'bn', 'ar']) {
        assert.deepEqual(await missingLabels(language, labels), [], language);
    }
});

test('the page and its store module are registered', async () => {
    assert.match(await read('resources/js/store/adminModules.js'), /import \{ wishlistBox \} from "\.\/modules\/wishlistBox";/);
    assert.match(await read('resources/js/router/modules/wishlistBoxRoutes.js'), /path:\s*"\/admin\/wishlist-box"/);
    assert.match(await read('resources/js/router/modules/wishlistBoxRoutes.js'), /permissionUrl:\s*"wishlist-box"/);
});
