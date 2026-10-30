import axios from "axios";
import appService from "../../services/appService";

// Task 5: the Customer Follow-up admin page. The list, summary and export
// endpoints read from Task 2's aggregate query; notes are a small side
// table keyed by customer id (see task-5-brief.md).
export const customerFollowUp = {
    namespaced: true,
    state: {
        lists: [],
        page: {},
        pagination: [],
        summary: {},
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
        summary: function (state) {
            return state.summary;
        },
    },
    actions: {
        lists: function (context, payload) {
            return new Promise((resolve, reject) => {
                let url = "admin/customer-follow-up";
                if (payload) {
                    url = url + appService.requestHandler(payload);
                }
                axios
                    .get(url)
                    .then((res) => {
                        if (
                            typeof payload.vuex === "undefined" ||
                            payload.vuex === true
                        ) {
                            context.commit("lists", res.data.data);
                            context.commit("page", res.data.meta);
                            context.commit("pagination", res.data);
                        }

                        resolve(res);
                    })
                    .catch((err) => {
                        reject(err);
                    });
            });
        },
        summary: function (context) {
            return new Promise((resolve, reject) => {
                axios
                    .get("admin/customer-follow-up/summary")
                    .then((res) => {
                        context.commit("summary", res.data.data);
                        resolve(res);
                    })
                    .catch((err) => {
                        reject(err);
                    });
            });
        },
        notes: function (context, id) {
            return new Promise((resolve, reject) => {
                axios
                    .get(`admin/customer-follow-up/notes/${id}`)
                    .then((res) => {
                        resolve(res);
                    })
                    .catch((err) => {
                        reject(err);
                    });
            });
        },
        saveNote: function (context, payload) {
            return new Promise((resolve, reject) => {
                axios
                    .post(`admin/customer-follow-up/notes/${payload.id}`, payload.form)
                    .then((res) => {
                        resolve(res);
                    })
                    .catch((err) => {
                        reject(err);
                    });
            });
        },
        export: function (context, payload) {
            return new Promise((resolve, reject) => {
                let url = "admin/customer-follow-up/export";
                if (payload) {
                    url = url + appService.requestHandler(payload);
                }
                axios
                    .get(url, { responseType: "blob" })
                    .then((res) => {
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
        summary: function (state, payload) {
            state.summary = payload;
        },
    },
};
