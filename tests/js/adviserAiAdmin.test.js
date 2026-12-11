import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { fileURLToPath } from 'node:url';
import {
    createAdviserAiAdmin, askHer, money, settingsOf, lockedBy, statusOf, lessonDraft, teachFrom, failLabel, ROUNDS,
} from '../../resources/js/services/adviser/adviserAiAdmin.js';

// Admin -> AI Helper, the AI part (2026-12-06): the key box, the model and
// the daily limit, "Improve her brain" (notes and lessons), "Ask her" and
// the chat log. The page holds a billing key for a moment, so what it sends
// and where it keeps things is pinned here.

const root = fileURLToPath(new URL('../../', import.meta.url));
const read = (file) => fs.readFileSync(root + file, 'utf8');

const dir = 'resources/js/components/admin/adviser/';
const pages = {
    ai: read(dir + 'AdviserAiComponent.vue'),
    lessons: read(dir + 'AdviserLessonsComponent.vue'),
    ask: read(dir + 'AdviserAskComponent.vue'),
    log: read(dir + 'AdviserChatLogComponent.vue'),
};
const all = Object.values(pages).join('\n');
const languages = Object.fromEntries(['en', 'bn', 'ar'].map((code) => [code, JSON.parse(read(`resources/js/languages/${code}.json`))]));

/** An http double that records every call and answers what `answers` says. */
function fakeHttp(answers = {}) {
    const calls = [];
    const answer = (method) => (url, body, config) => {
        calls.push({ method, url, body, config });
        const reply = answers[method + ' ' + url];
        const value = typeof reply === 'function' ? reply(body) : reply;

        return value instanceof Error ? Promise.reject(value) : Promise.resolve({ data: { data: value ?? {} } });
    };

    return { calls, get: answer('get'), post: answer('post'), put: answer('put'), delete: answer('delete') };
}

test('every request goes to the AI helper\'s own admin addresses', async () => {
    const http = fakeHttp();
    const api = createAdviserAiAdmin(http);

    await api.page();
    await api.save({ ai_model: 'claude-haiku-5-5' });
    await api.saveKey('sk-ant-example');
    await api.forgetKey();
    await api.check();
    await api.teach({ question: 'Q?', answer: 'A.', quick: true });
    await api.reteach(7, { question: 'Q?', answer: 'A.', quick: false });
    await api.unteach(7);
    await api.ask('hello', null, 'en');
    await api.askMore('abc');
    await api.chats(2, true);
    await api.chat('abc');

    assert.deepEqual(http.calls.map((call) => call.method + ' ' + call.url), [
        'get admin/adviser/ai',
        'put admin/adviser/ai',
        'put admin/adviser/ai/key',
        'delete admin/adviser/ai/key',
        'post admin/adviser/ai/check',
        'post admin/adviser/ai/lessons',
        'put admin/adviser/ai/lessons/7',
        'delete admin/adviser/ai/lessons/7',
        'post admin/adviser/ai/ask',
        'post admin/adviser/ai/ask/more',
        'get admin/adviser/ai/chats',
        'get admin/adviser/ai/chats/abc',
    ]);
});

test('the key travels once, in the body of its own request', async () => {
    const http = fakeHttp();
    const api = createAdviserAiAdmin(http);

    await api.saveKey('sk-ant-example');
    await api.save({ ai_model: 'claude-haiku-5-5', ai_notes: 'hello' });

    assert.deepEqual(http.calls[0].body, { key: 'sk-ant-example' });
    assert.doesNotMatch(JSON.stringify(http.calls[1]), /sk-ant/);
    assert.doesNotMatch(http.calls[0].url, /sk-ant/, 'never in an address');
});

test('a lesson\'s id and a chat\'s token cannot change the address they are sent to', async () => {
    const http = fakeHttp();
    const api = createAdviserAiAdmin(http);

    await api.reteach('7/../../users', {});
    await api.chat('a/b?c');

    assert.equal(http.calls[0].url, 'admin/adviser/ai/lessons/0');
    assert.equal(http.calls[1].url, 'admin/adviser/ai/chats/a%2Fb%3Fc');
});

