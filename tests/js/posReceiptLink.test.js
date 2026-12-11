import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import { describe } from '../../resources/js/components/admin/posOrders/posReceiptLink.js';
import { loadVueComponent } from './helpers/loadVueComponent.js';

// Till receipt links (2026-11-14). A till sale's SMS ends in a private link
// to its receipt, which destroys itself after three days. The sale's page in
// the admin keeps the history - when the SMS went and to which number, until
// when the link opens, how often it was opened, when it was destroyed - and
// Settings > Notification Alert tells the shop which words the message may use.

const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');

// Stands in for posSaleText's tr(): the key, then what was filled into it.
const tr = (key, params = {}) => [key, ...Object.entries(params).map(([name, value]) => name + '=' + value)].join(' ');

const link = (overrides = {}) => ({
    id: 1,
    state: 'open',
    phone: '+8801712345678',
    sent_at: '07:47 PM, 13-11-2026',
    expires_at: '07:47 PM, 16-11-2026',
    open_count: 0,
    first_opened_at: null,
    last_opened_at: null,
    destroyed_at: null,
    ...overrides,
});

test('an open link says when its SMS went, until when it opens and that nobody has opened it yet', () => {
    const shown = describe(link(), tr);

    assert.equal(shown.title, 'receipt_state_open');
    assert.match(shown.tone, /green/);
    assert.deepEqual(shown.lines, [
        'receipt_sent at=07:47 PM, 13-11-2026 phone=+8801712345678',
        'receipt_opens_until at=07:47 PM, 16-11-2026',
        'receipt_not_opened_yet',
    ]);
});

test('an opened link says how often and when last', () => {
    const shown = describe(link({ open_count: 2, first_opened_at: '08:00 PM, 13-11-2026', last_opened_at: '09:15 AM, 14-11-2026' }), tr);

    assert.equal(shown.lines[2], 'receipt_opened n=2 at=09:15 AM, 14-11-2026');
});

test('a destroyed link says when it was destroyed and keeps what happened before', () => {
    const opened = describe(link({ state: 'destroyed', destroyed_at: '08:00 PM, 16-11-2026', open_count: 1, last_opened_at: '08:00 PM, 13-11-2026' }), tr);

    assert.equal(opened.title, 'receipt_state_destroyed');
    assert.doesNotMatch(opened.tone, /green/);
    assert.deepEqual(opened.lines, [
        'receipt_sent at=07:47 PM, 13-11-2026 phone=+8801712345678',
        'receipt_closed at=08:00 PM, 16-11-2026',
        'receipt_opened n=1 at=08:00 PM, 13-11-2026',
    ]);

    // Past its three days but not swept yet: it closed when its time ran out.
    const unswept = describe(link({ state: 'destroyed' }), tr);
    assert.equal(unswept.lines[1], 'receipt_closed at=07:47 PM, 16-11-2026');
    assert.equal(unswept.lines[2], 'receipt_never_opened');
});

test('a link whose SMS never left says only that', () => {
    const shown = describe(link({ state: 'failed', sent_at: null, destroyed_at: '07:47 PM, 13-11-2026' }), tr);

    assert.equal(shown.title, 'receipt_state_failed');
    assert.match(shown.tone, /red/);
    assert.deepEqual(shown.lines, ['receipt_not_sent']);
});

test('an SMS the SMS company refused also shows what it answered', () => {
    const shown = describe(link({ state: 'failed', sent_at: null, destroyed_at: '07:47 PM, 13-11-2026', failure: '1007: Balance Insufficient' }), tr);

    assert.equal(shown.title, 'receipt_state_failed');
    assert.deepEqual(shown.lines, ['receipt_not_sent', 'receipt_refused answer=1007: Balance Insufficient']);
});

// 2026-12-04: the link opens only with the last 4 digits of the number its
// SMS went to, and five wrong numbers lock it for good.
test('a link locked by wrong numbers says when, after how many, and what happened before', () => {
    const shown = describe(link({ state: 'locked', wrong_tries: 5, locked_at: '08:10 PM, 13-11-2026', destroyed_at: '08:10 PM, 13-11-2026' }), tr);

    assert.equal(shown.title, 'receipt_state_locked');
    assert.match(shown.tone, /red/);
    assert.deepEqual(shown.lines, [
        'receipt_sent at=07:47 PM, 13-11-2026 phone=+8801712345678',
        'receipt_locked at=08:10 PM, 13-11-2026 n=5',
        'receipt_never_opened',
    ]);

    // Opened by the customer first, locked by somebody else later.
    const opened = describe(link({ state: 'locked', wrong_tries: 5, locked_at: '08:10 PM, 14-11-2026', open_count: 1, last_opened_at: '08:00 PM, 13-11-2026' }), tr);
    assert.equal(opened.lines[2], 'receipt_opened n=1 at=08:00 PM, 13-11-2026');
});

