import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';
import { transform } from 'esbuild';
import { parse } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as adviserArt from '../../resources/js/services/adviser/adviserArt.js';
import * as adviserContact from '../../resources/js/services/adviser/adviserContact.js';
import * as adviserMoods from '../../resources/js/services/adviser/adviserMoods.js';
import * as adviserQuiz from '../../resources/js/services/adviser/adviserQuiz.js';
import * as adviserSheet from '../../resources/js/services/adviser/adviserSheet.js';
import * as adviserTalk from '../../resources/js/services/adviser/adviserTalk.js';
import * as adviserWords from '../../resources/js/services/adviser/adviserWords.js';
import * as cardCartLineModule from '../../resources/js/services/cardCartLine.js';
import { cardCartLine } from '../../resources/js/services/cardCartLine.js';
import { sheetStyle } from '../../resources/js/services/adviser/adviserSheet.js';
import { loadStoreModule, storeContext } from './helpers/loadStoreModule.js';

// The mascot's chat panel (2026-12-05): the quiz, typed search, her product
// cards, "Add all", "Talk to a person", her portrait and what she remembers.
// It arrives as its own chunk on the launcher's first tap.

const root = fileURLToPath(new URL('../../', import.meta.url));
const read = (file) => fs.readFileSync(root + file, 'utf8');
const folder = 'resources/js/components/frontend/adviser/';

const files = {
    panel: read(folder + 'AdviserPanelComponent.vue'),
    portrait: read(folder + 'AdviserPortraitComponent.vue'),
    card: read(folder + 'AdviserProductCardComponent.vue'),
};
const parts = Object.fromEntries(Object.entries(files).map(([name, source]) => [name, parse(source).descriptor]));
const templates = Object.fromEntries(Object.entries(parts).map(([name, descriptor]) => [name, descriptor.template.content]));
const en = JSON.parse(read('resources/js/languages/en.json'));
const { frontendCart } = await loadStoreModule(new URL('../../resources/js/store/modules/frontend/frontendCart.js', import.meta.url));

// ---------------------------------------------------------------------------
// A component with the browser, the server and the trackers stood in for.

async function load(name, { api = {}, storage = null, viewport = null, saved = [], width = 400, lessMotion = false, signedIn = false } = {}) {
    const events = [];
    const pixels = [];
    const alerts = [];
    const routes = [];
    const emitted = [];
    const listeners = {};
    const memory = {
        saved: saved.slice(),
        notice: false,
        load: () => memory.saved.slice(),
        save: (messages) => { memory.saved = JSON.parse(JSON.stringify(messages)); },
        noticeSeen: () => memory.notice,
        markNotice: () => { memory.notice = true; },
        visitorToken: null,
        talkToken: null,
        visitor: () => memory.visitorToken,
        setVisitor: (token) => { memory.visitorToken = token; },
        conversation: () => memory.talkToken,
        setConversation: (token) => { memory.talkToken = token || null; },
    };
    const window = {
        innerWidth: width,
        innerHeight: 800,
        visualViewport: viewport,
        matchMedia: () => ({ matches: lessMotion }),
        addEventListener: (event, callback) => { listeners[event] = callback; },
        removeEventListener: (event) => { delete listeners[event]; },
        setInterval: () => 1,
        clearInterval: () => {},
        setTimeout: () => 1,
        clearTimeout: () => {},
    };
    const script = { exports: {} };

    vm.runInNewContext((await transform(parts[name].script.content, { format: 'cjs' })).code, {
        module: script, exports: script.exports,
        window, document: { createElement: () => ({}), addEventListener: (event, callback) => { listeners[event] = callback; }, removeEventListener: (event) => { delete listeners[event]; } },
        navigator: {},
        setTimeout: () => 1,
        require(path) {
            if (path === 'vue') return Vue;
            if (path.endsWith('/adviserApi.js')) {
                return {
                    __esModule: true,
                    default: {
                        routine: (params) => { events.push(['routine', params]); return api.routine ? api.routine(params) : Promise.resolve({ mood: 'found', steps: [] }); },
                        find: (params) => { events.push(['find', params]); return api.find ? api.find(params) : Promise.resolve({ mood: 'found', products: [] }); },
                        search: (term) => { events.push(['search', term]); return api.search ? api.search(term) : Promise.resolve([]); },
                        event: (event) => { events.push(['event', event]); return Promise.resolve(true); },
                        // Asked for once when she opens: not a step of the chat, so not in `events`.
                        faq: () => (api.faq ? api.faq() : Promise.resolve([])),
                        chat: (body) => { events.push(['chat', body]); return api.chat ? api.chat(body) : Promise.resolve({ state: 'off', conversation: null, visitor: null }); },
                        more: (body) => { events.push(['more', body]); return api.more ? api.more(body) : Promise.resolve({ state: 'fallback', conversation: null, visitor: null }); },
                    },
                };
            }
            if (path.endsWith('/adviserMemory.js')) return { createMemory: () => memory, browserStorage: () => storage };
            if (path.endsWith('/adviserArt.js')) return adviserArt;
            if (path.endsWith('/adviserContact.js')) return adviserContact;
            if (path.endsWith('/adviserMoods.js')) return adviserMoods;
            if (path.endsWith('/adviserQuiz.js')) return adviserQuiz;
            if (path.endsWith('/adviserSheet.js')) return adviserSheet;
            if (path.endsWith('/adviserTalk.js')) return adviserTalk;
            if (path.endsWith('/adviserWords.js')) return adviserWords;
            if (path.endsWith('/cardCartLine.js')) return cardCartLineModule;
            if (path.endsWith('/pixelService')) return { __esModule: true, default: { addToCart: (product, quantity) => pixels.push([product.id, quantity]) } };
            if (path.endsWith('/alertService')) return { __esModule: true, default: { success: (message) => alerts.push(['success', message]), error: (message) => alerts.push(['error', message]) } };
            return {};
        },
    });

    const component = script.exports.default;
    const cart = storeContext(frontendCart, { frontendSetting: { lists: {} }, frontendOrderArea: { lists: [] } });
    const dispatched = [];
    const getters = {
        'frontendSetting/lists': { adviser_status: 5, adviser_name_bn: 'আভা', adviser_name_en: 'Abha', company_phone: '1712345678', company_calling_code: '+880' },
        'frontendProductCategory/trees': [],
        authStatus: signedIn,
        get 'frontendCart/lists'() { return cart.state.lists; },
    };

    function mount(props = {}) {
        const ctx = {
            ...(component.data ? component.data() : {}),
            ...props,
            $t: (key, params) => (params ? key + ' ' + JSON.stringify(params) : key),
            $i18n: { locale: 'en' },
            $nextTick: (callback) => callback && callback(),
            $refs: {},
            $emit: (...args) => emitted.push(args),
            $router: { push: (route) => { routes.push(route); return Promise.resolve(); } },
            $store: {
                getters,
                dispatch: (action, payload) => {
                    dispatched.push([action, payload]);
                    if (action === 'frontendCart/lists') return cart.dispatch('lists', payload);
                    throw new Error('Unexpected action: ' + action);
                },
            },
        };
        for (const [key, method] of Object.entries(component.methods || {})) {
            ctx[key] = method.bind(ctx);
        }
        for (const [key, getter] of Object.entries(component.computed || {})) {
            Object.defineProperty(ctx, key, { get: () => getter.call(ctx), configurable: true });
        }
        component.created?.call(ctx);
        component.mounted?.call(ctx);
        return ctx;
    }

    return { component, mount, events, pixels, alerts, routes, emitted, listeners, memory, cart, dispatched, getters, window };
}

