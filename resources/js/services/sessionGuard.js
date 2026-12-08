/**
 * A 401 answered to a request this session sent means the session is over:
 * the token was revoked (a guest account claimed or registered on another
 * device, a password reset, a deactivated account, a logout elsewhere, a
 * token idle for too long) and every later request will be refused too. The
 * store went on believing it was signed in, so the shopper kept getting
 * "Unauthenticated." - at checkout, on "Confirm Order", with no way forward.
 *
 * The token itself now travels in an HttpOnly cookie the page cannot read
 * (see App\Support\AuthCookie), so a refused request is matched to the
 * session by its epoch: a counter the auth store bumps on every sign-in and
 * sign-out, stamped on each request as it leaves. A request that left
 * before a fresh login comes back with the old epoch and must not sign the
 * new session out.
 *
 * Older sessions still hold a token in the store until the page moves it
 * into the cookie; for those the Authorization header is compared as before.
 */
export function isDeadSession(error, session) {
    const response = error && error.response;

    if (!response || response.status !== 401 || !session || !session.authStatus) {
        return false;
    }

    const config = (error.config) || {};

    if (session.authToken) {
        const headers = config.headers || {};
        const sent = typeof headers.get === 'function'
            ? headers.get('Authorization')
            : (headers.Authorization || headers.authorization);

        return sent === 'Bearer ' + session.authToken;
    }

    return typeof config.authEpoch === 'number' && config.authEpoch === session.authEpoch;
}

export default { isDeadSession };
