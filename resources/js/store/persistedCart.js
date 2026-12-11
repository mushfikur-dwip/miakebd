// vuex-persistedstate stores all four modules under this key. A receipt tab
// fetching account details must not write its old cart over a newer tab's.
export function persistedCart() {
    try {
        return JSON.parse(window.localStorage.getItem('vuex'))?.frontendCart;
    } catch {
        return undefined;
    }
}

export const subscribeWithCurrentCart = (store) => (persist) => store.subscribe((mutation, state) => {
    const [module, action] = mutation.type.split('/');
    if (action && !['auth', 'frontendCart', 'posCart', 'globalState'].includes(module)) return;
    if (!mutation.type.startsWith('frontendCart/')) {
        const cart = persistedCart();
        if (cart) state = { ...state, frontendCart: cart };
    }
    persist(mutation, state);
});
