import { test } from 'node:test';
import assert from 'node:assert/strict';
import { loadVueComponent } from './helpers/loadVueComponent.js';
import { loadStoreModule, storeContext } from './helpers/loadStoreModule.js';

// Storefront faults from the 2026-10-24 audit, each exercised on the real
// component method so it cannot come back.

const component = (path) => loadVueComponent(new URL('../../resources/js/components/' + path, import.meta.url));

/** data() the way Vue calls it: with $t on hand. */
const data = (sfc) => sfc.data.call({ $t: (key) => key });

/** Values built inside the component sandbox belong to another realm; compare them as plain data. */
const plain = (value) => JSON.parse(JSON.stringify(value));

/** A promise that never settles: the method's own .then/.catch must not run. */
const pending = () => new Promise(() => {});

// ---- the review form ---------------------------------------------------------

test('opening the review form for a new product forgets an abandoned edit', async () => {
    const review = await component('frontend/account/review/ProductReviewComponent.vue');
    const dispatched = [];
    const ctx = {
        ...data(review), ...review.methods,
        $route: { params: { slug: 'serum' } },
        $store: { getters: {}, dispatch: (action) => { dispatched.push(action); return pending(); } },
    };

    review.mounted.call(ctx);
    assert.equal(dispatched[0], 'frontendProductReview/reset', 'a fresh form starts with no review being edited');

    dispatched.length = 0;
    review.unmounted.call(ctx);
    assert.deepEqual(dispatched, ['frontendProductReview/reset'], 'leaving the form forgets the edit');
});

test('editing a review marks the store through its action, not by poking the getter', async () => {
    const review = await component('frontend/account/review/ProductReviewComponent.vue');
    const dispatched = [];
    const ctx = {
        ...data(review), ...review.methods,
        $route: { params: { slug: 'serum', id: 3 } },
        $store: {
            getters: {},
            dispatch: (action, payload) => {
                dispatched.push([action, payload]);
                return action === 'frontendProductReview/show'
                    ? Promise.resolve({ data: { data: { id: 3, star: 4, review: 'Nice', images: [] } } })
                    : pending();
            },
        },
    };

    ctx.reviewShow();
    await new Promise((resolve) => setTimeout(resolve, 0));

    assert.deepEqual(plain(dispatched.find(([action]) => action === 'frontendProductReview/edit')), ['frontendProductReview/edit', 3]);
});

test('saving a review sends only newly chosen files, never the stored pictures', async () => {
    const review = await component('frontend/account/review/ProductReviewComponent.vue');
    let form = null;
    const ctx = {
        ...data(review), ...review.methods,
        productData: { id: 7 }, activeRate: 4,
        $route: { params: { slug: 'serum', id: 3 } }, $t: (key) => key, $router: { push() {} },
        $store: {
            getters: { 'frontendProductReview/temp': { temp_id: 3, isEditing: true } },
            dispatch: (action, payload) => { form = payload.form; return pending(); },
        },
    };
    ctx.props.form.review = 'Lovely';
    ctx.images = {
        0: 'https://suglow.com/storage/12/old.jpg',
        1: new File(['x'], 'new.jpg', { type: 'image/jpeg' }),
        2: null,
    };

    ctx.save();

    assert.deepEqual(plain(form.getAll('images[]').map((file) => file.name)), ['new.jpg']);
    assert.equal(form.get('star'), '4');
    assert.equal(form.get('review'), 'Lovely');
});

// ---- the product listing ----------------------------------------------------

async function listing(route) {
    const product = await component('frontend/product/ProductComponent.vue');
    const sent = [];
    const ctx = {
        ...data(product), ...product.methods,
        categorySlug: route.params.slug || null,
        $route: route,
        $store: {
            dispatch: (action, payload) => {
                sent.push([action, JSON.parse(JSON.stringify(payload))]);
                return Promise.resolve({ data: { data: { max_price: 900 } } });
            },
        },
    };

    return { ctx, sent, form: () => sent.find(([action]) => action === 'frontendProduct/categoryWiseProducts')[1] };
}

test('a new listing starts from page one with no price range or ticked filters', async () => {
    const { ctx, form } = await listing({ params: { slug: 'face-wash' }, query: {} });
    Object.assign(ctx.productSearchForm, { page: 4, min_price: 100, max_price: 300, variation: JSON.stringify([{ attribute: 1, option: 2 }]) });
    ctx.productVariations = [{ attribute: 1, option: 2 }];
    ctx.productBrands = [9];

    ctx.ancestorsAndSelf();

    assert.equal(form().page, 1);
    assert.equal(form().min_price, null);
    assert.equal(form().max_price, null);
    assert.deepEqual(form().variation, []);
    assert.deepEqual(plain(ctx.productVariations), []);
    assert.deepEqual(plain(ctx.productBrands), []);
    assert.equal(form().category, 'face-wash');
});

test('the listing honours ?sort= from the quick links and ignores anything else', async () => {
    const newest = await listing({ params: {}, query: { sort: 'newest' } });
    newest.ctx.ancestorsAndSelf();
    assert.equal(newest.form().sort_by, 'newest');
    assert.equal(newest.ctx.productSortBy, 'newest', 'the sort radio shows the choice');

    const unknown = await listing({ params: {}, query: { sort: 'best-selling' } });
    unknown.ctx.ancestorsAndSelf();
    assert.equal(unknown.form().sort_by, null);
});

