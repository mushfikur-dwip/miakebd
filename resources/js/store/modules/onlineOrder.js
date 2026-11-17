import axios from 'axios'
import appService from "../../services/appService";


export const onlineOrder = {
    namespaced: true,
    state: {
        lists: [],
        page: {},
        pagination: [],
        show: {},
        orderProducts: {},
        orderUser: {},
        orderAddress: {},
        outletAddress: {},
        temp: {
            temp_id: null,
            isEditing: false,
        },
    },
    getters: {
        lists: function (state) {
            return state.lists;
        },
        pagination: function (state) {
            return state.pagination
        },
        page: function(state) {
            return state.page;
        },
        show: function (state) {
            return state.show;
        },
        orderProducts: function (state) {
            return state.orderProducts;
        },
        orderUser: function (state) {
            return state.orderUser;
        },
        orderAddress: function (state) {
            return state.orderAddress;
        },
        outletAddress: function (state) {
            return state.outletAddress;
        },
        temp: function (state) {
            return state.temp;
        }
    },
    actions: {
        lists: function (context, payload) {
            return new Promise((resolve, reject) => {
                let url = 'admin/online-order';
                if (payload) {
                    url = url + appService.requestHandler(payload);
                }
                axios.get(url).then((res) => {
                    if(typeof payload.vuex === "undefined" || payload.vuex === true) {
                        context.commit('lists', res.data.data);
                        context.commit('page', res.data.meta);
                        context.commit('pagination', res.data);
                    }

                    resolve(res);
                }).catch((err) => {
                    reject(err);
                });
            });
        },
        save: function (context, payload) {
            return new Promise((resolve, reject) => {
                axios.post("admin/online-order", payload).then((res) => {
                    resolve(res);
                }).catch((err) => {
                    reject(err);
                });
            });
        },
        show: function (context, payload) {
            return new Promise((resolve, reject) => {
                axios.get(`admin/online-order/show/${payload}`).then((res) => {
                    context.commit('show', res.data.data);
                    context.commit("orderProducts", res.data.data.order_products);
                    context.commit("orderUser", res.data.data.user);
                    context.commit("orderAddress", res.data.data.order_address);
                    context.commit("outletAddress", res.data.data.outlet_address);
                    resolve(res);
                }).catch((err) => {
                    reject(err);
                });
            });
        },
        changeStatus: function (context, payload) {
            return new Promise((resolve, reject) => {
                axios.post(`admin/online-order/change-status/${payload.id}`,payload).then((res) => {
                    context.commit('show', res.data.data);
                    resolve(res);
                }).catch((err) => {
                    reject(err);
                });
            });
        },
        changePaymentStatus: function (context, payload) {
            return new Promise((resolve, reject) => {
                axios.post(`admin/online-order/change-payment-status/${payload.id}`,payload).then((res) => {
                    context.commit('show', res.data.data);
                    resolve(res);
                }).catch((err) => {
                    reject(err);
                });
            });
        },
        // The order page's Send to Steadfast button; answers with the order.
        steadfast: function (context, payload) {
            return new Promise((resolve, reject) => {
                axios.post(`admin/online-order/steadfast/${payload}`).then((res) => {
                    context.commit('show', res.data.data);
                    resolve(res);
                }).catch((err) => {
                    reject(err);
                });
            });
        },
        // The list's courier line: the customer's Steadfast record. Answers
        // with the row's courier block; fresh asks Steadfast again today.
        fraudCheck: function (context, payload) {
            return new Promise((resolve, reject) => {
                axios.get(`admin/online-order/fraud-check/${payload.id}` + (payload.fresh ? '?fresh=1' : '')).then((res) => {
                    context.commit('listCourier', { id: payload.id, courier: res.data.data });
                    resolve(res);
                }).catch((err) => {
                    reject(err);
                });
            });
        },
        // The list's rows whose parcel can still move, read again from
        // Steadfast; each row's courier block and status follow.
        steadfastStatuses: function (context, payload) {
            return new Promise((resolve, reject) => {
                axios.post('admin/online-order/steadfast-statuses', { ids: payload }).then((res) => {
                    (res.data.data || []).forEach((row) => {
                        context.commit('listCourier', { id: row.id, courier: row.courier });
                        context.commit('listStatus', { id: row.id, status: row.status });
                    });
                    resolve(res);
                }).catch((err) => {
                    reject(err);
                });
            });
        },
        // The list's parcel refresh button; answers with the row's courier block.
        steadfastStatus: function (context, payload) {
            return new Promise((resolve, reject) => {
                axios.post(`admin/online-order/steadfast-status/${payload}`).then((res) => {
                    context.commit('listCourier', { id: payload, courier: res.data.data });
                    // Delivered at Steadfast makes the order Delivered.
                    if (res.data.order_status) {
                        context.commit('listStatus', { id: payload, status: res.data.order_status });
                    }
                    resolve(res);
                }).catch((err) => {
                    reject(err);
                });
            });
        },
        reset: function (context) {
            context.commit('reset');
        },
        export: function (context, payload) {
            return new Promise((resolve, reject) => {
                let url = 'admin/online-order/export';
                if (payload) {
                    url = url + appService.requestHandler(payload);
                }
                axios.get(url, {responseType: 'blob'}).then((res) => {
                    resolve(res);
                }).catch((err) => {
                    reject(err);
                });
            });
        },
    },
    mutations: {
        lists: function (state, payload) {
            state.lists = payload
        },
        pagination: function (state, payload) {
            state.pagination = payload;
        },
        page: function (state, payload) {
            if(typeof payload !== "undefined" && payload !== null) {
                state.page = {
                    from: payload.from,
                    to: payload.to,
                    total: payload.total
                }
            }
        },
        show: function (state, payload) {
            state.show = payload;
        },
        // One list row's status, after Steadfast delivered its parcel.
        listStatus: function (state, payload) {
            const row = Array.isArray(state.lists) ? state.lists.find(order => order.id === payload.id) : null;
            if (row) {
                row.status = payload.status;
            }
        },
        // One list row's Steadfast block, after a check or a refresh.
        listCourier: function (state, payload) {
            const row = Array.isArray(state.lists) ? state.lists.find(order => order.id === payload.id) : null;
            if (row) {
                row.courier = payload.courier;
            }
        },
        orderProducts: function (state, payload) {
            state.orderProducts = payload;
        },
        orderUser: function (state, payload) {
            state.orderUser = payload;
        },
        orderAddress: function (state, payload) {
            state.orderAddress = payload;
        },
        outletAddress: function (state, payload) {
            state.outletAddress = payload;
        },
        reset: function(state) {
            state.temp.temp_id = null;
            state.temp.isEditing = false;
        }
    },
}
