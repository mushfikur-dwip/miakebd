import axios from "axios";
import appService from "../../services/appService";

// The Wishlist Box admin page (2026-11-16): what customers saved on the
// website together with the wishes staff note down by hand, the add form's
// customer and product suggestions, and adding or removing a staff note.
export const wishlistBox = {
    namespaced: true,
    state: {
        lists: [],
        page: {},
        pagination: [],
    },
    getters: {
        lists: function (state) {
            return state.lists;
        },
        pagination: function (state) {
            return state.pagination;
        },
        page: function (state) {
            return state.page;
        },
    },
    actions: {
        lists: function (context, payload) {
            return new Promise((resolve, reject) => {
                let url = "admin/wishlist-box";
                if (payload) {
                    url = url + appService.requestHandler(payload);
                }
                axios
                    .get(url)
                    .then((res) => {
                        context.commit("lists", res.data.data);
                        context.commit("page", res.data.meta);
                        context.commit("pagination", res.data);
                        resolve(res);
                    })
                    .catch((err) => {
                        reject(err);
                    });
            });
        },
        customers: function (context, search) {
            return axios.get("admin/wishlist-box/customers?search=" + encodeURIComponent(search));
        },
        products: function (context, search) {
            return axios.get("admin/wishlist-box/products?search=" + encodeURIComponent(search));
        },
        save: function (context, payload) {
            return axios.post("admin/wishlist-box", payload);
        },
        destroy: function (context, payload) {
            return new Promise((resolve, reject) => {
                axios
                    .delete(`admin/wishlist-box/${payload.id}`)
                    .then((res) => {
                        context.dispatch("lists", payload.search).then().catch();
                        resolve(res);
                    })
                    .catch((err) => {
                        reject(err);
                    });
            });
        },
    },
    mutations: {
        lists: function (state, payload) {
            state.lists = payload;
        },
        pagination: function (state, payload) {
            state.pagination = payload;
        },
        page: function (state, payload) {
            if (typeof payload !== "undefined" && payload !== null) {
                state.page = {
                    from: payload.from,
                    to: payload.to,
                    total: payload.total,
                };
            }
        },
    },
};
