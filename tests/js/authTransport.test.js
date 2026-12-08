import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import { parse } from '@vue/compiler-sfc';
import { loadStoreModule, storeContext } from './helpers/loadStoreModule.js';

const read = (path) => fs.readFile(new URL('../../resources/js/' + path, import.meta.url), 'utf8');

async function sfc(path) {
    const { descriptor, errors } = parse(await read('components/' + path));
    assert.deepEqual(errors, []);
    return descriptor;
}

const loadAuth = (axios) => loadStoreModule(new URL('../../resources/js/store/modules/auth.js', import.meta.url), { axios });

// The sign-in token no longer reaches the store: the server keeps it in an
// HttpOnly cookie and answers with token: null.
test('a cookie sign-in leaves no token in the store and bumps the epoch', async () => {
    const { auth } = await loadAuth({
        post: async () => ({ data: { token: null, token_transport: 'cookie', user: { id: 1, name: 'Rima' }, menu: [], permission: [] } }),
    });
    const context = storeContext(auth);
    const before = auth.getters.authEpoch(context.state);

    await context.dispatch('login', { email: 'rima@example.com', password: 'x' });

    assert.equal(context.state.authStatus, true);
    assert.equal(context.state.authToken, null);
    assert.equal(context.state.authInfo.name, 'Rima');
    assert.equal(auth.getters.authEpoch(context.state), before + 1);

    context.commit('authLogout');
    assert.equal(auth.getters.authEpoch(context.state), before + 2);
});

// A staff sign-in from a new device answers 202 with a challenge: nothing is
// signed in until the code is answered.
test('a login that needs a code does not sign anyone in; the code does', async () => {
    const calls = [];
    const { auth } = await loadAuth({
        post: async (url, payload) => {
            calls.push([url, payload]);
            if (url === 'auth/login') {
                return { data: { status: true, mfa_required: true, challenge: 'c'.repeat(48), via: 'sms', destination: '•••• 1111' } };
            }
            if (url === 'auth/login/otp') {
                assert.deepEqual(payload, { challenge: 'c'.repeat(48), token: '482113' });
                return { data: { token: null, user: { id: 2, name: 'Owner' }, menu: [], permission: [], weak_password: false } };
            }
            throw new Error('unexpected ' + url);
        },
    });
    const context = storeContext(auth);

    const first = await context.dispatch('login', { email: 'owner@example.com', password: 'x' });
    assert.equal(first.data.mfa_required, true);
    assert.equal(context.state.authStatus, false);
    assert.equal(context.state.authToken, null);

    await context.dispatch('loginOtp', { challenge: 'c'.repeat(48), token: '482113' });
    assert.equal(context.state.authStatus, true);
    assert.equal(context.state.authInfo.name, 'Owner');
});

test('a token held from before the cookie is forgotten once moved', async () => {
    const { auth } = await loadAuth({});
    const context = storeContext(auth);
    context.state.authStatus = true;
    context.state.authToken = '12|abc';

    context.commit('authTokenMoved');

    assert.equal(context.state.authToken, null);
    assert.equal(context.state.authStatus, true);
});

test('every request asks for cookie transport and never sends an empty Authorization header', async () => {
    const app = await read('app.js');

    assert.match(app, /config\.headers\['X-Token-Cookie'\] = '1'/);
    assert.match(app, /config\.authEpoch = store\.getters\.authEpoch/);
    assert.doesNotMatch(app, /Authorization'\] = token \? `Bearer \$\{token\}` : ''/, 'no empty Authorization header');
    assert.match(app, /if \(token\) \{\s*config\.headers\['Authorization'\] = `Bearer \$\{token\}`;/);
    // One-off migration of a token the page still holds.
    assert.match(app, /if \(store\.getters\.authToken\) \{\s*axios\.post\('auth\/cookie'\)\s*\.then\(\(\) => store\.commit\('authTokenMoved'\)\)/);
    // The boot answer is for guests, decided by sign-in state, not by a token.
    assert.match(app, /guest: !store\.getters\.authStatus/);
    assert.match(app, /isDeadSession\(error, \{\s*authStatus: store\.getters\.authStatus,/);
});

test('the sign-in screen has the code step', async () => {
    const login = await sfc('frontend/auth/LoginComponent.vue');

    assert.match(login.template.content, /<form v-if="mfa\.challenge"[^>]*@submit\.prevent="verifyOtp"/);
    assert.match(login.template.content, /autocomplete="one-time-code"/);
    assert.match(login.template.content, /inputmode="numeric"/);
    assert.match(login.template.content, /@click\.prevent="resendOtp"/);
    assert.match(login.template.content, /@click\.prevent="cancelOtp"/);
    assert.match(login.template.content, /<form v-else[^>]*@submit\.prevent="login"/);
    assert.match(login.script.content, /if \(res\.data\.mfa_required\) \{/);
    assert.match(login.script.content, /dispatch\("loginOtp"/);
    assert.match(login.script.content, /dispatch\("loginOtpResend"/);
    assert.match(login.script.content, /res\.data\.weak_password/);
});

test('settings > site has the staff login code switch', async () => {
    const site = await sfc('admin/settings/Site/SiteComponent.vue');

    assert.match(site.template.content, /v-model="form\.site_staff_login_otp"/);
    assert.match(site.script.content, /site_staff_login_otp: res\.data\.data\.site_staff_login_otp/);

    for (const lang of ['en', 'bn', 'ar']) {
        const strings = JSON.parse(await read('languages/' + lang + '.json'));
        assert.ok(strings.label.staff_login_otp, lang + ' label.staff_login_otp');
        assert.ok(strings.label.sign_in_code, lang + ' label.sign_in_code');
        assert.ok(strings.message.login_code_enter.includes('{destination}'), lang + ' message.login_code_enter');
        assert.ok(strings.message.weak_password, lang + ' message.weak_password');
        assert.ok(strings.message.staff_login_otp_hint, lang + ' message.staff_login_otp_hint');
    }
});