const product = (id, extra = {}) => ({
    id, name: 'Product ' + id, slug: 'product-' + id, cover: `/p${id}.jpg`, sku: 'SKU' + id, stock: 10,
    is_offer: false, flat_price: 500, flat_discounted_price: 500, currency_price: '৳500.00', discounted_price: '৳500.00',
    discount: 0, taxes: [], shipping: {}, maximum_purchase_quantity: 5, has_variations: false,
    ...extra,
});
const eventsOf = (page) => page.events.filter(([kind]) => kind === 'event').map(([, name]) => name);
const settle = () => new Promise((resolve) => setImmediate(resolve));
// The components run in their own context, so what they build is compared
// as plain data.
const plain = (value) => JSON.parse(JSON.stringify(value));
const ids = (panel) => plain(panel.chips.map((chip) => chip.id));
const kinds = (panel) => plain(panel.messages.map((message) => message.kind));

// ---------------------------------------------------------------------------
// Her product card.

test('her card adds the shop card\'s line, and tells the trackers only once the cart has it', async () => {
    const page = await load('card');
    const card = page.mount({ product: product(7) });

    const adding = card.add();
    assert.deepEqual(page.pixels, [], 'nothing reported before the cart answers');
    assert.equal(await adding, true);

    assert.equal(page.dispatched.length, 1);
    assert.equal(page.dispatched[0][0], 'frontendCart/lists');
    assert.deepEqual(JSON.parse(JSON.stringify(page.dispatched[0][1])), JSON.parse(JSON.stringify(cardCartLine(product(7)))));
    assert.deepEqual(page.pixels, [[7, 1]]);
    // No toast: the shop's toast opens at the bottom of a phone screen, on
    // top of her text box. The button itself says "Added", and she cheers.
    assert.deepEqual(page.alerts, []);
    assert.equal(card.added, true);
    assert.deepEqual(page.emitted, [['added', card.product]]);
});

test('a product with sizes or shades never reaches the cart from her card', async () => {
    const page = await load('card');
    const card = page.mount({ product: product(7, { has_variations: true }) });

    assert.equal(await card.add(), false);
    assert.equal(await card.buy(), false);
    assert.deepEqual(page.dispatched, []);
    assert.deepEqual(page.pixels, []);
    assert.match(templates.card, /adviser\.choose_options/);
});

test('a product the shop has run out of is refused in the shop card\'s own words', async () => {
    const page = await load('card');
    const card = page.mount({ product: product(7, { stock: 0 }) });

    assert.equal(await card.add(), false);
    assert.deepEqual(page.pixels, []);
    assert.deepEqual(page.alerts, [['error', 'message.stock_out']]);
    assert.deepEqual(page.emitted, []);
});

test('Buy Now adds one unit and opens checkout; a second Buy Now does not add a second unit', async () => {
    const page = await load('card');
    const card = page.mount({ product: product(7) });

    assert.equal(await card.buy(), true);
    assert.equal(page.cart.state.lists.length, 1);
    assert.equal(page.cart.state.lists[0].quantity, 1);
    assert.deepEqual(plain(page.routes), [{ name: 'frontend.checkout.checkout' }]);
    assert.deepEqual(page.pixels, [[7, 1]]);
    assert.deepEqual(page.emitted, [['bought', card.product]]);

    assert.equal(await card.buy(), true);
    assert.equal(page.cart.state.lists[0].quantity, 1);
    assert.deepEqual(page.pixels, [[7, 1]]);
});

test('two taps on Add to Cart while the first is running add once', async () => {
    const page = await load('card');
    const card = page.mount({ product: product(7) });

    const [first, second] = await Promise.all([card.add(), card.add()]);

    assert.deepEqual([first, second], [true, false]);
    assert.equal(page.cart.state.lists[0].quantity, 1);
});

test('the photo and the name open the product page and say so', () => {
    const links = [...templates.card.matchAll(/<router-link\b[^>]*>/g)].map((match) => match[0]);

    assert.ok(links.length >= 2);
    for (const link of links) {
        assert.match(link, /:to="link"/);
        assert.match(link, /@click="\$emit\('opened', product\)"/);
    }
    assert.match(parts.card.script.content, /name: "frontend\.product\.details"/);
});

test('her card shows the offer price with the old one struck through', () => {
    assert.match(templates.card, /product\.is_offer \? product\.discounted_price : product\.currency_price/);
    assert.match(templates.card, /<del v-if="product\.is_offer"/);
    assert.match(templates.card, /width="64" height="64"/, 'the photo has its size written on it');
});

// ---------------------------------------------------------------------------
// Her portrait.

test('a phone that refuses to play clips gets stills for the rest of the visit', async () => {
    const page = await load('portrait');
    const portrait = page.mount({ mood: { pose: 'hello', loop: false, still: false, tick: false } });
    const refusal = Object.assign(new Error('play() failed because the user didn\'t interact'), { name: 'NotAllowedError' });

    assert.equal(portrait.clip, '/images/art/mascot-hello.mp4');
    portrait.$refs.clip = { play: () => Promise.reject(refusal) };
    portrait.start();
    await settle();

    assert.equal(portrait.stillsOnly, true);
    assert.equal(portrait.clip, null);
    assert.deepEqual(page.emitted, [['refused']]);
    assert.match(templates.portrait, /<video v-if="clip"/, 'no clip, no <video>: the still underneath is what shows');
    assert.match(templates.portrait, /<img :src="still"/);
});

test('a clip that was only interrupted by the next one is not a refusal', async () => {
    const page = await load('portrait');
    const portrait = page.mount({ mood: { pose: 'hello', loop: false, still: false, tick: false } });

    portrait.$refs.clip = { play: () => Promise.reject(Object.assign(new Error('interrupted'), { name: 'AbortError' })) };
    portrait.start();
    await settle();

    assert.equal(portrait.stillsOnly, false);
    assert.deepEqual(page.emitted, []);
});

test('a clip is muted and inline before it is asked to play', async () => {
    const page = await load('portrait');
    const portrait = page.mount({ mood: { pose: 'idle', loop: true, still: false, tick: false } });
    const order = [];
    const video = { play: () => { order.push(['play', video.muted, video.playsInline]); return Promise.resolve(); } };

    portrait.$refs.clip = video;
    portrait.start();

    assert.deepEqual(order, [['play', true, true]]);
});

