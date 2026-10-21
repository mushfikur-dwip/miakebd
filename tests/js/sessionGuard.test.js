import { test } from 'node:test';
import assert from 'node:assert/strict';
import { AxiosHeaders } from 'axios';
import { isDeadSession } from '../../resources/js/services/sessionGuard.js';

const refused = (authorization, status = 401) => ({
    config: { headers: new AxiosHeaders({ Authorization: authorization }) },
    response: { status, data: { message: 'Unauthenticated.' } },
});

// The shopper on the payment page kept getting "Unauthenticated." for a token
// the server had already revoked, because the store still held it.
test('a 401 for the token held right now ends the session', () => {
    assert.equal(isDeadSession(refused('Bearer 12|abc'), '12|abc'), true);
});

test('plain header objects are read too', () => {
    const error = { config: { headers: { Authorization: 'Bearer 12|abc' } }, response: { status: 401 } };
    assert.equal(isDeadSession(error, '12|abc'), true);
});

// A request that left before a fresh login comes back refused for the OLD
// token; it must not sign the new session out.
test('a 401 for an older token leaves the current session alone', () => {
    assert.equal(isDeadSession(refused('Bearer 11|old'), '12|abc'), false);
});

test('nothing to end when signed out or the request carried no token', () => {
    assert.equal(isDeadSession(refused('Bearer 12|abc'), null), false);
    assert.equal(isDeadSession(refused(''), '12|abc'), false);
});

test('other failures are not session failures', () => {
    assert.equal(isDeadSession(refused('Bearer 12|abc', 422), '12|abc'), false);
    assert.equal(isDeadSession(refused('Bearer 12|abc', 403), '12|abc'), false);
    assert.equal(isDeadSession({ message: 'Network Error' }, '12|abc'), false);
    assert.equal(isDeadSession(null, '12|abc'), false);
});