test('the chat list asks for a page and whether only the unanswered ones', async () => {
    const http = fakeHttp();
    const api = createAdviserAiAdmin(http);

    await api.chats(3, true);
    await api.chats(1, false);

    assert.deepEqual(http.calls[0].body, { params: { page: 3, unanswered: 1 } });
    assert.deepEqual(http.calls[1].body, { params: { page: 1, unanswered: 0 } });
});

test('a question is followed while she is looking things up', async () => {
    const steps = [{ state: 'more', conversation: 'c1' }, { state: 'ok', conversation: 'c1', reply: 'This one.' }];
    const http = fakeHttp({
        'post admin/adviser/ai/ask': { chat: { state: 'more', conversation: 'c1' } },
        'post admin/adviser/ai/ask/more': () => ({ chat: steps.shift() }),
    });

    const chat = await askHer(createAdviserAiAdmin(http), 'do you have snail mucin?', null, 'en');

    assert.equal(chat.state, 'ok');
    assert.equal(chat.reply, 'This one.');
    assert.deepEqual(http.calls.map((call) => call.url), ['admin/adviser/ai/ask', 'admin/adviser/ai/ask/more', 'admin/adviser/ai/ask/more']);
    assert.deepEqual(http.calls[0].body, { message: 'do you have snail mucin?', conversation: null, lang: 'en' });
    assert.deepEqual(http.calls[1].body, { conversation: 'c1' });
    // A model request can take 20 seconds: these wait longer than a normal call.
    assert.ok(http.calls[0].config.timeout >= 30000);
    assert.ok(http.calls[1].config.timeout >= 30000);
});

test('a question that never finishes stops after a few rounds', async () => {
    const http = fakeHttp({
        'post admin/adviser/ai/ask': { chat: { state: 'more', conversation: 'c1' } },
        'post admin/adviser/ai/ask/more': { chat: { state: 'more', conversation: 'c1' } },
    });

    const chat = await askHer(createAdviserAiAdmin(http), 'hello', null, 'en');

    assert.equal(chat.state, 'fallback');
    assert.equal(chat.kind, 'stuck');
    assert.equal(http.calls.length, ROUNDS);
    assert.ok(ROUNDS >= 4 && ROUNDS <= 6, 'three model requests a question, and a little room');
});

test('a request that fails is an answer the page can show, not an exception', async () => {
    const refused = Object.assign(new Error('Request failed'), { response: { status: 422, data: { message: 'Save a key and choose a model first.' } } });
    const lost = new Error('Network Error');

    const first = await askHer(createAdviserAiAdmin(fakeHttp({ 'post admin/adviser/ai/ask': refused })), 'hello', null, 'en');
    assert.deepEqual(first, { state: 'error', conversation: null, error: 'Save a key and choose a model first.' });

    const second = await askHer(createAdviserAiAdmin(fakeHttp({ 'post admin/adviser/ai/ask': lost })), 'hello', 'c9', 'en');
    assert.deepEqual(second, { state: 'error', conversation: 'c9', error: null });
});

test('money is shown in dollars, small sums with enough digits to mean something', () => {
    assert.equal(money(0), '$0.00');
    assert.equal(money(null), '$0.00');
    assert.equal(money(420000), '$0.42');
    assert.equal(money(2000000), '$2.00');
    assert.equal(money(12345678), '$12.35');
    assert.equal(money(1300), '$0.0013');
    assert.equal(money(170), '$0.0002');
    assert.equal(money(40), '<$0.0001');
});

test('the settings form is the five saved values and never the key', () => {
    const ai = {
        ai_status: 5, ai_model: 'claude-haiku-5-5', ai_budget: '2', ai_signin: 10, ai_notes: 'We close at ten.',
        has_key: true, key_hint: '9xQ4', ready: true, models: [], checked_at: null,
    };

    assert.deepEqual(settingsOf(ai), {
        ai_status: 5, ai_model: 'claude-haiku-5-5', ai_budget: '2', ai_signin: 10, ai_notes: 'We close at ten.',
    });
    assert.deepEqual(settingsOf(undefined), { ai_status: 10, ai_model: null, ai_budget: '', ai_signin: 10, ai_notes: '' });
});

