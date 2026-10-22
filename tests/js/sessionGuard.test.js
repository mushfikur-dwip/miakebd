import { test } from 'node:test';
import assert from 'node:assert/strict';
import { AxiosHeaders } from 'axios';
import { isDeadSession } from '../../resources/js/services/sessionGuard.js';

const refused = (config = {}, status = 401) => ({
    config,
    response: { status, data: { message: 'Unauthenticated.' } },
});

const session = (overrides = {}) => ({ authStatus: true, authToken: null, authEpoch: 3, ...overrides });

// The token is in an HttpOnly cookie now, so a refused request is matched to
// the session by the epoch stamped on it when it left (app.js).
test('a 401 to a request sent in this session ends the session', () => {
    assert.equal(isDeadSession(refused({ authEpoch: 3 }), session()), true);
});

// A request that left before a fresh login comes back refused for the OLD
// session; it must not sign the new one out.
test('a 401 to a request from an earlier sign-in leaves the current session alone', () => {
    assert.equal(isDeadSession(refused({ authEpoch: 2 }), session()), false);
    assert.equal(isDeadSession(refused({}), session()), false);
});

test('nothing to end when signed out', () => {
    assert.equal(isDeadSession(refused({ authEpoch: 3 }), session({ authStatus: false })), false);
    assert.equal(isDeadSession(refused({ authEpoch: 3 }), null), false);
});

// Sessions from before the cookie still hold their token in the store until
// the page has moved it; for those the Authorization header is compared.
test('a session that still holds its token compares the Authorization header', () => {
    const headers = new AxiosHeaders({ Authorization: 'Bearer 12|abc' });
    assert.equal(isDeadSession(refused({ headers, authEpoch: 3 }), session({ authToken: '12|abc' })), true);
    assert.equal(isDeadSession(refused({ headers: { Authorization: 'Bearer 12|abc' } }), session({ authToken: '12|abc' })), true);
    assert.equal(isDeadSession(refused({ headers: new AxiosHeaders({ Authorization: 'Bearer 11|old' }), authEpoch: 3 }), session({ authToken: '12|abc' })), false);
});

test('other failures are not session failures', () => {
    assert.equal(isDeadSession(refused({ authEpoch: 3 }, 422), session()), false);
    assert.equal(isDeadSession(refused({ authEpoch: 3 }, 403), session()), false);
    assert.equal(isDeadSession({ message: 'Network Error' }, session()), false);
    assert.equal(isDeadSession(null, session()), false);
});
