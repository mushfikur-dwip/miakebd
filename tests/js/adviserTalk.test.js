import { test } from 'node:test';
import assert from 'node:assert/strict';
import { talk, quickAnswer, quickList, aiMessage, usesAi, ROUNDS } from '../../resources/js/services/adviser/adviserTalk.js';
import { createAdviserApi } from '../../resources/js/services/adviser/adviserApi.js';
import { createMemory } from '../../resources/js/services/adviser/adviserMemory.js';

// The customer's chat with the AI adviser (2026-12-06), the browser's side.
// Three stages, cheapest first: a quick question is answered from the
// owner's own list with no AI; anything else goes to the AI; and whenever
// the AI cannot answer, the shop's own search does. What the browser sends
// is the typed words, two random tokens and the language - never the page.

function fakeStorage(initial = {}) {
    const items = { ...initial };

    return {
        items,
        getItem: (key) => (key in items ? items[key] : null),
        setItem: (key, value) => { items[key] = String(value); },
    };
}

/** An api double: `chat` and `more` answer from the lists, in order. */
function fakeApi({ chat = [], more = [] } = {}) {
    const calls = [];
    const next = (name, list) => (body) => {
        calls.push([name, body]);
        const answer = list.shift();

        return answer instanceof Error ? Promise.reject(answer) : Promise.resolve(answer);
    };

    return { calls, chat: next('chat', chat), more: next('more', more) };
}

const ok = (extra = {}) => ({ state: 'ok', conversation: 'c1', visitor: 'v1', reply: 'Use a gel sunscreen.', products: [], mood: 'caring', ...extra });

test('a typed question carries the words, the two tokens and the language, and nothing else', async () => {
    const api = fakeApi({ chat: [ok(), ok({ reply: 'A cream one.' })] });
    const memory = createMemory(fakeStorage());

    const first = await talk(api, memory, 'which sunscreen for oily skin?', 'bn');

    assert.equal(first.state, 'ok');
    assert.equal(first.reply, 'Use a gel sunscreen.');
    assert.deepEqual(api.calls[0], ['chat', { message: 'which sunscreen for oily skin?', visitor: null, conversation: null, lang: 'bn' }]);

    // Both tokens come from the server and go back with the next question.
    assert.equal(memory.visitor(), 'v1');
    assert.equal(memory.conversation(), 'c1');

    await talk(api, memory, 'and for dry skin?', 'bn');
    assert.deepEqual(api.calls[1], ['chat', { message: 'and for dry skin?', visitor: 'v1', conversation: 'c1', lang: 'bn' }]);
});

test('while she looks things up the question is followed to its answer', async () => {
    const api = fakeApi({
        chat: [{ state: 'more', conversation: 'c1', visitor: 'v1' }],
        more: [{ state: 'more', conversation: 'c1', visitor: 'v1' }, ok({ reply: 'This one.', mood: 'found' })],
    });

    const chat = await talk(api, createMemory(fakeStorage()), 'do you have snail mucin?', 'en');

    assert.equal(chat.state, 'ok');
    assert.equal(chat.reply, 'This one.');
    assert.deepEqual(api.calls.map(([name]) => name), ['chat', 'more', 'more']);
    assert.deepEqual(api.calls[1][1], { visitor: 'v1', conversation: 'c1' });
});

test('a question that never finishes falls back after a few rounds', async () => {
    const more = { state: 'more', conversation: 'c1', visitor: 'v1' };
    const api = fakeApi({ chat: [more], more: Array.from({ length: 20 }, () => more) });
    const memory = createMemory(fakeStorage());

    const chat = await talk(api, memory, 'hello there', 'en');

    assert.deepEqual(chat, { state: 'fallback' });
    assert.equal(api.calls.length, ROUNDS);
    assert.ok(ROUNDS >= 4 && ROUNDS <= 6);
    assert.equal(memory.conversation(), null, 'the stuck chat is not continued');
});