test('a still pose, and a pose without a clip, show the picture only', async () => {
    const page = await load('portrait');

    assert.equal(page.mount({ mood: { pose: 'handover', loop: false, still: true, tick: false } }).clip, null);
    assert.equal(page.mount({ mood: { pose: 'oops', loop: false, still: true, tick: false } }).still, '/images/art/mascot-oops.webp');
    assert.equal(page.mount({ mood: { pose: 'hello', loop: false, still: false, tick: false } }).still, '/images/art/mascot-idle.webp');
});

test('every clip is silent, inline and without controls', () => {
    const videos = [...Object.values(templates).join('\n').matchAll(/<video\b[^>]*>/g)].map((match) => match[0]);

    assert.equal(videos.length, 1, 'her portrait is the only video');
    for (const video of videos) {
        assert.match(video, /\bmuted\b/);
        assert.match(video, /\bplaysinline\b/);
        assert.doesNotMatch(video, /\bcontrols\b/);
        assert.match(video, /disablepictureinpicture/);
        assert.match(video, /@ended="\$emit\('ended', mood\.pose\)"/);
    }
});

test('the gold tick is drawn over the portrait while the mood says so', () => {
    assert.match(templates.portrait, /v-if="mood\.tick"/);
});

// ---------------------------------------------------------------------------
// The panel: what a shopper meets, in order.

test('the header names her, labels her AI, and the honesty line sits under the text box', () => {
    const header = templates.panel.slice(templates.panel.indexOf('<header'), templates.panel.indexOf('</header>'));
    const footer = templates.panel.slice(templates.panel.indexOf('<footer'), templates.panel.indexOf('</footer>'));

    assert.match(header, /<AdviserPortraitComponent/);
    assert.match(header, /\{\{ name \}\}/);
    assert.match(header, /adviser\.ai_label/);
    assert.match(header, /adviser\.close/);

    assert.ok(footer.indexOf('adviser.honesty') > footer.indexOf('<input'), 'under the text box');
    assert.match(footer, /v-if="notice"/);
    assert.doesNotMatch(footer, /type="checkbox"/, 'a notice, not a tick box');
});

test('a new chat opens with her greeting and the four ways in', async () => {
    const page = await load('panel');
    const panel = page.mount({ open: false });

    assert.deepEqual(kinds(panel), ['greeting']);
    assert.match(panel.greeting, /AI skincare adviser/);
    assert.deepEqual(ids(panel), ['skin', 'hair', 'find']);

    page.getters['frontendProductCategory/trees'] = [{ slug: 'skin-care' }, { slug: 'fashion' }];
    assert.deepEqual(ids(panel), ['skin', 'hair', 'find', 'fashion']);
    assert.deepEqual(JSON.parse(JSON.stringify(panel.chips[3].to)), { name: 'frontend.fashion' });
});

test('the skin routine asks skin type, up to two concerns and a budget, then fetches', async () => {
    const reply = {
        mood: 'found', kind: 'skin', budget: 2500, within_budget: true, total_flat: 1500, total_currency: '৳1,500.00',
        steps: [{ step: 'cleanser', fits: true, more_url: '/product-type/face-wash', products: [product(1), product(2)] }],
    };
    const page = await load('panel', { api: { routine: () => Promise.resolve(reply) } });
    const panel = page.mount({ open: true });
    const tap = (id) => panel.choose(panel.chips.find((chip) => chip.id === id));

    tap('skin');
    assert.deepEqual(ids(panel), ['oily', 'dry', 'combination', 'sensitive', 'unsure', 'cancel']);

    tap('oily');
    assert.deepEqual(ids(panel), ['acne', 'dark_spots', 'dryness', 'oil_pores', 'redness', 'fine_lines', 'any', 'cancel']);

    tap('acne');
    assert.deepEqual(ids(panel), ['dark_spots', 'dryness', 'oil_pores', 'redness', 'fine_lines', 'done', 'cancel']);

    tap('dark_spots');
    assert.deepEqual(ids(panel), ['1000', '2500', '5000', '0', 'cancel'], 'two is the most: straight on to the budget');

    tap('2500');
    assert.equal(panel.busy, true);
    assert.equal(panel.mood.pose, 'thinking');
    assert.equal(panel.chips.length, 0, 'nothing to tap while she fetches');
    await settle();

    assert.deepEqual(page.events.find(([kind]) => kind === 'routine')[1], { kind: 'skin', skin: 'oily', concern: 'acne.brightening', budget: 2500 });
    assert.deepEqual(eventsOf(page), ['quiz_started', 'quiz_finished']);
    assert.equal(panel.busy, false);
    assert.equal(panel.mood.pose, 'found');

    const last = panel.messages[panel.messages.length - 1];
    assert.equal(last.kind, 'routine');
    assert.equal(last.from, 'her');
    assert.deepEqual(JSON.parse(JSON.stringify(last.reply)), JSON.parse(JSON.stringify(reply)));
    assert.deepEqual(ids(panel), ['skin', 'hair', 'find'], 'back to the start');

    // What the shopper tapped is shown as their side of the chat.
    assert.deepEqual(
        plain(panel.messages.filter((message) => message.from === 'me').map((message) => message.lines[0].key)),
        ['adviser.chip_skin', 'adviser.skin_oily', 'adviser.concern_acne', 'adviser.concern_dark_spots', 'adviser.budget_2500'],
    );
});

test('"Done" after one concern moves on, and "Start over" drops the quiz', async () => {
    const page = await load('panel');
    const panel = page.mount({ open: true });
    const tap = (id) => panel.choose(panel.chips.find((chip) => chip.id === id));

    tap('skin'); tap('dry'); tap('dryness'); tap('done'); tap('0');
    await settle();
    assert.deepEqual(page.events.find(([kind]) => kind === 'routine')[1], { kind: 'skin', skin: 'dry', concern: 'hydration' });

    tap('hair');
    tap('cancel');
    assert.equal(panel.flow, null);
    assert.deepEqual(ids(panel), ['skin', 'hair', 'find']);
});

test('the hair routine asks one concern; "general care" sends none', async () => {
    const page = await load('panel');
    const panel = page.mount({ open: true });
    const tap = (id) => panel.choose(panel.chips.find((chip) => chip.id === id));

    tap('hair');
    assert.deepEqual(ids(panel), ['hair_fall', 'dandruff', 'general', 'cancel']);
    tap('general');
    tap('1000');
    await settle();

    assert.deepEqual(page.events.find(([kind]) => kind === 'routine')[1], { kind: 'hair', budget: 1000 });
});

