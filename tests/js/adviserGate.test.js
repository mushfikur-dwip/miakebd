import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { fileURLToPath } from 'node:url';
import { adviserOn, hiddenOnRoute, hiddenOnPath, showLauncher } from '../../resources/js/services/adviser/adviserGate.js';

// Where the mascot's launcher may show (2026-12-05). She ships switched off,
// and even switched on she stays out of the checkout funnel, the order page,
// the sign-in pages and the review-reminder page. The storefront draws its
// shell one tick before the router has matched a route, so the rule has to
// hold for that blank route too, or she flashes on /checkout.

const root = fileURLToPath(new URL('../../', import.meta.url));
const on = { adviser_status: 5 };
const home = { name: 'frontend.home', path: '/', matched: [{}] };
const blank = { name: undefined, path: '/', matched: [] };

test('she is off until the switch is saved as On', () => {
    assert.equal(adviserOn(undefined), false);
    assert.equal(adviserOn({}), false);
    assert.equal(adviserOn({ adviser_status: 10 }), false);
    assert.equal(adviserOn({ adviser_status: 5 }), true);
    // Settings arrive as strings.
    assert.equal(adviserOn({ adviser_status: '5' }), true);
});

test('checkout, the order page, sign-in and the review page hide her', () => {
    for (const name of [
        'frontend.checkout', 'frontend.checkout.cartList', 'frontend.checkout.checkout', 'frontend.checkout.payment',
        'frontend.account.orderDetails', 'auth.login', 'auth.signup', 'auth.resetPassword', 'frontend.rate',
    ]) {
        assert.equal(hiddenOnRoute(name), true, name);
    }
});

test('shop pages and the rest of the account keep her', () => {
    for (const name of ['frontend.home', 'frontend.product.details', 'frontend.account.overview', 'frontend.account.orderHistory', undefined, null]) {
        assert.equal(hiddenOnRoute(name), false, String(name));
    }
});

test('the same pages are recognised by address, before the router has matched', () => {
    for (const path of [
        '/checkout', '/checkout/cart-list', '/checkout/checkout', '/checkout/payment',
        '/account/order-details/15', '/rate/12/abc', '/login', '/signup/verify', '/forgot-password/reset-password',
    ]) {
        assert.equal(hiddenOnPath(path), true, path);
    }

    for (const path of ['/', '/product/cosrx-snail', '/account/overview', '/checkout-offers', '/login-help', '/rates', undefined]) {
        assert.equal(hiddenOnPath(path), false, String(path));
    }
});

test('every sign-in page the router knows is hidden by address', () => {
    const routes = fs.readFileSync(root + 'resources/js/router/modules/authRoutes.js', 'utf8');
    const paths = [...routes.matchAll(/path:\s*['"]([^'"]+)['"]/g)].map((match) => match[1]);

    assert.ok(paths.length >= 6, 'the sign-in routes were found');
    for (const path of paths) {
        assert.equal(hiddenOnPath(path), true, path);
    }
});

test('the hidden addresses are the ones the storefront router uses', () => {
    const routes = fs.readFileSync(root + 'resources/js/router/modules/frontendRoutes.js', 'utf8');

    assert.match(routes, /path:\s*"\/checkout"/);
    assert.match(routes, /path:\s*"\/account"/);
    assert.match(routes, /path:\s*"order-details\/:id"/);
    assert.match(routes, /path:\s*"\/rate\/:order\/:token"/);
});

test('the blank first tick is judged by the address bar', () => {
    assert.equal(showLauncher({ setting: on, route: blank, pathname: '/checkout', isFrontend: true }), false);
    assert.equal(showLauncher({ setting: on, route: blank, pathname: '/', isFrontend: true }), true);
});

test('a matched route is judged by its name and its own path', () => {
    assert.equal(showLauncher({ setting: on, route: home, pathname: '/', isFrontend: true }), true);
    assert.equal(showLauncher({
        setting: on, isFrontend: true, pathname: '/',
        route: { name: 'frontend.checkout.checkout', path: '/checkout/checkout', matched: [{}, {}] },
    }), false);
    // The address bar still shows the page being left during a navigation:
    // once a route has matched, the stale address is not consulted.
    assert.equal(showLauncher({ setting: on, route: home, pathname: '/checkout', isFrontend: true }), true);
});

test('she never shows in the admin, or switched off, or before settings load', () => {
    assert.equal(showLauncher({ setting: on, route: home, pathname: '/', isFrontend: false }), false);
    assert.equal(showLauncher({ setting: { adviser_status: 10 }, route: home, pathname: '/', isFrontend: true }), false);
    assert.equal(showLauncher({ setting: undefined, route: home, pathname: '/', isFrontend: true }), false);
    assert.equal(showLauncher({ setting: on, route: undefined, pathname: undefined, isFrontend: true }), true);
});
