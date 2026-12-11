import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import { smsBadges, clockText, SMS_LABELS } from '../../resources/js/services/leadSms.js';

// What the Incomplete Orders page says about the automatic reminder text on
// each card: sent (and when), link opened, or not sent and why.

const read = file => fs.readFile(new URL('../../' + file, import.meta.url), 'utf8');
const TZ = 'Asia/Dhaka';

test('a lead that was never texted shows nothing', () => {
    assert.deepEqual(smsBadges(null), []);
    assert.deepEqual(smsBadges(undefined), []);
    assert.deepEqual(smsBadges({}), []);
});

test('a sent text shows when it went', () => {
    assert.deepEqual(smsBadges({ state: 'sent', at: '2026-12-12T15:05:00+06:00', failure: null, opened_at: null }), [
        { key: 'label.lead_sms_sent', tone: 'info', at: '2026-12-12T15:05:00+06:00', detail: null },
    ]);
});

test('an opened link is a second, green tag', () => {
    const badges = smsBadges({ state: 'sent', at: '2026-12-12T15:05:00+06:00', failure: null, opened_at: '2026-12-12T15:09:00+06:00' });

    assert.equal(badges.length, 2);
    assert.deepEqual(badges[1], { key: 'label.lead_sms_opened', tone: 'good', at: '2026-12-12T15:09:00+06:00', detail: null });
});

test('a refused text shows the reason and never an opened tag', () => {
    assert.deepEqual(
        smsBadges({ state: 'failed', at: '2026-12-12T15:05:00+06:00', failure: '1007: Balance Insufficient', opened_at: '2026-12-12T15:09:00+06:00' }),
        [{ key: 'label.lead_sms_failed', tone: 'bad', at: '2026-12-12T15:05:00+06:00', detail: '1007: Balance Insufficient' }],
    );
    assert.equal(smsBadges({ state: 'failed', at: '2026-12-12T15:05:00+06:00', failure: null })[0].detail, '');
});

test('today is a clock time, another day carries its date', () => {
    const now = new Date('2026-12-12T18:00:00+06:00');

    assert.equal(clockText('2026-12-12T15:05:00+06:00', now, TZ), '3:05 PM');
    assert.equal(clockText('2026-12-12T00:30:00+06:00', now, TZ), '12:30 AM');
    assert.equal(clockText('2026-12-10T15:05:00+06:00', now, TZ), '10 Dec, 3:05 PM');
    // 11 pm UTC on the 11th is already the 12th in Dhaka: "today" is the shop's day.
    assert.equal(clockText('2026-12-11T23:00:00Z', now, TZ), '5:00 AM');
});

test('a missing or broken time is blank, not "Invalid Date"', () => {
    assert.equal(clockText(null), '');
    assert.equal(clockText(''), '');
    assert.equal(clockText('not a date'), '');
});

test('every tag has its words in en, bn and ar, each with its placeholder', async () => {
    assert.deepEqual([...SMS_LABELS].sort(), ['label.lead_sms_failed', 'label.lead_sms_opened', 'label.lead_sms_sent']);

    for (const language of ['en', 'bn', 'ar']) {
        const labels = JSON.parse(await read(`resources/js/languages/${language}.json`)).label;

        assert.match(labels.lead_sms_sent, /\{time\}/, language);
        assert.match(labels.lead_sms_opened, /\{time\}/, language);
        assert.match(labels.lead_sms_failed, /\{reason\}/, language);
        for (const name of ['days', 'sent', 'opened', 'ordered']) {
            assert.ok(labels.lead_sms_summary.includes(`{${name}}`), `${language} summary names {${name}}`);
        }
        // vue-i18n reads a brace as a placeholder: the hint must spell none.
        assert.ok(labels.lead_sms_link_hint.length > 20, language);
        assert.doesNotMatch(labels.lead_sms_link_hint, /[{}|@]/, language);
    }
});