// ---- the return request -----------------------------------------------------

const lines = () => [
    { product_id: 5, variation_id: 11, is_refundable: true, quantity: 1, order_quantity: 1, price: 100, total: 100, tax: 0, has_variation: true, variation_names: 'Size: 50ml' },
    { product_id: 5, variation_id: 12, is_refundable: true, quantity: 1, order_quantity: 1, price: 150, total: 150, tax: 0, has_variation: true, variation_names: 'Size: 100ml' },
];

test('select all keeps both variants of the same product', async () => {
    const request = await component('frontend/account/returnOrders/ReturnOrderRequestComponent.vue');
    const ctx = { ...data(request), ...request.methods };
    const products = lines();

    ctx.isAllReturn = true;
    ctx.selectAll({}, products);

    assert.deepEqual(plain(ctx.products).map((p) => p.variation_id), [11, 12]);
    assert.deepEqual(plain(products.map((p) => p.isReturn)), [true, true]);
});

test('unticking one variant leaves the other variant selected', async () => {
    const request = await component('frontend/account/returnOrders/ReturnOrderRequestComponent.vue');
    const ctx = { ...data(request), ...request.methods };
    const products = lines();

    ctx.selectProduct({ target: { checked: true } }, 0, products[0]);
    ctx.selectProduct({ target: { checked: true } }, 1, products[1]);
    // The second size comes off; matching on the product alone removed the first.
    ctx.selectProduct({ target: { checked: false } }, 1, products[1]);

    assert.deepEqual(plain(ctx.products).map((p) => p.variation_id), [11]);
});

test('a quantity change reaches the variant it was typed for', async () => {
    const request = await component('frontend/account/returnOrders/ReturnOrderRequestComponent.vue');
    const ctx = { ...data(request), ...request.methods };
    const products = lines().map((line) => ({ ...line, quantity: 2, order_quantity: 3 }));

    ctx.selectProduct({ target: { checked: true } }, 0, products[0]);
    ctx.selectProduct({ target: { checked: true } }, 1, products[1]);
    ctx.quantityDecrement(1, products[1]);

    assert.equal(ctx.products.find((p) => p.variation_id === 12).quantity, 1);
    assert.equal(ctx.products.find((p) => p.variation_id === 11).quantity, 2);
});

// ---- the mobile menu's quick links -------------------------------------------

test('the mobile quick links open listings that really filter', async () => {
    const menu = await component('layouts/frontend/FrontendMobileCategoryComponent.vue');
    const routes = plain(Object.fromEntries(data(menu).quickActions.map((action) => [action.name, action.route])));

    assert.deepEqual(routes['Best Selling'], { name: 'frontend.mostPopular.products' });
    assert.deepEqual(routes['New Arrivals'], { name: 'frontend.product', query: { sort: 'newest' } });
    assert.deepEqual(routes['Special Offers'], { name: 'frontend.offers' });
    assert.deepEqual(routes['My Wishlist'], { name: 'frontend.wishlist' });
});

// ---- the OTP proof -----------------------------------------------------------

test('the verify steps keep the proof the server hands out, and reset forgets it', async () => {
    const { auth } = await loadStoreModule(new URL('../../resources/js/store/modules/auth.js', import.meta.url), {
        axios: { post: () => Promise.resolve({ data: { status: true, proof: 'proof-123' } }) },
    });

    for (const action of ['verifyPhone', 'verifyEmail', 'forgotPasswordVerifyPhone', 'forgotPasswordVerifyEmail']) {
        const ctx = storeContext(auth);
        await ctx.dispatch(action, { phone: '1712345678' });
        assert.equal(ctx.state.otpProof, 'proof-123', action);
        ctx.commit('reset');
        assert.equal(ctx.state.otpProof, null);
    }
});

test('the signup verify screen registers and logs in with the proof', async () => {
    const verify = await component('frontend/auth/SignupVerifyComponent.vue');
    const sent = {};
    const ctx = {
        ...data(verify), ...verify.methods,
        $store: {
            getters: { 'frontendSignup/formData': { name: 'Rima', phone: '1712345678', country_code: '+880' }, otpProof: 'proof-123' },
            dispatch: (action, payload) => {
                sent[action] = payload;
                return action === 'frontendSignup/signup' ? Promise.resolve({ data: { message: 'ok' } }) : pending();
            },
        },
    };

    ctx.signup();
    await new Promise((resolve) => setTimeout(resolve, 0));

    assert.equal(sent['frontendSignup/signup'].proof, 'proof-123');
    assert.equal(sent['frontendSignup/signup'].phone, '1712345678');
    assert.equal(sent['signupLoginVerify'].proof, 'proof-123');
});

test('the reset screen sends the proof with the new password', async () => {
    const reset = await component('frontend/auth/ResetPasswordComponent.vue');
    let sent = null;
    const ctx = {
        ...data(reset), ...reset.methods,
        $store: { getters: { otpProof: 'proof-123' }, dispatch: (action, payload) => { sent = payload; return pending(); } },
    };
    Object.assign(ctx.form, { phone: '1712345678', country_code: '+880', password: 'brand-new-1', password_confirmation: 'brand-new-1' });

    ctx.save();

    assert.equal(sent.proof, 'proof-123');
    assert.equal(sent.password, 'brand-new-1');
});
