import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import { createAccessRefresher, routeDenied } from '../../resources/js/services/accessRefresh.js';
import { loadStoreModule, storeContext } from './helpers/loadStoreModule.js';

// A permission the owner gave a role (Stock, say) never reached staff already
// signed in: the sidebar and page permissions were saved at sign-in and kept.

const fresh = {
    menu: [{ url: '#', children: [{ url: 'stock' }] }],
    permission: [{ url: 'stock', access: true }, { url: 'pos', access: false }],
    defaultPermission: { url: 'stock' },
    defaultMenu: { url: 'stock' },
};

function refresher({ answer = () => Promise.resolve({ data: fresh }), clock = { t: 0 } } = {}) {
    const calls = { get: [], commit: [], apply: [] };
    const refresh = createAccessRefresher({
        get: (url) => { calls.get.push(url); return answer(); },
        commit: (data) => calls.commit.push(data),
        apply: (permission) => calls.apply.push(permission),
        now: () => clock.t,
    });

    return { refresh, calls, clock };
}

test('the fresh menu and permissions are fetched, stored and applied to the routes', async () => {
    const { refresh, calls } = refresher();

    assert.equal(await refresh(), true);
    assert.deepEqual(calls.get, ['profile/access']);
    assert.deepEqual(calls.commit, [fresh]);
    assert.deepEqual(calls.apply, [fresh.permission]);
});

test('once per page load: later navigations reuse the answer', async () => {
    const { refresh, calls } = refresher();

    await refresh();
    await refresh();
    await refresh();

    assert.equal(calls.get.length, 1);
});

test('a refused page asks again unless the last answer is only seconds old', async () => {
    const { refresh, calls, clock } = refresher();

    await refresh();
    clock.t = 3000;
    await refresh(5000);
    assert.equal(calls.get.length, 1, 'the page-load answer is fresh enough');

    clock.t = 60000;
    await refresh(5000);
    assert.equal(calls.get.length, 2, 'a minute later the server is asked again');
});

test('a failed request leaves what the browser knew untouched', async () => {
    const { refresh, calls } = refresher({ answer: () => Promise.reject(new Error('offline')) });

    assert.equal(await refresh(), false);
    assert.deepEqual(calls.commit, []);
    assert.deepEqual(calls.apply, []);
});

test('a refusal is read from the matched records, deepest first', () => {
    assert.equal(routeDenied([{ meta: { permissionUrl: 'stock', access: true } }, { meta: { access: false } }]), true);
    assert.equal(routeDenied([{ meta: { access: false } }, { meta: { access: true } }]), false);
    assert.equal(routeDenied([{ meta: {} }]), false);
    assert.equal(routeDenied(undefined), false);
});

test('a record whose access changes during the guard is seen as changed', () => {
    const record = { meta: { permissionUrl: 'stock', access: false } };
    const matched = [record];
    assert.equal(routeDenied(matched), true);

    record.meta.access = true;
    assert.equal(routeDenied(matched), false);
});

test('the store swaps in the fresh access and leaves the session alone', async () => {
    const { auth } = await loadStoreModule(new URL('../../resources/js/store/modules/auth.js', import.meta.url));
    const ctx = storeContext(auth);
    ctx.commit('authLogin', { token: null, user: { id: 7 }, menu: [], permission: [{ url: 'stock', access: false }], defaultPermission: {}, defaultMenu: {} });
    const epoch = ctx.state.authEpoch;

    ctx.commit('authAccess', fresh);

    assert.deepEqual(ctx.state.authMenu, fresh.menu);
    assert.deepEqual(ctx.state.authPermission, fresh.permission);
    assert.deepEqual(ctx.state.authDefaultPermission, fresh.defaultPermission);
    assert.deepEqual(ctx.state.authDefaultMenu, fresh.defaultMenu);
    assert.equal(ctx.state.authStatus, true);
    assert.equal(ctx.state.authEpoch, epoch, 'not a new sign-in');
    assert.deepEqual(ctx.state.authInfo, { id: 7 });
});

test('the router asks before refusing an admin page', async () => {
    const source = await fs.readFile(new URL('../../resources/js/router/index.js', import.meta.url), 'utf8');

    assert.match(source, /createAccessRefresher\(\{/);
    assert.match(source, /commit: \(data\) => store\.commit\("authAccess", data\)/);
    assert.match(source, /let denied = routeDenied\(to\.matched\);\s*if \(denied\) \{\s*await refreshed;\s*await refreshAccess\(5000\);/);
    assert.doesNotMatch(source, /if \(to\.meta\.access === false\)/, 'the stale merged meta no longer decides');
});