test('no connection, or an answer that is not one, is a fall-back and never an exception', async () => {
    for (const answer of [new Error('Network Error'), null, undefined, 'ok', {}, { state: 5 }, { state: 'surprise' }]) {
        const chat = await talk(fakeApi({ chat: [answer] }), createMemory(fakeStorage()), 'hello there', 'en');

        assert.deepEqual(chat, { state: 'fallback' }, String(answer));
    }

    const lostHalfWay = fakeApi({ chat: [{ state: 'more', conversation: 'c1', visitor: 'v1' }], more: [new Error('Network Error')] });
    assert.deepEqual(await talk(lostHalfWay, createMemory(fakeStorage()), 'hello there', 'en'), { state: 'fallback' });

    // "ok" with no words in it is not an answer either.
    for (const reply of [null, undefined, '', '   ', 7]) {
        assert.deepEqual(await talk(fakeApi({ chat: [ok({ reply })] }), createMemory(fakeStorage()), 'hello there', 'en'), { state: 'fallback' }, String(reply));
    }
});

test('what the server refuses is passed on as it is', async () => {
    for (const state of ['off', 'signin', 'limit', 'busy', 'fallback']) {
        const chat = await talk(fakeApi({ chat: [{ state, conversation: null, visitor: null }] }), createMemory(fakeStorage()), 'hello there', 'en');

        assert.equal(chat.state, state);
    }
});

test('the visitor token is kept even when the answer is a refusal', async () => {
    const memory = createMemory(fakeStorage());

    await talk(fakeApi({ chat: [{ state: 'limit', conversation: null, visitor: 'v7' }] }), memory, 'hello there', 'en');

    assert.equal(memory.visitor(), 'v7');
});

test('a chat that ended is not continued, a busy moment changes nothing', async () => {
    const memory = createMemory(fakeStorage());
    await talk(fakeApi({ chat: [ok()] }), memory, 'hello there', 'en');
    assert.equal(memory.conversation(), 'c1');

    await talk(fakeApi({ chat: [{ state: 'busy', conversation: null, visitor: 'v1' }] }), memory, 'hello again', 'en');
    assert.equal(memory.conversation(), 'c1', 'busy: the chat goes on next time');

    await talk(fakeApi({ chat: [{ state: 'fallback', conversation: 'c1', visitor: 'v1' }] }), memory, 'hello again', 'en');
    assert.equal(memory.conversation(), null, 'she failed: the next question starts a new chat');
});

test('a browser that refuses storage can still ask her', async () => {
    const refusing = { getItem: () => { throw new Error('denied'); }, setItem: () => { throw new Error('denied'); } };
    const api = fakeApi({ chat: [ok(), ok()] });
    const memory = createMemory(refusing);

    assert.equal((await talk(api, memory, 'hello there', 'en')).state, 'ok');
    await talk(api, memory, 'hello again', 'en');

    // For as long as the page lives, the chat goes on.
    assert.deepEqual(api.calls[1][1], { message: 'hello again', visitor: 'v1', conversation: 'c1', lang: 'en' });
});

test('her answer becomes one message: text, cards and whether a person is offered', () => {
    const card = { id: 7, name: 'Snail essence' };

    assert.deepEqual(aiMessage(ok({ reply: 'This one.', products: [card], mood: 'found' })), {
        kind: 'ai', text: 'This one.', products: [card], handover: false, mood: 'found',
    });
    assert.deepEqual(aiMessage(ok({ reply: 'Please ask our team.', mood: 'handover' })), {
        kind: 'ai', text: 'Please ask our team.', products: [], handover: true, mood: 'handover',
    });
    // A mood she does not have, or cards that are not a list.
    assert.deepEqual(aiMessage({ state: 'ok', reply: 'Hello.', products: 'none', mood: 'dancing' }), {
        kind: 'ai', text: 'Hello.', products: [], handover: false, mood: 'caring',
    });
    // "found" with nothing to show is not a find.
    assert.equal(aiMessage(ok({ mood: 'found', products: [] })).mood, 'caring');
});

test('the shop says whether the AI is on', () => {
    assert.equal(usesAi({ adviser_ai: 5 }), true);
    assert.equal(usesAi({ adviser_ai: '5' }), true);
    assert.equal(usesAi({ adviser_ai: 10 }), false);
    assert.equal(usesAi({}), false);
    assert.equal(usesAi(undefined), false);
});

