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

// The home page hands over the API's answers for the sections under the hero
// (App\Support\HomeBootApi), each under the URL its section asks for. A URL
// that is one letter out is an answer nobody takes: the section asks the
// network after all and the visitor has downloaded the answer twice. So this
// runs the sections themselves - their own mounted(), their own stores - and
// holds the URLs they ask for to the list the PHP side is held to as well
// (tests/fixtures/home-boot-keys.json, BootApiTest).
test('the home sections ask for exactly the URLs HomeBootApi::keys() hands over, and a guest gets every one from the page', async () => {
    const { default: fs } = await import('node:fs/promises');
    const { default: vm } = await import('node:vm');
    const { transform } = await import('esbuild');
    const { parse } = await import('@vue/compiler-sfc');
    const { loadStoreModule, storeContext } = await import('./helpers/loadStoreModule.js');
    const { default: requestQuery } = await import('../../resources/js/services/requestQuery.js');
    const enums = {};
    for (const name of ['statusEnum', 'sliderPositionEnum', 'promotionTypeEnum']) {
        enums[name] = (await import(`../../resources/js/enums/modules/${name}.js`)).default;
    }

    const keys = JSON.parse(await fs.readFile(new URL('../fixtures/home-boot-keys.json', import.meta.url), 'utf8'));
    const page = { locale: 'en', responses: Object.fromEntries(keys.map(key => [key, { data: [] }])) };

    // axios as app.js sets it up: the request interceptor offers every request
    // to the page first (takeBootResponse) and only then to the network.
    const asked = [];
    const network = [];
    const axios = {
        get: async (url, config = {}) => {
            asked.push(url);
            const answer = takeBootResponse({ ...config, method: 'get', url }, { boot: page, ...guest });
            if (!answer) {
                network.push(url);
            }
            return { data: answer ?? { data: [] } };
        },
    };

    const stores = {};
    for (const name of ['frontendSlider', 'frontendProductCategory', 'frontendPromotion', 'frontendProductSection', 'frontendProduct', 'frontendProductBrand', 'frontendBenefit']) {
        const exported = await loadStoreModule(new URL(`../../resources/js/store/modules/frontend/${name}.js`, import.meta.url), {
            axios,
            appService: { requestHandler: requestQuery },
        });
        stores[name] = storeContext(exported[name]);
    }
    const $store = {
        dispatch(type, payload) {
            const [module, action] = type.split('/');
            return stores[module].dispatch(action, payload);
        },
    };

    // A section's own script. It gets the storefront's enums and the axios
    // above; what else it imports (Swiper, the components it draws with) plays
    // no part in asking for data.
    const section = async (name) => {
        const file = new URL(`../../resources/js/components/frontend/home/${name}.vue`, import.meta.url);
        const { descriptor } = parse(await fs.readFile(file, 'utf8'));
        const script = { exports: {} };
        vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs' })).code, {
            module: script,
            exports: script.exports,
            require: request => request === 'axios' ? axios : enums[request.split('/').pop()] ?? {},
        });
        return script.exports.default;
    };

    // Top to bottom, as HomeComponent lays them out (homeOrder.test.js).
    const sections = [
        'HomeBannerComponent', 'MobileSectionComponent', 'CategoryComponent', 'PromotionComponent', 'ProductSectionComponent',
        'MostPopularComponent', 'FlashSaleComponent', 'ProductBrandComponent', 'BenefitComponent',
    ];
    let settled = 0;
    for (const name of sections) {
        const component = await section(name);
        component.mounted.call({
            ...component.data(),
            ...component.methods,
            $store,
            $emit: (event) => { settled += event === 'settled'; },
            // ProductBrandComponent on the home page, not on /brands.
            showAll: false,
        });
    }
    for (let turn = 0; turn < 10; turn++) {
        await new Promise(resolve => setImmediate(resolve));
    }

    assert.deepEqual(asked, keys);
    assert.deepEqual(network, []);
    // Each answer was taken, and taken once.
    assert.deepEqual(page.responses, {});
    assert.equal(settled, sections.length);
});
