import axios from "axios";

// Admin -> AI Helper (2026-12-05): the storefront mascot's switch, name and
// greeting, the daily counters of how her panel is used, and the
// request-ceiling probe. The storefront itself never uses this module: it
// reads her settings from frontendSetting like every other shop setting.
export const adviser = {
    namespaced: true,
    state: {
        settings: {},
        figures: {},
    },
    getters: {
        settings: function (state) {
            return state.settings;
        },
        figures: function (state) {
            return state.figures;
        },
    },
    actions: {
        show: function (context) {
            return axios.get("admin/adviser").then((res) => {
                context.commit("page", res.data.data);
                return res;
            });
        },
        save: function (context, payload) {
            return axios.put("admin/adviser", payload).then((res) => {
                context.commit("page", res.data.data);
                return res;
            });
        },
        // Holds one request open for `seconds`. Nothing is stored: the page
        // times it itself, because a request the host cuts off never answers.
        probe: function (context, seconds) {
            return axios.get("admin/adviser/probe?seconds=" + encodeURIComponent(seconds), { timeout: 0 });
        },
    },
    mutations: {
        page: function (state, payload) {
            state.settings = (payload && payload.settings) || {};
            state.figures = (payload && payload.figures) || {};
        },
    },
};