test('the switch says what is still missing, in the order the page asks for it', () => {
    const form = { ai_model: 'claude-haiku-5-5', ai_budget: '2' };

    assert.equal(lockedBy({ has_key: false }, form), 'key');
    assert.equal(lockedBy({ has_key: true }, { ...form, ai_model: null }), 'model');
    assert.equal(lockedBy({ has_key: true }, { ...form, ai_budget: '' }), 'budget');
    assert.equal(lockedBy({ has_key: true }, { ...form, ai_budget: '0' }), 'budget');
    assert.equal(lockedBy({ has_key: true }, form), null);
    assert.equal(lockedBy(undefined, undefined), 'key');
});

test('the status line never says she is answering customers while the mascot is hidden', () => {
    // On, and the mascot is shown on the shop: customers are being answered.
    assert.deepEqual(statusOf({ on: true, shown: true, locked: null }), { label: 'ai_on_hint', tone: 'text-green-600' });
    // On, but "Show the mascot on the shop" is off: nobody can ask her. Amber, and it says which switch.
    assert.deepEqual(statusOf({ on: true, shown: false, locked: null }), { label: 'ai_on_hidden', tone: 'text-amber-600' });
    // Off: what is missing, or simply off.
    assert.deepEqual(statusOf({ on: false, shown: true, locked: null }), { label: 'ai_off_hint', tone: 'text-gray-500' });
    assert.deepEqual(statusOf({ on: false, shown: false, locked: null }), { label: 'ai_off_hint', tone: 'text-gray-500' });
    for (const missing of ['key', 'model', 'budget']) {
        assert.deepEqual(statusOf({ on: false, shown: true, locked: missing }), { label: 'ai_locked_' + missing, tone: 'text-gray-500' });
    }
    // Nothing known yet is "off", never "answering".
    assert.deepEqual(statusOf(undefined), { label: 'ai_off_hint', tone: 'text-gray-500' });
    assert.deepEqual(statusOf({ on: true }), { label: 'ai_on_hidden', tone: 'text-amber-600' });

    for (const code of ['en', 'bn', 'ar']) {
        for (const label of ['ai_on_hint', 'ai_on_hidden', 'ai_off_hint', 'ai_locked_key', 'ai_locked_model', 'ai_locked_budget']) {
            assert.equal(typeof languages[code].adviser_admin[label], 'string', `${code} adviser_admin.${label}`);
        }
    }
    assert.match(languages.bn.adviser_admin.ai_on_hidden, /[\u0980-\u09FF]/);
    assert.match(languages.en.adviser_admin.ai_on_hidden, /Show the mascot on the shop/);
    assert.equal(languages.en.adviser_admin.switch_label, 'Show the mascot on the shop', 'the line names the switch by its label');
});