test('finding one product asks about a concern only where the type has one', async () => {
    const page = await load('panel', { api: { find: () => Promise.resolve({ mood: 'found', type: 'lipstick', fits: true, more_url: '/product-type/lipstick', products: [product(4)] }) } });
    const panel = page.mount({ open: true });
    const tap = (id) => panel.choose(panel.chips.find((chip) => chip.id === id));

    tap('find');
    assert.deepEqual(ids(panel), [...adviserQuiz.FIND_TYPES.map((entry) => entry.type), 'cancel']);
    tap('lipstick');
    assert.deepEqual(ids(panel), ['1000', '2500', '5000', '0', 'cancel']);
    tap('0');
    await settle();
    assert.deepEqual(page.events.find(([kind]) => kind === 'find')[1], { type: 'lipstick' });
    assert.equal(panel.messages[panel.messages.length - 1].kind, 'find');

    tap('find'); tap('shampoo');
    assert.deepEqual(ids(panel), ['hair_fall', 'dandruff', 'general', 'cancel']);
    tap('dandruff'); tap('2500');
    await settle();
    assert.deepEqual(page.events.filter(([kind]) => kind === 'find')[1][1], { type: 'shampoo', concern: 'dandruff', budget: 2500 });

    tap('find'); tap('serum');
    assert.deepEqual(ids(panel), ['acne', 'dark_spots', 'dryness', 'oil_pores', 'redness', 'fine_lines', 'any', 'cancel']);
    tap('redness');
    assert.deepEqual(ids(panel), ['1000', '2500', '5000', '0', 'cancel'], 'one concern for one product');
});

test('an answer with nothing in it hands the shopper to a person', async () => {
    const page = await load('panel', { api: { routine: () => Promise.resolve({ mood: 'handover', kind: 'hair', steps: [{ step: 'shampoo', fits: true, more_url: null, products: [] }] }) } });
    const panel = page.mount({ open: true });
    const tap = (id) => panel.choose(panel.chips.find((chip) => chip.id === id));

    tap('hair'); tap('dandruff'); tap('1000');
    await settle();

    const last = panel.messages[panel.messages.length - 1];
    assert.equal(last.kind, 'handover');
    assert.equal(last.key, 'adviser.handover_nothing');
    assert.equal(panel.mood.pose, 'handover');
});

test('typed text runs the shop search and shows up to eight cards', async () => {
    const found = Array.from({ length: 10 }, (_, n) => product(n + 1));
    const page = await load('panel', { api: { search: () => Promise.resolve(found) } });
    const panel = page.mount({ open: true });

    panel.typed = '  cosrx  ';
    panel.send();
    assert.equal(panel.typed, '');
    assert.equal(panel.mood.pose, 'thinking');
    await settle();

    assert.deepEqual(page.events.find(([kind]) => kind === 'search'), ['search', 'cosrx']);
    assert.deepEqual(eventsOf(page), ['search_typed']);

    const last = panel.messages[panel.messages.length - 1];
    assert.equal(last.kind, 'search');
    assert.equal(last.term, 'cosrx');
    assert.equal(last.products.length, 8);
    assert.equal(panel.mood.pose, 'found');
    assert.deepEqual(plain(panel.messages[panel.messages.length - 2].lines), [{ text: 'cosrx' }]);
});

test('a search that finds nothing offers WhatsApp and a call', async () => {
    const page = await load('panel');
    const panel = page.mount({ open: true });

    panel.typed = 'unicorn cream';
    panel.send();
    await settle();

    assert.equal(panel.messages[panel.messages.length - 1].kind, 'handover');
    assert.equal(panel.mood.pose, 'handover');
});

test('one letter, or nothing, is not a search', async () => {
    const page = await load('panel');
    const panel = page.mount({ open: true });

    for (const text of ['', '   ', 'a']) {
        panel.typed = text;
        panel.send();
    }
    await settle();

    assert.deepEqual(page.events, []);
});

test('her answer is scrolled to once the chips are back, not before', async () => {
    // The chips leave the footer while she fetches and return with the
    // answer. Scrolling to the answer first left its last lines - the
    // WhatsApp and Call buttons - under the returning chips.
    const page = await load('panel', { api: { search: () => Promise.resolve([]) } });
    const panel = page.mount({ open: true });
    const seen = [];

    panel.scrollDown = () => seen.push({ busy: panel.busy, chips: panel.chips.length, last: panel.messages[panel.messages.length - 1].kind });
    panel.typed = 'zzqqxx';
    panel.send();
    await settle();

    const atAnswer = seen.filter((moment) => moment.last === 'handover');
    assert.equal(atAnswer.length >= 1, true);
    assert.deepEqual(JSON.parse(JSON.stringify(atAnswer[atAnswer.length - 1])), { busy: false, chips: 3, last: 'handover' });
});

test('a visitor who asked for less motion gets her still from the very first paint', async () => {
    // Her portrait is drawn once before the panel is "opened". Starting on
    // the moving pose there fetched one clip for the visitors who asked for
    // none (and for a phone that is saving data).
    const page = await load('panel', { lessMotion: true });
    const panel = page.mount({ open: false });

    assert.equal(panel.mood.still, true);
    assert.equal(panel.mood.pose, 'idle');

    const moving = (await load('panel')).mount({ open: false });
    assert.equal(moving.mood.still, false);
});

test('typing in the middle of a quiz drops the quiz for the search', async () => {
    const page = await load('panel', { api: { search: () => Promise.resolve([product(1)]) } });
    const panel = page.mount({ open: true });

    panel.choose(panel.chips.find((chip) => chip.id === 'skin'));
    panel.typed = 'sunscreen';
    panel.send();
    await settle();

    assert.equal(panel.flow, null);
    assert.equal(panel.messages[panel.messages.length - 1].kind, 'search');
});

test('no connection shows the puzzled still with a retry that asks again', async () => {
    let fail = true;
    const page = await load('panel', { api: { search: () => (fail ? Promise.reject(new Error('Network Error')) : Promise.resolve([product(1)])) } });
    const panel = page.mount({ open: true });

    panel.typed = 'serum';
    panel.send();
    await settle();

    assert.equal(panel.messages[panel.messages.length - 1].kind, 'offline');
    assert.equal(panel.mood.pose, 'oops');
    assert.equal(panel.busy, false);
    assert.deepEqual(page.memory.saved.map((message) => message.kind).includes('offline'), false, 'a failed moment is not remembered');

    fail = false;
    panel.retry();
    await settle();

    assert.equal(page.events.filter(([kind]) => kind === 'search').length, 2);
    assert.deepEqual(kinds(panel).includes('offline'), false, 'the failed moment is replaced');
    assert.equal(panel.messages[panel.messages.length - 1].kind, 'search');
    assert.deepEqual(eventsOf(page), ['search_typed'], 'counted once, not once per try');
});

