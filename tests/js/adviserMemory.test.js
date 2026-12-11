import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createMemory, MAX_MESSAGES, MAX_AGE_MS } from '../../resources/js/services/adviser/adviserMemory.js';

// What the panel remembers in the browser (2026-12-05): the last 30 messages
// for 24 hours, that the teaser bubble was shown today, and that the honesty
// line was seen. Private windows and some in-app browsers refuse
// localStorage outright; she must still open there.

function fakeStorage(initial = {}) {
    const data = { ...initial };

    return {
        data,
        getItem: (key) => (key in data ? data[key] : null),
        setItem: (key, value) => { data[key] = String(value); },
        removeItem: (key) => { delete data[key]; },
    };
}

const refusing = {
    getItem: () => { throw new Error('SecurityError'); },
    setItem: () => { throw new Error('QuotaExceededError'); },
    removeItem: () => { throw new Error('SecurityError'); },
};

const HOUR = 60 * 60 * 1000;
const noon = new Date(2026, 11, 5, 12, 0, 0).getTime();
const message = (n, at) => ({ from: 'me', kind: 'text', text: 'message ' + n, at });

test('a saved chat comes back after a reload', () => {
    const storage = fakeStorage();
    const messages = [message(1, noon), message(2, noon + 1000)];

    createMemory(storage, () => noon + 2000).save(messages);

    assert.deepEqual(createMemory(storage, () => noon + 5000).load(), messages);
});

test('only the last 30 messages are kept', () => {
    const storage = fakeStorage();
    const memory = createMemory(storage, () => noon);

    memory.save(Array.from({ length: 31 }, (_, n) => message(n + 1, noon)));
    const loaded = memory.load();

    assert.equal(MAX_MESSAGES, 30);
    assert.equal(loaded.length, 30);
    assert.equal(loaded[0].text, 'message 2');
    assert.equal(loaded[29].text, 'message 31');
});

test('a message older than 24 hours is dropped', () => {
    const storage = fakeStorage();

    createMemory(storage, () => noon).save([message(1, noon - 25 * HOUR), message(2, noon - 23 * HOUR)]);
    const loaded = createMemory(storage, () => noon).load();

    assert.equal(MAX_AGE_MS, 24 * HOUR);
    assert.deepEqual(loaded.map((entry) => entry.text), ['message 2']);
});

test('something else under the same key is not a chat', () => {
    for (const junk of ['not json', '{"a":1}', 'null', '[1,"two",null,{"text":"no time"}]']) {
        const storage = fakeStorage({ suglow_adviser_chat: junk });

        assert.deepEqual(createMemory(storage, () => noon).load(), [], junk);
    }
});

test('a browser that refuses storage still opens her, with nothing remembered', () => {
    const memory = createMemory(refusing, () => noon);

    assert.deepEqual(memory.load(), []);
    assert.doesNotThrow(() => memory.save([message(1, noon)]));
    assert.equal(memory.noticeSeen(), false);
    assert.doesNotThrow(() => memory.markNotice());
});

test('no storage at all is the same as a refusing one', () => {
    const memory = createMemory(null, () => noon);

    assert.deepEqual(memory.load(), []);
    assert.doesNotThrow(() => memory.save([message(1, noon)]));
    assert.equal(memory.teaserDue(), true);
});

test('the teaser is due once per calendar day', () => {
    const storage = fakeStorage();
    let at = noon;
    const memory = createMemory(storage, () => at);

    assert.equal(memory.teaserDue(), true);
    memory.teaserShown();
    assert.equal(memory.teaserDue(), false);

    // Later the same day, on a fresh page load.
    at = noon + 6 * HOUR;
    assert.equal(createMemory(storage, () => at).teaserDue(), false);

    // The next day.
    at = noon + 24 * HOUR;
    assert.equal(createMemory(storage, () => at).teaserDue(), true);
});

test('where storage is refused the teaser still shows only once on the page', () => {
    const memory = createMemory(refusing, () => noon);

    assert.equal(memory.teaserDue(), true);
    memory.teaserShown();
    assert.equal(memory.teaserDue(), false);
});

test('the honesty line is remembered once it has been seen', () => {
    const storage = fakeStorage();
    const memory = createMemory(storage, () => noon);

    assert.equal(memory.noticeSeen(), false);
    memory.markNotice();
    assert.equal(createMemory(storage, () => noon + HOUR).noticeSeen(), true);
});

test('saving something that is not a list forgets the chat instead of breaking', () => {
    const storage = fakeStorage();
    const memory = createMemory(storage, () => noon);

    memory.save([message(1, noon)]);
    assert.doesNotThrow(() => memory.save(undefined));
    assert.deepEqual(memory.load(), []);
});

// Stage 2 (2026-12-06): two random tokens from the server, so a chat with
// the AI goes on after a reload and a visitor has one daily allowance.
// Neither says who the visitor is.

test('the visitor token and the open chat are remembered', () => {
    const storage = fakeStorage();
    const memory = createMemory(storage, () => noon);

    assert.equal(memory.visitor(), null);
    assert.equal(memory.conversation(), null);

    memory.setVisitor('abcDEF123.0123456789abcdef');
    memory.setConversation('c'.repeat(32));

    const later = createMemory(storage, () => noon + HOUR);
    assert.equal(later.visitor(), 'abcDEF123.0123456789abcdef');
    assert.equal(later.conversation(), 'c'.repeat(32));

    later.setConversation(null);
    assert.equal(createMemory(storage, () => noon).conversation(), null);
    assert.equal(createMemory(storage, () => noon).visitor(), 'abcDEF123.0123456789abcdef', 'ending a chat keeps the visitor');
});

test('a token that is not a short piece of text is not kept or given back', () => {
    const memory = createMemory(fakeStorage(), () => noon);

    for (const junk of [null, undefined, 5, {}, '', 'x'.repeat(200)]) {
        memory.setVisitor(junk);
        assert.equal(memory.visitor(), null, String(junk));
    }

    assert.equal(createMemory(fakeStorage({ suglow_adviser_visitor: 'x'.repeat(500) }), () => noon).visitor(), null);
    assert.equal(createMemory(fakeStorage({ suglow_adviser_talk: 'x'.repeat(500) }), () => noon).conversation(), null);
});

test('where storage is refused the tokens last as long as the page', () => {
    const memory = createMemory(refusing, () => noon);

    memory.setVisitor('v1');
    memory.setConversation('c1');

    assert.equal(memory.visitor(), 'v1');
    assert.equal(memory.conversation(), 'c1');
});
