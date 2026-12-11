import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import fsp from 'node:fs/promises';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';
import { transform } from 'esbuild';
import { parse } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as cardCartLineModule from '../../resources/js/services/cardCartLine.js';
import { cardCartLine, cartErrorKey } from '../../resources/js/services/cardCartLine.js';
import { createAdviserApi } from '../../resources/js/services/adviser/adviserApi.js';
import { contactNumbers, whatsappLink } from '../../resources/js/services/adviser/adviserContact.js';

// What the mascot's panel puts in the cart and what it sends off the page
// (2026-12-05). Her cards must add exactly the line a shop card adds, her
// counters must carry nothing but the counter's name, and nothing she sends
// - to the server or into a WhatsApp message - may carry the page address.

const root = fileURLToPath(new URL('../../', import.meta.url));

// The shop card, loaded the way cardCartLine.test.js loads it, with the real
// helper behind its import.
const cardFile = new URL('../../resources/js/components/frontend/components/ProductListComponent.vue', import.meta.url);
const { descriptor } = parse(await fsp.readFile(cardFile, 'utf8'));
const script = { exports: {} };
vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs' })).code, {
    module: script, exports: script.exports,
    setTimeout: () => 0,
    require: (name) => {
        if (name === 'vue') return Vue;
        if (name.endsWith('/cardCartLine')) return cardCartLineModule;
        return {};
    },
});
const shopCard = { ...script.exports.default.methods, $t: (key) => key };
const plain = (value) => JSON.parse(JSON.stringify(value));

const product = (extra = {}) => ({
    id: 41, name: 'Body lotion', slug: 'body-lotion', cover: '/lotion.jpg', sku: '1234', stock: 10,
    is_offer: false, flat_price: 800, flat_discounted_price: 800, discount: 0,
    taxes: [], shipping: { shipping_type: 5, shipping_cost: 0 }, maximum_purchase_quantity: 5,
    ...extra,
});

test('her card adds the same cart line as a shop card', () => {
    for (const [label, card] of [
        ['plain', product()],
        ['offer', product({ is_offer: true, flat_discounted_price: 650, discount: 150 })],
        ['stock not loaded', product({ stock: null, maximum_purchase_quantity: null })],
    ]) {
        assert.deepEqual(plain(cardCartLine(card)), plain(shopCard.cartLine(card)), label);
    }
});

test('the line is one unit at the price the card shows', () => {
    const line = cardCartLine(product({ is_offer: true, flat_discounted_price: 650 }));

    assert.equal(line.quantity, 1);
    assert.equal(line.price, 650);
    assert.equal(line.total_price, 650);
    assert.equal(line.old_price, 800);
    assert.equal(line.product_id, 41);
    assert.equal(line.variation_id, 0);
    assert.equal(line.price_source, 'catalogue');
    assert.equal(line.campaign_id, null);
});

test('stock that was not loaded stays unknown, and a real figure passes through', () => {
    assert.equal(cardCartLine(product({ stock: null })).stock, null);
    assert.equal(cardCartLine(product({ stock: undefined })).stock, null);
    assert.equal(cardCartLine(product({ stock: '2' })).stock, 2);
    assert.equal(cardCartLine(product({ stock: 0 })).stock, 0);
});

test('a refused addition is explained in the shop card\'s own words', () => {
    assert.equal(cartErrorKey({ message: 'maximum_quantity' }), 'message.maximum_quantity');
    assert.equal(cartErrorKey({ message: 'stockOut' }), 'message.stock_out');
    assert.equal(cartErrorKey(new Error('anything else')), 'message.something_went_wrong');
    assert.equal(cartErrorKey(undefined), 'message.something_went_wrong');

    assert.equal(shopCard.cartErrorMessage({ message: 'stockOut' }), 'message.stock_out');
});

function fakeHttp({ fail = false } = {}) {
    const calls = [];
    const answer = (method) => (url, second, third) => {
        calls.push({ method, url, second, third });
        return fail ? Promise.reject(new Error('offline')) : Promise.resolve({ data: { data: { ok: url } } });
    };

    return { calls, get: answer('get'), post: answer('post') };
}

test('a counter sends its name and nothing else', async () => {
    const http = fakeHttp();

    await createAdviserApi(http).event('panel_opened');

    assert.equal(http.calls.length, 1);
    assert.equal(http.calls[0].method, 'post');
    assert.equal(http.calls[0].url, 'frontend/adviser/event');
    assert.deepEqual(http.calls[0].second, { event: 'panel_opened' });
    assert.equal(http.calls[0].third, undefined, 'no extra headers or parameters');
});

test('a counter that cannot be sent never breaks the panel', async () => {
    assert.equal(await createAdviserApi(fakeHttp({ fail: true })).event('buy_now'), false);
    assert.equal(await createAdviserApi({ post: () => { throw new Error('blocked'); } }).event('buy_now'), false);
    assert.equal(await createAdviserApi(fakeHttp()).event('buy_now'), true);
});

