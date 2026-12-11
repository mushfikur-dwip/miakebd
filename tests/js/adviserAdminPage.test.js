import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { fileURLToPath } from 'node:url';
import { probeFailure } from '../../resources/js/services/adviser/adviserProbe.js';

// Admin -> AI Helper (2026-12-05): the mascot's switch, name, greeting,
// daily counters and the request-ceiling probe. A sidebar row without its
// page, or a page whose labels are missing in one language, both fail
// silently in the browser, so they are pinned here.

const root = fileURLToPath(new URL('../../', import.meta.url));
const read = (file) => fs.readFileSync(root + file, 'utf8');

const page = read('resources/js/components/admin/adviser/AdviserComponent.vue');
const languages = Object.fromEntries(['en', 'bn', 'ar'].map((code) => [code, JSON.parse(read(`resources/js/languages/${code}.json`))]));

test('the page is routed at the sidebar address, behind the settings permission', () => {
    const routes = read('resources/js/router/modules/adviserRoutes.js');

    assert.match(routes, /path:\s*"\/admin\/ai-helper"/);
    assert.match(routes, /permissionUrl:\s*"settings"/);
    assert.match(routes, /components\/admin\/adviser\/AdviserComponent/);
});

test('its store module is one of the admin modules', () => {
    const modules = read('resources/js/store/adminModules.js');

    assert.match(modules, /import \{ adviser \} from "\.\/modules\/adviser"/);
    assert.match(modules, /^\s*adviser,$/m);
});

test('the store talks to the three admin endpoints and nothing else', () => {
    const store = read('resources/js/store/modules/adviser.js');
    const urls = [...store.matchAll(/["'`](admin\/[^"'`?]+)/g)].map((match) => match[1]);

    assert.deepEqual([...new Set(urls)].sort(), ['admin/adviser', 'admin/adviser/probe']);
});

test('every language has the menu label and the same page labels', () => {
    const keys = Object.keys(languages.en.adviser_admin).sort();

    assert.ok(keys.length >= 20, 'the page labels are there');

    for (const code of ['en', 'bn', 'ar']) {
        assert.equal(typeof languages[code].menu.ai_helper, 'string', `${code} menu label`);
        assert.deepEqual(Object.keys(languages[code].adviser_admin).sort(), keys, `${code} page labels`);
    }

    assert.match(languages.bn.adviser_admin.title, /[ঀ-৿]/, 'the Bangla labels are in Bangla');
});

test('every label the page uses exists', () => {
    // "adviser_admin.event_" + name is a prefix, not a key: the counters'
    // labels are checked one by one in the next test.
    const used = [...page.matchAll(/\$t\(\s*["']adviser_admin\.([a-z0-9_]+)["']/g)]
        .map((match) => match[1])
        .filter((key) => !key.endsWith('_'));

    assert.ok(used.length >= 15);
    for (const key of used) {
        assert.ok(key in languages.en.adviser_admin, `adviser_admin.${key} is missing`);
    }
});

test('the eight counters each have a label', () => {
    for (const name of ['panel_opened', 'quiz_started', 'quiz_finished', 'search_typed', 'card_opened', 'add_to_cart', 'buy_now', 'hand_off']) {
        assert.ok(('event_' + name) in languages.en.adviser_admin, name);
        assert.match(page, new RegExp(`"${name}"`), `${name} is listed on the page`);
    }
});

test('the page keeps to the admin house rules', () => {
    assert.doesNotMatch(page, /type="date"/, 'no native date inputs in the admin');
    assert.doesNotMatch(page, /\bd-block\b/, 'd-block has no CSS here');
    // The API key is never shown or typed on this page (stage 2 shows only
    // "present / missing").
    assert.doesNotMatch(page, /api[_ ]?key/i);
});

test('the probe never asks for more than 40 seconds', () => {
    assert.match(page, /max="40"/);
    assert.match(page, /Math\.min\(40,/);
});

// The server test decides how stage 2 is built, and its owner is not a
// programmer: a refusal or a lost connection must not read as "this hosting
// cuts requests at 3 seconds".
test('a refused server test is not reported as the hosting cutting the request', () => {
    // Signed out, no permission, an expired page, too many tests in a
    // minute: the server answered, at once, and nothing was measured.
    for (const status of [401, 403, 419, 422, 429]) {
        assert.deepEqual(probeFailure({ response: { status } }), { kind: 'refused', status });
    }
});

test('an error page after the wait is the hosting stopping the request', () => {
    for (const status of [408, 500, 502, 503, 504]) {
        assert.deepEqual(probeFailure({ response: { status } }), { kind: 'stopped', status });
    }
});

test('no answer at all is a cut-off', () => {
    assert.deepEqual(probeFailure(new Error('Network Error')), { kind: 'cut', status: 0 });
    assert.deepEqual(probeFailure({ response: undefined }), { kind: 'cut', status: 0 });
    assert.deepEqual(probeFailure(undefined), { kind: 'cut', status: 0 });
});

test('the page says which of the three happened, in every language', () => {
    assert.match(page, /probeFailure\(/, 'the page asks probeFailure what the failure was');

    for (const key of ['probe_cut', 'probe_stopped', 'probe_refused']) {
        assert.match(page, new RegExp('adviser_admin\\.' + key), `the page can say ${key}`);
        for (const code of ['en', 'bn', 'ar']) {
            assert.equal(typeof languages[code].adviser_admin[key], 'string', `${code} ${key}`);
        }
    }

    // A refusal names its code and carries no seconds: nothing was measured.
    assert.match(languages.en.adviser_admin.probe_refused, /\{status\}/);
    assert.doesNotMatch(languages.en.adviser_admin.probe_refused, /\{seconds\}/);
    assert.match(languages.en.adviser_admin.probe_stopped, /\{seconds\}/);
    assert.match(languages.en.adviser_admin.probe_stopped, /\{status\}/);
    // No answer can also be the owner's own internet: the line says so.
    assert.match(languages.en.adviser_admin.probe_cut, /internet/i);
});