test('the page takes the status line from that rule, told by the mascot card whether she is shown', () => {
    const page = read(dir + 'AdviserComponent.vue');

    assert.match(page, /<AdviserAiComponent :shown="on"\s*\/>/);
    assert.match(pages.ai, /props:\s*\{\s*shown:/);
    assert.match(pages.ai, /statusOf\(\{ on: this\.on, shown: this\.shown, locked: this\.locked \}\)/);
    assert.match(pages.ai, /:class="status\.tone"/);
    assert.match(pages.ai, /"adviser_admin\." \+ this\.status\.label/);
    assert.doesNotMatch(pages.ai, /on \? 'text-green-600'/, 'green only when customers are really being answered');
});

test('"Teach her" starts a lesson from what was asked and what she said', () => {
    assert.deepEqual(lessonDraft('  Do you gift wrap?  ', ' Yes. '), { id: null, question: 'Do you gift wrap?', answer: 'Yes.', quick: false });
    assert.deepEqual(lessonDraft(null, undefined), { id: null, question: '', answer: '', quick: false });

    const long = lessonDraft('প'.repeat(300), 'উ'.repeat(900));
    assert.equal([...long.question].length, 200);
    assert.equal([...long.answer].length, 600);
});

test('in a chat, a lesson takes the question and the answer that belong together', () => {
    const messages = [
        { role: 'user', text: 'first question' },
        { role: 'assistant', text: 'first answer' },
        { role: 'user', text: 'second question' },
        { role: 'user', text: 'third question' },
        { role: 'assistant', text: 'third answer' },
    ];

    assert.deepEqual(teachFrom(messages, 0), { question: 'first question', answer: 'first answer' });
    assert.deepEqual(teachFrom(messages, 1), { question: 'first question', answer: 'first answer' });
    // She never answered the second one: the lesson starts with the question alone.
    assert.deepEqual(teachFrom(messages, 2), { question: 'second question', answer: '' });
    assert.deepEqual(teachFrom(messages, 4), { question: 'third question', answer: 'third answer' });
    assert.deepEqual(teachFrom([], 3), { question: '', answer: '' });
});

test('why she could not answer is said in the owner\'s words', () => {
    assert.equal(failLabel('bad_key'), 'ai_fail_key');
    assert.equal(failLabel('permission'), 'ai_fail_key');
    assert.equal(failLabel('billing'), 'ai_fail_billing');
    assert.equal(failLabel('no_model'), 'ai_fail_model');
    assert.equal(failLabel('rate'), 'ai_fail_busy');
    assert.equal(failLabel('busy'), 'ai_fail_busy');
    // No answer in time has its own words: it can still be billed, and a faster model is the cure.
    assert.equal(failLabel('timeout'), 'ai_fail_slow');
    assert.equal(failLabel('down'), 'ai_fail_down');
    assert.equal(failLabel('refusal'), 'ai_fail_refused');
    for (const kind of ['loop', 'empty', 'stopped', 'stuck', 'invalid', undefined, 'something new']) {
        assert.equal(failLabel(kind), 'ai_fail_other', String(kind));
    }

    for (const key of ['ai_fail_key', 'ai_fail_billing', 'ai_fail_model', 'ai_fail_busy', 'ai_fail_down', 'ai_fail_slow', 'ai_fail_refused', 'ai_fail_other']) {
        for (const code of ['en', 'bn', 'ar']) {
            assert.equal(typeof languages[code].adviser_admin[key], 'string', `${code} ${key}`);
        }
    }

    const slow = languages.en.adviser_admin.ai_fail_slow;
    assert.match(slow, /billed/);
    assert.match(slow, /estimate/);
    assert.match(slow, /faster model/);
    assert.match(languages.bn.adviser_admin.ai_fail_slow, /[\u0980-\u09FF]/);
});

test('the model list warns that the bigger models can be too slow, and that a dropped answer is still billed', () => {
    assert.match(languages.en.adviser_admin.ai_model_hint, /start with it/);
    assert.match(languages.en.adviser_admin.ai_model_hint, /too slow/);
    assert.match(languages.en.adviser_admin.ai_model_hint, /still billed/);
    assert.match(languages.bn.adviser_admin.ai_model_hint, /[\u0980-\u09FF]/);
    assert.equal(languages.ar.adviser_admin.ai_model_hint, languages.en.adviser_admin.ai_model_hint);
    assert.notEqual(languages.bn.adviser_admin.ai_model_hint, languages.en.adviser_admin.ai_model_hint);
});

// --- The page itself ---

test('the AI part is on the AI Helper page, in a file of its own', () => {
    const page = read(dir + 'AdviserComponent.vue');

    assert.match(page, /<AdviserAiComponent[^>]*\/>/);
    assert.match(page, /import AdviserAiComponent from "\.\/AdviserAiComponent"/);
});

test('the key box hides what is typed and the browser is asked not to remember it', () => {
    const box = pages.ai.match(/<input[^>]*id="adviser_ai_key"[^>]*>/s);

    assert.ok(box, 'the key box is there');
    assert.match(box[0], /type="password"/);
    assert.match(box[0], /autocomplete="off"/);
    assert.match(box[0], /spellcheck="false"/);
});

test('the key is emptied after it is sent and is kept nowhere else', () => {
    // Whatever happens to the request, the box is emptied.
    assert.match(pages.ai, /\.finally\(\(\) => \{\s*this\.key = "";/);

    // Never in the store, never in the browser's storage, never in the log.
    assert.doesNotMatch(all, /\$store/);
    assert.doesNotMatch(all, /localStorage|sessionStorage|console\./);

    // The Vuex module of this page knows nothing of the AI part.
    assert.doesNotMatch(read('resources/js/store/modules/adviser.js'), /adviser\/ai|key/i);
});

test('the switch cannot be flipped on until a key, a model and a limit are there', () => {
    assert.match(pages.ai, /:disabled="!on && locked !== null"/);
    assert.match(pages.ai, /lockedBy\(/);

    for (const reason of ['key', 'model', 'budget']) {
        assert.equal(typeof languages.en.adviser_admin['ai_locked_' + reason], 'string', reason);
    }
});

test('a wrong answer becomes a lesson in one step, from the try-box and from the chat log', () => {
    assert.match(pages.ask, /\$emit\("teach"/);
    assert.match(pages.log, /\$emit\("teach"/);
    assert.match(pages.ai, /@teach="teach"/g);
    assert.equal(pages.ai.match(/@teach="teach"/g).length, 2);
    assert.match(pages.lessons, /draft:\s*function/);
});

test('the lesson boxes take as much as the server does', () => {
    assert.match(pages.lessons, /maxlength="200"/);
    assert.match(pages.lessons, /maxlength="600"/);
    assert.match(pages.ai, /maxlength="6000"/);
    assert.match(pages.ask, /maxlength="500"/);
});

test('every label these pages use exists, in every language', () => {
    const used = [...new Set([...all.matchAll(/["']adviser_admin\.([a-z0-9_]+)["']/g)].map((match) => match[1]))]
        .filter((key) => !key.endsWith('_'));

    assert.ok(used.length >= 50, 'the labels are there: ' + used.length);

    for (const key of used) {
        for (const code of ['en', 'bn', 'ar']) {
            assert.equal(typeof languages[code].adviser_admin[key], 'string', `${code} adviser_admin.${key}`);
        }
    }

    for (const key of [...new Set([...all.matchAll(/\$t\(\s*["'](button|label)\.([a-z0-9_]+)["']/g)].map((match) => match[1] + '.' + match[2]))]) {
        const [group, name] = key.split('.');
        assert.equal(typeof languages.en[group][name], 'string', key);
    }
});

test('the new Bangla labels are in Bangla and say she is an AI, not a doctor', () => {
    const bn = languages.bn.adviser_admin;

    for (const key of ['ai_title', 'ai_brain_title', 'ai_ask_title', 'ai_log_title', 'ai_teach', 'event_faq_answered']) {
        assert.match(bn[key], /[ঀ-৿]/, key);
    }

    const text = Object.values(languages.en.adviser_admin).join(' ') + Object.values(bn).join(' ');
    assert.doesNotMatch(text, /dermatologist|ডার্মাটোলজিস্ট/i);
});

test('the quick questions have their counter on the page', () => {
    const page = read(dir + 'AdviserComponent.vue');

    assert.match(page, /"faq_answered"/);
    assert.equal(typeof languages.en.adviser_admin.event_faq_answered, 'string');
});

test('these pages keep to the admin house rules', () => {
    assert.doesNotMatch(all, /type="date"/, 'no native date inputs in the admin');
    assert.doesNotMatch(all, /\bd-block\b/, 'd-block has no CSS here');
    assert.doesNotMatch(all, /v-html/, 'what a customer typed is shown as text');
    assert.doesNotMatch(all, /lab-line-call|lab-line-arrow-right|lab-line-lock|lab-fill-lock/, 'glyphs the icon font does not have');
});