test('the quiz asks the two answer endpoints with the chips\' parameters only', async () => {
    const http = fakeHttp();
    const api = createAdviserApi(http);

    assert.deepEqual(await api.routine({ kind: 'skin', skin: 'oily', concern: 'acne', budget: 2500 }), { ok: 'frontend/adviser/routine' });
    assert.deepEqual(await api.find({ type: 'serum' }), { ok: 'frontend/adviser/find' });

    assert.deepEqual(http.calls.map((call) => [call.method, call.url, call.second]), [
        ['get', 'frontend/adviser/routine', { params: { kind: 'skin', skin: 'oily', concern: 'acne', budget: 2500 } }],
        ['get', 'frontend/adviser/find', { params: { type: 'serum' } }],
    ]);
});

test('typed text runs the shop\'s own search, eight results', async () => {
    const http = fakeHttp();

    await createAdviserApi(http).search('  ফেসওয়াশ ');

    assert.deepEqual(http.calls[0], { method: 'get', url: 'frontend/product', second: { params: { name: 'ফেসওয়াশ', limit: 8 } }, third: undefined });

    // The storefront search box is the reference: same endpoint, same two
    // parameters.
    const nav = fs.readFileSync(root + 'resources/js/components/layouts/frontend/FrontendNavBarComponent.vue', 'utf8');
    assert.match(nav, /'frontend\/product' \+ appService\.requestHandler\(\{ name: query, limit: 8 \}\)/);
});

test('a failed answer is the caller\'s to show: it is not swallowed', async () => {
    await assert.rejects(createAdviserApi(fakeHttp({ fail: true })).routine({ kind: 'skin' }), /offline/);
});

test('the shop\'s numbers are used, with the helpline as the fallback', () => {
    assert.deepEqual(contactNumbers(undefined), { whatsapp: '8801709786330', call: 'tel:+8801709786330', display: '01709786330' });
    assert.deepEqual(contactNumbers({ company_phone: '', company_calling_code: null }), contactNumbers(undefined));

    // Settings -> Company stores the number without its 0 and the code apart.
    assert.deepEqual(contactNumbers({ company_phone: '1712-345 678', company_calling_code: '+880' }), {
        whatsapp: '8801712345678', call: 'tel:+8801712345678', display: '01712345678',
    });

    // Saved with the country code already in front: the same link.
    assert.equal(contactNumbers({ company_phone: '8801712345678', company_calling_code: '+880' }).whatsapp, '8801712345678');
    assert.equal(contactNumbers({ company_phone: '01712345678', company_calling_code: '880' }).whatsapp, '8801712345678');
});

test('these are the numbers the order-help box uses', () => {
    const help = fs.readFileSync(root + 'resources/js/components/frontend/components/OrderHelpComponent.vue', 'utf8');

    assert.match(help, /FALLBACK_PHONE = '01709786330'/);
    assert.match(help, /FALLBACK_CALLING_CODE = '880'/);
});

test('the WhatsApp message is the fixed line and nothing else', () => {
    const link = whatsappLink({ company_phone: '1712345678', company_calling_code: '+880' }, 'হ্যালো Suglow, একটু সাহায্য চাই।');

    assert.equal(link, 'https://wa.me/8801712345678?text=' + encodeURIComponent('হ্যালো Suglow, একটু সাহায্য চাই।'));
    assert.doesNotMatch(decodeURIComponent(link.split('?text=')[1]), /https?:|\/product\/|suglow\.com/);
    assert.equal(whatsappLink(undefined, undefined), 'https://wa.me/8801709786330');
});

// Everything of hers that runs in the browser. The components folder is
// filled by the launcher and the panel.
function adviserSources() {
    const folders = ['resources/js/services/adviser', 'resources/js/components/frontend/adviser'];

    return folders
        .filter((folder) => fs.existsSync(root + folder))
        .flatMap((folder) => fs.readdirSync(root + folder).map((name) => path.posix.join(folder, name)))
        .map((file) => ({ file, source: fs.readFileSync(root + file, 'utf8') }));
}

test('nothing of hers reads the page address into what it sends', () => {
    const sources = adviserSources();

    assert.ok(sources.length >= 7, 'her services were found');
    for (const { file, source } of sources) {
        assert.doesNotMatch(source, /fullPath/, file);
        assert.doesNotMatch(source, /location\.href/, file);
        assert.doesNotMatch(source, /document\.referrer/, file);

        // The launcher asks the gate whether this page hides her; that is
        // the one use of the address, and it never leaves the browser.
        if (!/adviserGate\.js$|AdviserLauncherComponent\.vue$/.test(file)) {
            assert.doesNotMatch(source, /pathname/, file);
        }
    }
});

test('her requests go to her own endpoints and the shop search, nowhere else', () => {
    const api = fs.readFileSync(root + 'resources/js/services/adviser/adviserApi.js', 'utf8');
    const urls = [...api.matchAll(/["'`]((?:frontend|admin|https?:)[^"'`]*)["'`]/g)].map((match) => match[1]).sort();

    // Stage 2 (2026-12-06) added the chat's two addresses and the quick questions.
    assert.deepEqual(urls, [
        'frontend/adviser/chat', 'frontend/adviser/chat/more', 'frontend/adviser/event', 'frontend/adviser/faq',
        'frontend/adviser/find', 'frontend/adviser/routine', 'frontend/product',
    ]);
});
