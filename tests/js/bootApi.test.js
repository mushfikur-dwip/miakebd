import { test } from 'node:test';
import assert from 'node:assert/strict';
import { takeBootResponse, bootAdapter } from '../../resources/js/services/bootApi.js';

const KEY = 'frontend/product/show/toner?slug=toner&review_limit=3';
const answer = { data: { slug: 'toner', wishlist: false } };
const boot = () => ({ locale: 'en', responses: { [KEY]: answer } });
const guest = { guest: true, language: undefined };

test('a guest gets the inlined answer for the exact URL, once', () => {
    const page = boot();
    assert.deepEqual(takeBootResponse({ method: 'get', url: KEY }, { boot: page, ...guest }), answer);
    assert.equal(takeBootResponse({ method: 'get', url: KEY }, { boot: page, ...guest }), null);
});

test('any other URL goes to the network', () => {
    const page = boot();
    assert.equal(takeBootResponse({ method: 'get', url: 'frontend/product/show/toner' }, { boot: page, ...guest }), null);
    assert.equal(takeBootResponse({ method: 'get', url: KEY + '&x=1' }, { boot: page, ...guest }), null);
    assert.equal(takeBootResponse({ method: 'get', url: KEY, params: { a: 1 } }, { boot: page, ...guest }), null);
});

test('only GET requests are answered from the page', () => {
    assert.equal(takeBootResponse({ method: 'post', url: KEY }, { boot: boot(), ...guest }), null);
});

test('a logged-in visitor asks the server (their wishlist is not in the page)', () => {
    assert.equal(takeBootResponse({ method: 'get', url: KEY }, { boot: boot(), guest: false }), null);
});

test('only in the language the page was rendered in; unset means English', () => {
    assert.equal(takeBootResponse({ method: 'get', url: KEY }, { boot: boot(), guest: true, language: 'bn' }), null);
    assert.deepEqual(takeBootResponse({ method: 'get', url: KEY }, { boot: boot(), guest: true, language: 'en' }), answer);
    assert.deepEqual(takeBootResponse({ method: 'get', url: KEY }, { boot: boot(), guest: true, language: null }), answer);
});

test('no boot data, or a broken entry, changes nothing', () => {
    assert.equal(takeBootResponse({ method: 'get', url: KEY }, { boot: undefined, ...guest }), null);
    assert.equal(takeBootResponse({ method: 'get', url: KEY }, { boot: { responses: { [KEY]: 'x' } }, ...guest }), null);
});

test('the adapter answers like a real 200', async () => {
    const config = { url: KEY };
    const res = await bootAdapter(answer)(config);
    assert.equal(res.status, 200);
    assert.deepEqual(res.data, answer);
    assert.equal(res.config, config);
});

test('the product store asks for exactly the URL RootController::productBootApi() inlines', async () => {
    const { loadStoreModule, storeContext } = await import('./helpers/loadStoreModule.js');
    // appService.requestHandler is requestQuery (services/appService.js).
    const { default: requestQuery } = await import('../../resources/js/services/requestQuery.js');
    const urls = [];
    const { frontendProduct } = await loadStoreModule(new URL('../../resources/js/store/modules/frontend/frontendProduct.js', import.meta.url), {
        axios: { get: async (url) => { urls.push(url); return { data: { data: { images: [], reviews: [], videos: [], seo: null } } }; } },
        appService: { requestHandler: requestQuery },
    });
    // ProductDetailsComponent's props.search for /product/toner.
    await storeContext(frontendProduct).dispatch('show', { slug: 'toner', review_limit: 3 });
    assert.deepEqual(urls, [KEY]);
});

test('the hero slider asks for exactly the URL RootController::heroBootApi() inlines', async () => {
    const { loadStoreModule, storeContext } = await import('./helpers/loadStoreModule.js');
    const { default: requestQuery } = await import('../../resources/js/services/requestQuery.js');
    const { default: statusEnum } = await import('../../resources/js/enums/modules/statusEnum.js');
    const { default: sliderPositionEnum } = await import('../../resources/js/enums/modules/sliderPositionEnum.js');
    const urls = [];
    const { frontendSlider } = await loadStoreModule(new URL('../../resources/js/store/modules/frontend/frontendSlider.js', import.meta.url), {
        axios: { get: async (url) => { urls.push(url); return { data: { data: [] } }; } },
        appService: { requestHandler: requestQuery },
    });
    // SliderComponent's sliderProps.search.
    await storeContext(frontendSlider).dispatch('lists', {
        paginate: 0, order_column: 'id', order_type: 'desc', status: statusEnum.ACTIVE, position: sliderPositionEnum.HERO,
    });
    assert.deepEqual(urls, ['frontend/slider?paginate=0&order_column=id&order_type=desc&status=5&position=5']);
});
