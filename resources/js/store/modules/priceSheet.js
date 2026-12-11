import axios from "axios";
import appService from "../../services/appService";

// The Price Sheet admin page (2026-11-16): the product list with one special
// price box each, the page's choices (categories, brands, campaigns), and the
// one-click price change with its history.
export const priceSheet = {
    namespaced: true,
    state: {
        lists: [],
        page: {},
        pagination: [],
        options: { categories: [], brands: [], campaigns: [] },
        history: [],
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
        options: function (state) {
            return state.options;
        },
        history: function (state) {
            return state.history;
        },
    },
    actions: {
        lists: function (context, payload) {
            return new Promise((resolve, reject) => {
                let url = "admin/price-sheet";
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
        options: function (context) {
            return new Promise((resolve, reject) => {
                axios
                    .get("admin/price-sheet/options")
                    .then((res) => {
                        context.commit("options", res.data.data);
                        resolve(res);
                    })
                    .catch((err) => {
                        reject(err);
                    });
            });
        },
        // The typed boxes. The page reads the answer row by row, so nothing
        // is committed here.
        saveBoxes: function (context, payload) {
            return axios.post("admin/price-sheet/special", payload);
        },
        // A GET: it writes nothing, and a POST under /admin would empty the
        // storefront's cache each time the dialog recalculated.
        preview: function (context, payload) {
            return axios.get("admin/price-sheet/change/preview" + appService.requestHandler(payload));
        },
        change: function (context, payload) {
            return axios.post("admin/price-sheet/change", payload);
        },
        history: function (context) {
            return new Promise((resolve, reject) => {
                axios
                    .get("admin/price-sheet/change")
                    .then((res) => {
                        context.commit("history", res.data.data);
                        resolve(res);
                    })
                    .catch((err) => {
                        reject(err);
                    });
            });
        },
        undo: function (context, id) {
            return axios.post(`admin/price-sheet/change/${id}/undo`);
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
        options: function (state, payload) {
            state.options = {
                categories: (payload && payload.categories) || [],
                brands: (payload && payload.brands) || [],
                campaigns: (payload && payload.campaigns) || [],
            };
        },
        history: function (state, payload) {
            state.history = payload || [];
        },
        // One row's box after a save: the price and offer now in force. The
        // row is patched in place, so the list is not redrawn under the
        // owner's cursor.
        answer: function (state, payload) {
            const row = state.lists.find((item) => item.id === payload.product_id);

            if (row) {
                row.special_price = payload.special_price;
                row.offer = payload.offer;
            }
        },
    },
};