test('"Add all" adds the first pick of every step once, however often it is tapped', async () => {
    const reply = {
        mood: 'found', kind: 'skin', budget: null, within_budget: true, total_flat: 1500, total_currency: '৳1,500.00',
        steps: [
            { step: 'cleanser', fits: true, more_url: null, products: [product(1), product(2)] },
            { step: 'treatment', fits: true, more_url: null, products: [product(3, { has_variations: true, name: 'Glow serum' })] },
            { step: 'moisturizer', fits: true, more_url: null, products: [product(4)] },
            { step: 'sunscreen', fits: true, more_url: null, products: [] },
        ],
    };
    const page = await load('panel');
    const panel = page.mount({ open: true });

    panel.push({ from: 'her', kind: 'routine', reply });
    const message = panel.messages[panel.messages.length - 1];

    const results = await Promise.all([panel.addAll(message), panel.addAll(message)]);
    assert.deepEqual(results, [true, false]);

    assert.deepEqual(page.dispatched.map(([, line]) => line.product_id), [1, 4]);
    assert.deepEqual(page.cart.state.lists.map((line) => [line.product_id, line.quantity]), [[1, 1], [4, 1]]);
    assert.deepEqual(page.pixels, [[1, 1], [4, 1]]);
    assert.equal(panel.mood.pose, 'celebrate');
    assert.deepEqual(eventsOf(page), ['add_to_cart']);

    const said = panel.messages[panel.messages.length - 1];
    assert.deepEqual(JSON.parse(JSON.stringify(said.lines)), [
        { key: 'adviser.added_all', params: { count: 2 } },
        { key: 'adviser.needs_options', params: { names: 'Glow serum' } },
    ]);

    // Done: a third tap, after the first has finished, adds nothing either.
    assert.equal(message.allAdded, true);
    assert.equal(await panel.addAll(message), false);
    assert.equal(page.dispatched.length, 2);
});

test('"Add all" says so when the cart takes none of them', async () => {
    const page = await load('panel');
    const panel = page.mount({ open: true });

    panel.push({ from: 'her', kind: 'routine', reply: { steps: [{ step: 'cleanser', fits: true, products: [product(1)] }] } });
    // It sold out between her answer and the tap.
    panel.$store.dispatch = () => Promise.reject({ message: 'stockOut', status: false });

    const message = panel.messages[panel.messages.length - 1];
    assert.equal(await panel.addAll(message), true);

    assert.deepEqual(JSON.parse(JSON.stringify(panel.messages[panel.messages.length - 1].lines)), [{ key: 'adviser.added_none' }]);
    assert.notEqual(message.allAdded, true, 'it can be tried again');
    assert.deepEqual(page.pixels, []);
    assert.deepEqual(eventsOf(page), []);
});

test('"Add all" leaves alone what the shopper already put in the cart', async () => {
    const page = await load('panel');
    const panel = page.mount({ open: true });

    // The cleanser went in from its own card a moment ago.
    await page.cart.dispatch('lists', cardCartLine(product(1)));
    panel.push({ from: 'her', kind: 'routine', reply: { steps: [
        { step: 'cleanser', fits: true, products: [product(1)] },
        { step: 'moisturizer', fits: true, products: [product(4)] },
    ] } });

    const message = panel.messages[panel.messages.length - 1];
    assert.equal(await panel.addAll(message), true);

    assert.deepEqual(page.dispatched.map(([, line]) => line.product_id), [4], 'only what is missing is added');
    assert.deepEqual(page.cart.state.lists.map((line) => [line.product_id, line.quantity]), [[1, 1], [4, 1]], 'no second cleanser');
    assert.deepEqual(page.pixels, [[4, 1]]);
    assert.deepEqual(JSON.parse(JSON.stringify(panel.messages[panel.messages.length - 1].lines)), [{ key: 'adviser.added_all', params: { count: 1 } }]);
    assert.equal(message.allAdded, true);
});

test('"Add all" on a routine that is already in the cart says so and adds nothing', async () => {
    const page = await load('panel');
    const panel = page.mount({ open: true });

    await page.cart.dispatch('lists', cardCartLine(product(1)));
    panel.push({ from: 'her', kind: 'routine', reply: { steps: [{ step: 'cleanser', fits: true, products: [product(1)] }] } });

    const message = panel.messages[panel.messages.length - 1];
    assert.equal(await panel.addAll(message), true);

    assert.deepEqual(page.dispatched, []);
    assert.deepEqual(page.cart.state.lists.map((line) => [line.product_id, line.quantity]), [[1, 1]]);
    assert.deepEqual(JSON.parse(JSON.stringify(panel.messages[panel.messages.length - 1].lines)), [{ key: 'adviser.already_in_cart' }]);
    assert.equal(message.allAdded, true, 'nothing is left to add');
    assert.deepEqual(page.pixels, []);
    assert.deepEqual(eventsOf(page), [], 'nothing was added, so nothing is counted');
});

test('"Talk to a person" shows the shop\'s WhatsApp and phone, with a fixed message', async () => {
    const page = await load('panel');
    const panel = page.mount({ open: true });

    panel.handOff();
    const last = panel.messages[panel.messages.length - 1];

    assert.equal(last.kind, 'handover');
    assert.equal(last.key, 'adviser.handover_asked');
    assert.equal(panel.mood.pose, 'handover');
    assert.equal(panel.whatsapp, 'https://wa.me/8801712345678?text=' + encodeURIComponent('adviser.whatsapp_text'));
    assert.deepEqual(JSON.parse(JSON.stringify(panel.contact)), { whatsapp: '8801712345678', call: 'tel:+8801712345678', display: '01712345678' });
    assert.deepEqual(eventsOf(page), [], 'showing the buttons is not yet a hand-off');

    panel.contacted();
    assert.deepEqual(eventsOf(page), ['hand_off']);
});

test('the WhatsApp link comes from adviserContact and never carries the page address', () => {
    assert.match(parts.panel.script.content, /whatsappLink\(this\.setting, this\.\$t\("adviser\.whatsapp_text"\)\)/);
    for (const [name, source] of Object.entries(files)) {
        assert.doesNotMatch(source, /fullPath|location\.href|wa\.me/, name);
    }
    assert.match(templates.panel, /:href="whatsapp"[^>]*target="_blank"[^>]*rel="noopener noreferrer"/);
    assert.match(templates.panel, /:href="contact\.call"/);
});

test('her cards report to the counters and to her portrait', async () => {
    const page = await load('panel');
    const panel = page.mount({ open: true });

    panel.onAdded(product(1));
    assert.equal(panel.mood.pose, 'celebrate');
    panel.onBought(product(1));
    panel.onOpened(product(1));

    assert.deepEqual(eventsOf(page), ['add_to_cart', 'buy_now', 'card_opened']);
    assert.match(templates.panel, /@added="onAdded"/);
    assert.match(templates.panel, /@bought="onBought"/);
    assert.match(templates.panel, /@opened="onOpened"/);
});

test('on a phone, opening a product from her card puts the sheet away; on a desktop it stays', async () => {
    const phone = await load('panel', { width: 390 });
    phone.mount({ open: true }).onOpened(product(1));
    assert.deepEqual(phone.emitted, [['close']]);

    const desktop = await load('panel', { width: 1280 });
    desktop.mount({ open: true }).onOpened(product(1));
    assert.deepEqual(desktop.emitted, []);
});

test('typing makes her write, and the first focus brings the honesty line', async () => {
    const page = await load('panel');
    const panel = page.mount({ open: true });

    assert.equal(panel.notice, false);
    panel.onFocus();
    assert.equal(panel.notice, true);
    assert.equal(page.memory.notice, true);

    panel.onKey();
    assert.equal(panel.mood.pose, 'noting');
});

test('a visitor who has seen the honesty line sees it from the start', async () => {
    const page = await load('panel');
    page.memory.notice = true;

    assert.equal(page.mount({ open: true }).notice, true);
});

