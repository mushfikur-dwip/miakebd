/**
 * A 401 answered to the token this browser is holding right now means that
 * session is over: the token was revoked (a guest account claimed or
 * registered on another device, a password reset, a deactivated account, a
 * logout elsewhere) and every later request with it will be refused too. The
 * store went on believing it was signed in, so the shopper kept getting
 * "Unauthenticated." - at checkout, on "Confirm Order", with no way forward.
 *
 * Only the token currently held counts. A request that left with an older
 * token - one still in flight across a login - must not sign out the new one.
 */
export function isDeadSession(error, currentToken) {
    const response = error && error.response;

    if (!response || response.status !== 401 || !currentToken) {
        return false;
    }

    const headers = (error.config && error.config.headers) || {};
    const sent = typeof headers.get === 'function'
        ? headers.get('Authorization')
        : (headers.Authorization || headers.authorization);

    return sent === 'Bearer ' + currentToken;
}

export default { isDeadSession };
