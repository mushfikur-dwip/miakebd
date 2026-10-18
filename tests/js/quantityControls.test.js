import { test } from 'node:test';
import assert from 'node:assert/strict';
import { loadVueComponent } from './helpers/loadVueComponent.js';

const components = [
    ['cart drawer', '../../resources/js/components/layouts/frontend/FrontendCartComponent.vue', false],
    ['checkout cart', '../../resources/js/components/frontend/checkout/cartList/CartListComponent.vue', false],
    ['product detail', '../../resources/js/components/frontend/product/ProductDetailsComponent.vue', true],
];

for (const [name, path, isDetail] of components) {
    const component = await loadVueComponent(new URL(path, import.meta.url));
    const makeContext = (overrides = {}) => {
        const product = { quantity: 1, stock: 20, maximum_purchase_quantity: 0, price: 10, totalPrice: 10, ...overrides };
        const dispatched = [];
        const context = {
            ...component.methods,
            temp: product,
            $t: key => key,
            $store: {
                dispatch(action, payload) {
                    dispatched.push({ action, payload });
                    product.quantity = payload.status;
                    return Promise.resolve();
                },
            },
        };
        return { context, product, dispatched };
    };
    const increment = ({ context, product }) => isDetail
        ? context.quantityIncrement()
        : context.quantityIncrement(0, product);
    const typeQuantity = ({ context, product }, value, type = 'keyup') => {
        const event = { type, target: { value } };
        if (isDetail) {
            product.quantity = value;
            context.quantityUp(event);
        } else {
            context.quantityUp(0, product, event);
        }
        return event;
    };

    test(`${name}: zero purchase limit permits incrementing persisted string quantities`, () => {
        const state = makeContext({ quantity: '2' });
        increment(state);
        assert.equal(state.product.quantity, 3);
        assert.equal(typeof state.product.quantity, 'number');
        assert.equal(state.context.quantityAtLimit(state.product), false);
        if (isDetail) assert.equal(state.product.totalPrice, 30);
    });

    test(`${name}: positive stock and purchase limits clamp once and mark the limit`, () => {
        for (const limits of [
            { quantity: 2, stock: 2, maximum_purchase_quantity: 2 },
            { quantity: 8, stock: 3, maximum_purchase_quantity: 2 },
            { quantity: 2, stock: 2, maximum_purchase_quantity: 0 },
            { quantity: 2, stock: 20, maximum_purchase_quantity: 2 },
        ]) {
            const state = makeContext(limits);
            increment(state);
            assert.equal(state.product.quantity, 2);
            assert.equal(state.context.quantityAtLimit(state.product), true);
            if (isDetail) assert.equal(state.product.totalPrice, 20);
        }
    });

    test(`${name}: typed quantities become positive whole numbers`, () => {
        for (const [input, expected] of [['3', 3], ['0', 1], ['-4', 1], ['2.5', 2], ['', 1], ['invalid', 1]]) {
            const state = makeContext();
            const event = typeQuantity(state, input, 'blur');
            assert.equal(state.product.quantity, expected);
            assert.equal(typeof state.product.quantity, 'number');
            if (!isDetail) assert.equal(event.target.value, expected);
            if (isDetail) assert.equal(state.product.totalPrice, expected * 10);
        }
    });

    test(`${name}: typing an empty box waits until blur without dispatching a cart change`, () => {
        const state = makeContext({ quantity: 2 });
        typeQuantity(state, '');
        assert.equal(state.dispatched.length, 0);
        assert.equal(state.product.quantity, isDetail ? '' : 2);
        typeQuantity(state, '', 'blur');
        assert.equal(state.product.quantity, 1);
    });

    test(`${name}: missing or zero stock does not turn a typed quantity into zero`, () => {
        for (const stock of [0, null, undefined]) {
            const state = makeContext({ stock });
            typeQuantity(state, '4', 'blur');
            assert.equal(state.product.quantity, 4);
            assert.equal(state.context.quantityAtLimit(state.product), false);
        }
    });
}