test('the portrait\'s own reports reach her moods', async () => {
    const page = await load('panel');
    const panel = page.mount({ open: true });

    assert.equal(panel.mood.pose, 'hello', 'opening waves hello');
    panel.onEnded('hello');
    assert.equal(panel.mood.pose, 'idle');

    panel.onRefused();
    assert.equal(panel.mood.still, true);
    assert.match(templates.panel, /@ended="onEnded"/);
    assert.match(templates.panel, /@refused="onRefused"/);
});

test('the chat is saved as it grows and comes back on the next visit', async () => {
    const page = await load('panel', { api: { search: () => Promise.resolve([product(1)]) } });
    const panel = page.mount({ open: true });

    panel.typed = 'toner';
    panel.send();
    await settle();

    assert.deepEqual(page.memory.saved.map((message) => message.kind), ['greeting', 'text', 'search']);
    assert.ok(page.memory.saved.every((message) => typeof message.at === 'number' && !('id' in message)));
    assert.equal(page.memory.saved[2].products[0].id, 1, 'cards are kept as the server sent them');

    const next = await load('panel', { saved: page.memory.saved });
    const restored = next.mount({ open: true });

    assert.deepEqual(kinds(restored), ['greeting', 'text', 'search']);
    assert.equal(new Set(restored.messages.map((message) => message.id)).size, 3, 'each restored message has its own key');
});

test('Escape closes her, and only while she is open', async () => {
    const page = await load('panel');
    const panel = page.mount({ open: true });

    panel.onKeydown({ key: 'a' });
    assert.deepEqual(page.emitted, []);
    panel.onKeydown({ key: 'Escape' });
    assert.deepEqual(page.emitted, [['close']]);

    assert.equal(typeof page.listeners.keydown, 'function');
    panel.closed();
    assert.equal(page.listeners.keydown, undefined, 'the listener goes when she closes');
});

test('the panel is a sheet on a phone and a card on a desktop, between the drawers and the cookie pop-up', () => {
    assert.match(templates.panel, /\bz-40\b/);
    assert.match(templates.panel, /h-\[85%\]/);
    assert.match(templates.panel, /lg:w-\[380px\]/);
    assert.match(templates.panel, /lg:h-\[600px\]/);
    assert.match(templates.panel, /role="dialog"/);
    assert.match(templates.panel, /adviser\.dialog_label/);
    assert.match(templates.panel, /class="[^"]*lg:hidden[^"]*"[^>]*@click="\$emit\('close'\)"/, 'the phone backdrop closes her');
});

