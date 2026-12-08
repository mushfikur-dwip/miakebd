import forEach from "lodash/forEach";
import { exceedsStock } from "../../services/posStockRule";

export const posCart = {
    namespaced: true,
    state: {
        lists: [],
        subtotal: 0,
        total: 0,
        discount: 0,
        totalTax: 0,
        // The branch selected in the till. Shared here so the product modal
        // and the barcode scanner ask for the same branch's stock as the
        // grid, without threading a prop through every component.
        outlet: null
    },
    getters: {
        lists: function (state) {
            return state.lists;
        },
        outlet: function (state) {
            return state.outlet;
        },
        subtotal: function (state) {
            return state.subtotal;
        },
        discount: function (state) {
            return state.discount;
        },
        total: function (state) {
            return state.total;
        },
        totalTax: function (state) {
            return state.totalTax;
        }
    },
    actions: {
        lists: function (context, payload) {
            return new Promise((resolve, reject) => {
                // While the "stock cannot be zero" switch is on, a counted
                // product stops at what the branch holds (stock_limited).
                const held   = context.state.lists.find(list => list.product_id === payload.product_id && list.variation_id === payload.variation_id);
                const wanted = (held ? held.quantity : 0) + payload.quantity;
                if (exceedsStock(payload, wanted)) {
                    // stock lets the message say how many the branch has.
                    reject({ message: 'stockOut', name: payload.name, stock: Number(payload.stock ?? 0) });
                    return;
                }
                if (Object.keys(payload).length > 0) {
                    let isNew        = false;
                    let productMatch = false;
                    if (context.state.lists.length === 0) {
                        isNew = true;
                    } else {
                        forEach(context.state.lists, (list, listKey) => {
                            if (list.product_id === payload.product_id && list.variation_id === payload.variation_id) {
                                productMatch = true;
                                // Past the branch's count only while the switch
                                // is off, or for an uncounted product (checked
                                // above); such a sale is marked beyond stock.
                                context.state.lists[listKey].quantity += payload.quantity;
                                context.state.lists[listKey].stock = payload.stock;
                                context.state.lists[listKey].stock_limited = Boolean(payload.stock_limited);
                            }
                        });

                        if (!productMatch) {
                            isNew = true;
                        }
                        productMatch = false;
                    }

                    if (isNew) {
                        context.state.lists.push({
                            name: payload.name,
                            product_id: payload.product_id,
                            image: payload.image,
                            variation_names: payload.variation_names,
                            variation_id: payload.variation_id,
                            sku: payload.sku,
                            stock: payload.stock,
                            stock_limited: Boolean(payload.stock_limited),
                            taxes: payload.taxes,
                            shipping: payload.shipping,
                            quantity: payload.quantity,
                            discount: payload.discount,
                            price: payload.price,
                            old_price: payload.old_price,
                            total_tax: 0,
                            subtotal: 0,
                            total: 0,
                            total_price: payload.total_price
                        });
                        isNew = false;
                    }
                }
                context.commit("taxCalculation");
                context.commit("subtotal");
                resolve({data: context.state.lists, status: true});
            });
        },
        quantity: function (context, payload) {
            const line = context.state.lists[payload.id];
            if (line) {
                const wanted = payload.status === "increment" ? line.quantity + 1
                    : payload.status === "decrement" ? line.quantity - 1 : Number(payload.status);
                if (exceedsStock(line, wanted)) {
                    return Promise.reject({ message: 'stockOut', name: line.name, stock: Number(line.stock ?? 0) });
                }
            }
            context.commit("quantity", payload);
            context.commit("taxCalculation");
            context.commit("subtotal");
        },
        remove: function (context, payload) {
            context.commit("remove", payload);
            context.commit("taxCalculation");
            context.commit("subtotal");
        },
        resetCart: function (context) {
            context.commit('resetCart');
        },
        discount: function (context, payload) {
            context.commit("discount", payload);
            context.commit("subtotal");
        }
    },
    mutations: {
        subtotal: function (state) {
            state.total = 0;
            if (state.lists.length > 0) {
                let subtotal = 0;
                let total    = 0;
                forEach(state.lists, (list, listKey) => {
                    state.lists[listKey].subtotal = state.lists[listKey].price * state.lists[listKey].quantity;
                    state.lists[listKey].total    = ((state.lists[listKey].price * state.lists[listKey].quantity) + state.lists[listKey].total_tax) - state.lists[listKey].discount;
                    subtotal                      += state.lists[listKey].subtotal;
                    total                         += state.lists[listKey].total;
                });
                state.subtotal = subtotal;
                state.total    = total;
            } else {
                state.subtotal = 0;
                state.total    = 0;
            }

            if(state.discount > 0 && state.total > 0) {
                state.total -= state.discount;
            }

        },
        quantity: function (state, payload) {
            if (payload.status === "increment") {
                state.lists[payload.id].quantity++;
            } else if (payload.status === "decrement") {
                if (state.lists[payload.id].quantity !== 1) {
                    state.lists[payload.id].quantity--;
                }
            } else {
                state.lists[payload.id].quantity = payload.status;
            }

            state.lists[payload.id].total_price = state.lists[payload.id].price * state.lists[payload.id].quantity;
        },
        remove: function (state, payload) {
            state.lists.splice(payload.id, 1);
        },
        discount: function (state, payload) {
            state.discount = Number(payload);
        },
        taxCalculation: function (state) {
            let stateTotalTax = 0;
            forEach(state.lists, (list, listKey) => {
                if (list.taxes.length > 0) {
                    let taxes     = [];
                    let total_tax = 0;
                    forEach(list.taxes, (tax, taxKey) => {
                        if (tax.tax_rate > 0) {
                            let taxPercentagePrice = ((list.price / 100) * parseFloat(tax.tax_rate));
                            total_tax += taxPercentagePrice;
                            taxes.push({
                                id: tax.id,
                                name: tax.name,
                                code: tax.code,
                                tax_rate: parseFloat(tax.tax_rate),
                                tax_amount: parseFloat(taxPercentagePrice)
                            })
                        }
                    });
                    state.lists[listKey].taxes     = taxes;
                    state.lists[listKey].total_tax = (total_tax * state.lists[listKey].quantity);
                }
                stateTotalTax += state.lists[listKey].total_tax;
            });
            state.totalTax = stateTotalTax;
        },
        outlet: function (state, payload) {
            state.outlet = payload;
        },
        resetCart: function (state) {
            state.lists          = [];
            state.subtotal       = 0;
            state.total          = 0;
            state.discount       = 0;
            state.totalTax       = 0;
            // The branch is deliberately kept - the till stays on the same
            // branch for the next customer.
        }
    },
};