// --- The quick questions: the owner's own answers, no AI ---

const faq = [
    { id: 1, question: 'Do you gift wrap?', answer: 'Yes, free of charge.' },
    { id: 2, question: 'ক্যাশ অন ডেলিভারি আছে?', answer: 'হ্যাঁ, সারা দেশে।' },
];

test('a quick question typed as it is written is answered from the list', () => {
    assert.equal(quickAnswer(faq, 'Do you gift wrap?').answer, 'Yes, free of charge.');
    assert.equal(quickAnswer(faq, '  do you   GIFT wrap  ').id, 1, 'case, spaces and the question mark do not matter');
    assert.equal(quickAnswer(faq, 'ক্যাশ অন ডেলিভারি আছে').id, 2);
    assert.equal(quickAnswer(faq, 'ক্যাশ অন ডেলিভারি আছে?।').id, 2);
});

test('anything else is not guessed at: it goes to the AI', () => {
    assert.equal(quickAnswer(faq, 'Do you gift wrap perfumes?'), null);
    assert.equal(quickAnswer(faq, 'gift wrap'), null);
    assert.equal(quickAnswer(faq, ''), null);
    assert.equal(quickAnswer(faq, '??'), null);
    assert.equal(quickAnswer([], 'Do you gift wrap?'), null);
    assert.equal(quickAnswer(undefined, 'Do you gift wrap?'), null);
});

test('the list from the server is taken only as questions with answers', () => {
    assert.deepEqual(quickList([
        { id: 1, question: ' Do you gift wrap? ', answer: 'Yes.' },
        { id: 2, question: '', answer: 'No question.' },
        { id: 3, question: 'No answer?' },
        null,
        'text',
        { id: 'x', question: 'Bad id?', answer: 'Yes.' },
    ]), [{ id: 1, question: 'Do you gift wrap?', answer: 'Yes.' }]);

    assert.deepEqual(quickList(undefined), []);
    assert.deepEqual(quickList({ data: [] }), []);
    assert.equal(quickList(Array.from({ length: 30 }, (_, n) => ({ id: n + 1, question: 'Q' + n + '?', answer: 'A.' }))).length, 8);
});

// --- What she asks the server ---

function fakeHttp({ fail = false } = {}) {
    const calls = [];
    const answer = (method) => (url, body, config) => {
        calls.push({ method, url, body, config });

        return fail ? Promise.reject(new Error('offline')) : Promise.resolve({ data: { data: url.endsWith('/faq') ? [{ id: 1, question: 'Q?', answer: 'A.' }] : { state: 'ok' } } });
    };

    return { calls, get: answer('get'), post: answer('post') };
}

test('the chat has two addresses and waits longer than a search does', async () => {
    const http = fakeHttp();
    const api = createAdviserApi(http);

    assert.deepEqual(await api.chat({ message: 'hello there', visitor: null, conversation: null, lang: 'en' }), { state: 'ok' });
    await api.more({ visitor: 'v1', conversation: 'c1' });

    assert.deepEqual(http.calls.map((call) => call.method + ' ' + call.url), ['post frontend/adviser/chat', 'post frontend/adviser/chat/more']);
    assert.deepEqual(http.calls[0].body, { message: 'hello there', visitor: null, conversation: null, lang: 'en' });
    assert.deepEqual(http.calls[1].body, { visitor: 'v1', conversation: 'c1' });
    for (const call of http.calls) {
        assert.ok(call.config.timeout >= 30000, 'a model request can take 20 seconds');
    }
});

test('the quick questions are fetched once from their own address, and a failure is an empty list', async () => {
    const http = fakeHttp();

    assert.deepEqual(await createAdviserApi(http).faq(), [{ id: 1, question: 'Q?', answer: 'A.' }]);
    assert.equal(http.calls[0].method + ' ' + http.calls[0].url, 'get frontend/adviser/faq');
    assert.equal(http.calls[0].body, undefined, 'nothing about the visitor goes with it');

    assert.deepEqual(await createAdviserApi(fakeHttp({ fail: true })).faq(), []);
});
