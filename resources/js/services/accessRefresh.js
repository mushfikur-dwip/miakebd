/**
 * Keeps the admin sidebar and page permissions current.
 *
 * They used to arrive only in the sign-in answer and were kept in the
 * browser from then on, so a permission the owner gave a role - Stock, say -
 * never reached anyone already signed in with that role, not even after a
 * reload: no menu entry, and the page itself refused. They are fetched again
 * from /profile/access (built the same way sign-in builds them) once per page
 * load, and again when a page is refused.
 *
 * Dependencies are passed in so this can be tested without a browser.
 *
 * @param {{ get: (url: string) => Promise<any>, commit: (data: object) => void, apply: (permission: array) => void, now?: () => number }} deps
 * @returns {(maxAge?: number) => Promise<boolean>} resolves true when fresh access was applied
 */
export function createAccessRefresher({ get, commit, apply, now = () => Date.now() }) {
    let pending = null;
    let askedAt = 0;

    return function refreshAccess(maxAge = Infinity) {
        if (pending && now() - askedAt < maxAge) {
            return pending;
        }

        askedAt = now();
        pending = Promise.resolve()
            .then(() => get("profile/access"))
            .then((res) => {
                const data = res && res.data;
                if (!data || !Array.isArray(data.permission)) {
                    return false;
                }
                commit(data);
                apply(data.permission);
                return true;
            })
            // Offline or signed out: keep what this browser already knows.
            .catch(() => false);

        return pending;
    };
}

/**
 * Whether a resolved route is refused, read from its matched records rather
 * than `to.meta`: vue-router merges `to.meta` once, before the guard runs, so
 * it cannot see access applied during the guard. Same merge order - the
 * deepest record wins.
 */
export function routeDenied(matched) {
    const meta = Object.assign({}, ...(matched || []).map((record) => (record && record.meta) || {}));

    return meta.access === false;
}