test('wrong numbers typed into a link that is not locked are part of its history', () => {
    const open = describe(link({ wrong_tries: 2 }), tr);
    assert.deepEqual(open.lines, [
        'receipt_sent at=07:47 PM, 13-11-2026 phone=+8801712345678',
        'receipt_opens_until at=07:47 PM, 16-11-2026',
        'receipt_not_opened_yet',
        'receipt_wrong_tries n=2',
    ]);

    const gone = describe(link({ state: 'destroyed', destroyed_at: '08:00 PM, 16-11-2026', wrong_tries: 1 }), tr);
    assert.equal(gone.lines[3], 'receipt_wrong_tries n=1');

    assert.equal(describe(link({ wrong_tries: 0 }), tr).lines.length, 3, 'nothing to say when nobody typed a wrong number');
});

test('the sale page lists its receipt links and still compiles', async () => {
    const file = 'resources/js/components/admin/posOrders/PosOrderShowComponent.vue';
    const source = await read(file);
    const { descriptor } = parse(source);

    assert.match(descriptor.template.content, /order[.]receipt_links/);
    assert.match(descriptor.template.content, /receiptLink[(]link[)]/);
    assert.match(descriptor.script.content, /posReceiptLink/);

    const compiled = compileTemplate({ filename: file, id: 'pos-receipt-link', source: descriptor.template.content, ssr: true, ssrCssVars: [] });
    assert.deepEqual(compiled.errors, [], file);
});

test('the wording exists in English and Bangla and names the same number of days as the server', async () => {
    const text = await read('resources/js/components/admin/posOrders/posSaleText.js');

    for (const key of ['receipt_title', 'receipt_state_open', 'receipt_state_destroyed', 'receipt_state_failed', 'receipt_sent',
        'receipt_not_sent', 'receipt_refused', 'receipt_opens_until', 'receipt_closed', 'receipt_opened', 'receipt_not_opened_yet',
        'receipt_never_opened', 'receipt_note', 'receipt_link_hint', 'receipt_state_locked', 'receipt_locked', 'receipt_wrong_tries']) {
        assert.equal((text.match(new RegExp('\\b' + key + ':', 'g')) || []).length, 2, key + ' is not in both languages');
    }

    const server = await read('app/Support/PosReceipt.php');
    const days = Number(server.match(/const VALID_DAYS = (\d+);/)[1]);
    assert.equal(days, 3);
    assert.match(text, /receipt_note: "[^"]*\b3 days\b/);
    assert.match(text, /receipt_link_hint: "[^"]*\b3 days\b/);
    assert.match(text, /receipt_note: "[^"]*৩ দিন/);
    assert.match(text, /receipt_link_hint: "[^"]*৩ দিন/);

    // The phone check: how many digits it asks for and how many wrong tries lock it.
    assert.equal(Number(server.match(/const KEY_LENGTH = (\d+);/)[1]), 4);
    assert.equal(Number(server.match(/const MAX_WRONG_TRIES = (\d+);/)[1]), 5);
    assert.match(text, /receipt_note: "[^"]*\blast 4 digits\b[^"]*\b5 wrong\b/);
    assert.match(text, /receipt_link_hint: "[^"]*\blast 4 digits\b/);
    assert.match(text, /receipt_note: "[^"]*শেষ ৪ সংখ্যা[^"]*৫ বার ভুল/);
    assert.match(text, /receipt_link_hint: "[^"]*শেষ ৪ সংখ্যা/);
});

test('settings tell the shop every word the till message may use, the receipt link among them', async () => {
    const file = 'resources/js/components/admin/settings/NotificationAlert/NotificationAlertComponent.vue';
    const alerts = await loadVueComponent(new URL(file, root));

    assert.equal(alerts.methods.placeholders('pos_order_message'), 'receipt');
    // The message a customer gets when the till saves their details has no sale to link to.
    assert.equal(alerts.methods.placeholders('pos_customer_message'), false);

    const { descriptor } = parse(await read(file));
    const template = descriptor.template.content;
    for (const word of ['{name}', '{order}', '{total}', '{shop}', '{time}', '{date}', '{link}']) {
        assert.ok(template.includes(word), word + ' is missing from the hint');
    }
    assert.match(template, /receipt_link_hint/);

    const compiled = compileTemplate({ filename: file, id: 'pos-receipt-hint', source: template, ssr: true, ssrCssVars: [] });
    assert.deepEqual(compiled.errors, [], file);
});