test('nothing in her panel is pinned to the left or right without its mirror', () => {
    const sided = /(?<![:\w-])(?:-?(?:left|right|ml|mr|pl|pr)-(?:\d|\[|auto|px)|text-(?:left|right)|rounded-(?:l|r|tl|tr|bl|br)-|border-(?:l|r)(?:-|\b))/;

    for (const [name, template] of Object.entries(templates)) {
        for (const list of [...template.matchAll(/class="([^"]*)"/g)].map((match) => match[1])) {
            for (const word of list.split(/\s+/).filter(Boolean)) {
                if (/^(?:[a-z-]+:)*(?:ltr|rtl):/.test(word)) {
                    continue;
                }
                assert.doesNotMatch(word.replace(/^(?:[a-z-]+:)+/, ''), sided, `${name}: ${word}`);
            }
        }
    }
});

test('with the phone keyboard open the sheet is fitted to what is left of the screen', () => {
    // No keyboard: the stylesheet's own 85%.
    assert.deepEqual(sheetStyle({ innerWidth: 390, innerHeight: 800, viewport: { height: 800, offsetTop: 0 } }), {});
    // Keyboard takes 300 px: the sheet sits on top of it and fills the rest,
    // so her portrait in the header stays on screen.
    assert.deepEqual(sheetStyle({ innerWidth: 390, innerHeight: 800, viewport: { height: 500, offsetTop: 0 } }), { bottom: '300px', height: '500px' });
    // Desktop, or a browser without the API: nothing to do.
    assert.deepEqual(sheetStyle({ innerWidth: 1280, innerHeight: 800, viewport: { height: 500, offsetTop: 0 } }), {});
    assert.deepEqual(sheetStyle({ innerWidth: 390, innerHeight: 800, viewport: null }), {});
    // An address bar sliding away is not a keyboard.
    assert.deepEqual(sheetStyle({ innerWidth: 390, innerHeight: 800, viewport: { height: 740, offsetTop: 0 } }), {});
});

test('every label her panel uses exists', () => {
    const all = Object.values(files).join('\n');
    const used = [...all.matchAll(/["'`]adviser\.([a-z0-9_-]+)["'`]/g)].map((match) => match[1]);
    const whole = used.filter((key) => !key.endsWith('_'));
    const prefixes = [...new Set(used.filter((key) => key.endsWith('_')))].sort();

    assert.ok(whole.length >= 30);
    for (const key of whole) {
        assert.ok(key in en.adviser, `adviser.${key} is missing`);
    }

    // Labels built from a value: every value has its label.
    assert.deepEqual(prefixes, ['budget_', 'chip_', 'concern_', 'skin_', 'step_', 'type_']);
    const built = [
        ...adviserQuiz.BUDGETS.map((budget) => 'budget_' + budget),
        ...['skin', 'hair', 'find'].map((name) => 'chip_' + name),
        ...Object.keys(adviserQuiz.SKIN_CONCERNS).map((name) => 'concern_' + name),
        ...Object.keys(adviserQuiz.HAIR_CONCERNS).map((name) => 'concern_' + name),
        ...adviserQuiz.SKIN_TYPES.map((skin) => 'skin_' + skin),
        ...['cleanser', 'treatment', 'moisturizer', 'sunscreen', 'shampoo', 'conditioner', 'hair-oil'].map((step) => 'step_' + step),
        ...adviserQuiz.FIND_TYPES.map((entry) => 'type_' + entry.type),
    ];
    for (const key of built) {
        assert.ok(key in en.adviser, `adviser.${key} is missing`);
    }

    for (const key of [...all.matchAll(/\$t\(\s*["'](button|message|label)\.([a-z0-9_]+)["']/g)].map((match) => [match[1], match[2]])) {
        assert.ok(key[1] in en[key[0]], `${key[0]}.${key[1]} is missing`);
    }
});

test('the routine steps the server sends are the ones she has a heading for', () => {
    const quiz = read('app/Support/Adviser/AdviserQuiz.php');
    const steps = [...quiz.slice(quiz.indexOf('ROUTINES'), quiz.indexOf('];', quiz.indexOf('ROUTINES'))).matchAll(/'([a-z-]+)'\s*=>\s*0\.\d+/g)].map((match) => match[1]);

    assert.equal(steps.length, 7);
    for (const step of steps) {
        assert.ok('step_' + step in en.adviser, step);
    }
});

test('a routine shows the total, what is over budget, each step\'s other picks and its "see more"', () => {
    for (const key of ['routine_ready', 'total', 'over_budget_total', 'over_budget_step', 'empty_step', 'more_picks', 'fewer_picks', 'see_more', 'add_all']) {
        assert.match(templates.panel, new RegExp(`adviser\\.${key}\\b`), key);
    }
    assert.match(templates.panel, /reply\.total_currency/);
    assert.match(templates.panel, /:to="step\.more_url"/);
    assert.match(templates.panel, /adviser\.over_budget_find/);
});

test('the messages are announced, and the panel takes the focus when it opens', async () => {
    assert.match(templates.panel, /aria-live="polite"/);

    const page = await load('panel');
    const panel = page.mount({ open: false });
    let focused = 0;

    panel.$refs.panel = { focus: () => { focused += 1; } };
    panel.opened();

    assert.equal(focused, 1);
});

// ---------------------------------------------------------------------------
// Stage 2 (2026-12-06): three stages, cheapest first. A quick question is
// answered from the owner's own list with no AI; any other typed question
// goes to the AI; and whenever the AI cannot answer, the shop's own search
// does. A person (WhatsApp, a call) is the last stage.

const aiOn = (page, extra = {}) => Object.assign(page.getters['frontendSetting/lists'], { adviser_ai: 5, adviser_ai_signin: 10 }, extra);
const answer = (extra = {}) => ({ state: 'ok', conversation: 'c1', visitor: 'v1', reply: 'Use a gel sunscreen.', products: [], mood: 'caring', ...extra });
const chatsOf = (page) => page.events.filter(([kind]) => kind === 'chat' || kind === 'more');
const searched = (page) => page.events.some(([kind]) => kind === 'search');
const quick = [
    { id: 1, question: 'Do you gift wrap?', answer: 'Yes, free of charge.\nJust ask in the order note.' },
    { id: 2, question: 'ক্যাশ অন ডেলিভারি আছে?', answer: 'হ্যাঁ, সারা দেশে।' },
];

test('with the AI off, typed text runs the shop search and the AI is never asked', async () => {
    const page = await load('panel', { api: { search: () => Promise.resolve([product(1)]) } });
    const panel = page.mount({ open: true });

    panel.typed = 'which sunscreen for oily skin?';
    panel.send();
    await settle();

    assert.deepEqual(chatsOf(page), []);
    assert.equal(panel.messages[panel.messages.length - 1].kind, 'search');
});

test('with the AI on, a typed question gets her own answer and her cards', async () => {
    const page = await load('panel', { api: { chat: () => Promise.resolve(answer({ reply: 'This one suits oily skin.', products: [product(3)], mood: 'found' })) } });
    aiOn(page);
    const panel = page.mount({ open: true });

    panel.typed = '  which sunscreen for oily skin?  ';
    panel.send();
    assert.equal(panel.typed, '');
    assert.equal(panel.busy, true);
    assert.equal(panel.thinking, true);
    assert.deepEqual(ids(panel), [], 'the chips are away while she thinks');
    assert.equal(panel.mood.pose, 'thinking');
    await settle();

    assert.deepEqual(plain(chatsOf(page)), [['chat', { message: 'which sunscreen for oily skin?', visitor: null, conversation: null, lang: 'en' }]]);
    assert.equal(searched(page), false, 'no shop search');
    assert.deepEqual(eventsOf(page), [], 'a question to the AI is counted by the server, not as a search');

    const last = panel.messages[panel.messages.length - 1];
    assert.equal(last.kind, 'ai');
    assert.equal(last.from, 'her');
    assert.equal(last.text, 'This one suits oily skin.');
    assert.equal(last.products[0].id, 3);
    assert.equal(last.handover, false);
    assert.equal('mood' in last, false, 'the pose is hers, not part of what is saved');
    assert.equal(panel.mood.pose, 'found');
    assert.equal(panel.busy, false);
    assert.equal(panel.thinking, false);
    assert.equal(page.memory.visitorToken, 'v1');
    assert.equal(page.memory.talkToken, 'c1');
});

test('she may look things up first: the panel follows until the answer', async () => {
    const steps = [{ state: 'more', conversation: 'c1', visitor: 'v1' }, answer({ reply: 'Found it.' })];
    const page = await load('panel', { api: {
        chat: () => Promise.resolve({ state: 'more', conversation: 'c1', visitor: 'v1' }),
        more: () => Promise.resolve(steps.shift()),
    } });
    aiOn(page);
    const panel = page.mount({ open: true });

    panel.typed = 'do you have snail mucin?';
    panel.send();
    await settle();

    assert.deepEqual(chatsOf(page).map(([kind]) => kind), ['chat', 'more', 'more']);
    assert.equal(panel.messages[panel.messages.length - 1].text, 'Found it.');
});

test('whenever the AI cannot answer, the shop search answers the same words', async () => {
    for (const refusal of ['off', 'limit', 'busy', 'fallback', new Error('Network Error')]) {
        const page = await load('panel', { api: {
            chat: () => (refusal instanceof Error ? Promise.reject(refusal) : Promise.resolve({ state: refusal, conversation: null, visitor: 'v1' })),
            search: () => Promise.resolve([product(1)]),
        } });
        aiOn(page);
        const panel = page.mount({ open: true });

        panel.typed = 'cosrx snail';
        panel.send();
        await settle();

        const last = panel.messages[panel.messages.length - 1];
        assert.equal(last.kind, 'search', String(refusal));
        assert.equal(last.term, 'cosrx snail');
        assert.deepEqual(page.events.find(([kind]) => kind === 'search'), ['search', 'cosrx snail']);
        assert.deepEqual(eventsOf(page), ['search_typed']);
        assert.equal(kinds(panel).includes('offline'), false, 'an AI that failed is not "no connection"');
        assert.equal(panel.busy, false);
        assert.equal(panel.thinking, false);
    }
});

test('when she hands over to a person, WhatsApp and Call sit under her answer', async () => {
    const page = await load('panel', { api: { chat: () => Promise.resolve(answer({ reply: 'Our team can check that order.', mood: 'handover' })) } });
    aiOn(page);
    const panel = page.mount({ open: true });

    panel.typed = 'where is my order?';
    panel.send();
    await settle();

    const last = panel.messages[panel.messages.length - 1];
    assert.equal(last.kind, 'ai');
    assert.equal(last.handover, true);
    assert.equal(panel.mood.pose, 'handover');

    const block = templates.panel.slice(templates.panel.indexOf("message.kind === 'ai'"), templates.panel.indexOf("message.kind === 'signin'"));
    assert.match(block, /v-if="message\.handover"/);
    assert.match(block, /:href="whatsapp"/);
    assert.match(block, /:href="contact\.call"/);
    assert.match(block, /@click="contacted"/, 'the hand-off is counted when a button is tapped');
});

test('where only signed-in customers may ask, a visitor is told once and gets the shop search', async () => {
    const page = await load('panel', { api: { search: () => Promise.resolve([product(1)]) } });
    aiOn(page, { adviser_ai_signin: 5 });
    const panel = page.mount({ open: true });

    for (const question of ['which sunscreen?', 'and a toner?']) {
        panel.typed = question;
        panel.send();
        await settle();
    }

    assert.deepEqual(chatsOf(page), [], 'the AI is not asked for a visitor who is not signed in');
    assert.deepEqual(kinds(panel), ['greeting', 'text', 'signin', 'search', 'text', 'search']);
    assert.match(templates.panel, /name: 'auth\.login'/);
});

test('a signed-in customer is answered by the AI', async () => {
    const page = await load('panel', { signedIn: true, api: { chat: () => Promise.resolve(answer()) } });
    aiOn(page, { adviser_ai_signin: 5 });
    const panel = page.mount({ open: true });

    panel.typed = 'which sunscreen?';
    panel.send();
    await settle();

    assert.equal(chatsOf(page).length, 1);
    assert.deepEqual(kinds(panel), ['greeting', 'text', 'ai']);
});

test('a sign-in that ran out is told the same way', async () => {
    const page = await load('panel', { signedIn: true, api: {
        chat: () => Promise.resolve({ state: 'signin', conversation: null, visitor: null }),
        search: () => Promise.resolve([product(1)]),
    } });
    aiOn(page, { adviser_ai_signin: 5 });
    const panel = page.mount({ open: true });

    panel.typed = 'which sunscreen?';
    panel.send();
    await settle();

    assert.deepEqual(kinds(panel), ['greeting', 'text', 'signin', 'search']);
});

test('the quick questions are a way in, and a tap answers from the list with no AI', async () => {
    const page = await load('panel', { api: { faq: () => Promise.resolve(quick) } });
    aiOn(page);
    const panel = page.mount({ open: true });
    await settle();

    assert.deepEqual(ids(panel), ['faq', 'skin', 'hair', 'find']);

    panel.choose(panel.chips[0]);
    assert.deepEqual(ids(panel), ['faq:1', 'faq:2', 'cancel']);
    assert.equal(panel.chips[0].text, 'Do you gift wrap?');

    panel.choose(panel.chips[0]);
    await settle();

    const said = plain(panel.messages.slice(-2));
    assert.equal(said[0].from, 'me');
    assert.deepEqual(said[0].lines, [{ text: 'Do you gift wrap?' }]);
    assert.equal(said[1].from, 'her');
    assert.deepEqual(said[1].lines, [{ text: 'Yes, free of charge.\nJust ask in the order note.' }]);
    assert.deepEqual(eventsOf(page), ['faq_answered']);
    assert.deepEqual(chatsOf(page), [], 'no AI');
    assert.equal(searched(page), false, 'no search');
    assert.deepEqual(ids(panel), ['faq', 'skin', 'hair', 'find'], 'back to the ways in');
});

test('"Start over" leaves the quick questions', async () => {
    const page = await load('panel', { api: { faq: () => Promise.resolve(quick) } });
    const panel = page.mount({ open: true });
    await settle();

    panel.choose(panel.chips[0]);
    panel.choose(panel.chips[panel.chips.length - 1]);

    assert.deepEqual(ids(panel), ['faq', 'skin', 'hair', 'find']);
    assert.deepEqual(eventsOf(page), []);
});

test('a quick question typed as it is written is answered from the list, with the AI on or off', async () => {
    for (const on of [true, false]) {
        const page = await load('panel', { api: { faq: () => Promise.resolve(quick) } });
        if (on) {
            aiOn(page);
        }
        const panel = page.mount({ open: true });
        await settle();

        panel.typed = 'do you gift wrap';
        panel.send();
        await settle();

        assert.deepEqual(plain(panel.messages[panel.messages.length - 1].lines), [{ text: quick[0].answer }]);
        assert.deepEqual(eventsOf(page), ['faq_answered']);
        assert.deepEqual(chatsOf(page), []);
        assert.equal(searched(page), false);
    }
});

test('the quick questions are asked for once, however often she is opened', async () => {
    let asked = 0;
    const page = await load('panel', { api: { faq: () => { asked += 1; return Promise.resolve(quick); } } });
    const panel = page.mount({ open: true });

    panel.opened();
    panel.opened();
    await settle();

    assert.equal(asked, 1);
});

test('a list that cannot be fetched, or is not a list, leaves the panel as it was', async () => {
    for (const faq of [() => Promise.reject(new Error('offline')), () => Promise.resolve('<html>'), () => Promise.resolve([{ question: 'No answer?' }])]) {
        const page = await load('panel', { api: { faq } });
        const panel = page.mount({ open: true });
        await settle();

        assert.deepEqual(ids(panel), ['skin', 'hair', 'find']);
    }
});

test('with the AI on the text box takes a whole question, and the honesty line says where it goes', () => {
    const footer = templates.panel.slice(templates.panel.indexOf('<footer'), templates.panel.indexOf('</footer>'));

    assert.match(footer, /:maxlength="ai \? 300 : 80"/);
    assert.match(footer, /adviser\.ai_placeholder/);
    assert.match(footer, /adviser\.ai_honesty/);
    assert.match(en.adviser.ai_honesty, /AI/);
    assert.match(en.adviser.ai_honesty, /not a doctor/i);
    assert.match(en.adviser.ai_honesty, /sent/i, 'it says the message leaves the shop');
});

test('her answer and a quick answer keep their line breaks and are never markup', () => {
    assert.doesNotMatch(templates.panel, /v-html/);

    const ai = templates.panel.slice(templates.panel.indexOf("message.kind === 'ai'"));
    assert.match(ai.slice(0, 500), /whitespace-pre-line/);

    const text = templates.panel.slice(templates.panel.indexOf("message.kind === 'text'"));
    assert.match(text.slice(0, 500), /whitespace-pre-line/);
});

test('the chat with the AI is saved and comes back, cards and all', async () => {
    const page = await load('panel', { api: { chat: () => Promise.resolve(answer({ products: [product(3)], mood: 'found' })) } });
    aiOn(page);
    const panel = page.mount({ open: true });

    panel.typed = 'which sunscreen?';
    panel.send();
    await settle();

    assert.deepEqual(page.memory.saved.map((message) => message.kind), ['greeting', 'text', 'ai']);
    assert.equal(page.memory.saved[2].products[0].id, 3);

    const next = await load('panel', { saved: page.memory.saved });
    assert.deepEqual(kinds(next.mount({ open: true })), ['greeting', 'text', 'ai']);
});

test('the stage-2 labels exist in every language, the Bangla ones in Bangla', () => {
    const languages = { en, bn: JSON.parse(read('resources/js/languages/bn.json')), ar: JSON.parse(read('resources/js/languages/ar.json')) };

    for (const key of ['chip_faq', 'faq_pick', 'ai_placeholder', 'ai_honesty', 'ai_thinking', 'ai_signin', 'ai_signin_link']) {
        for (const code of ['en', 'bn', 'ar']) {
            assert.equal(typeof languages[code].adviser[key], 'string', `${code} adviser.${key}`);
        }
        assert.match(languages.bn.adviser[key], /[ঀ-৿]/, key);
    }

    assert.doesNotMatch(Object.values(languages.en.adviser).join(' ') + Object.values(languages.bn.adviser).join(' '), /dermatologist|ডার্মাটোলজিস্ট/i);
});
