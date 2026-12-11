import axios from "axios";
import pixelService from "../../services/pixelService";

export const auth = {
    state: {
        authStatus: false,
        // The token itself is in an HttpOnly cookie now; this stays null
        // after a sign-in and is only ever set on sessions from before that.
        authToken: null,
        // Bumped on every sign-in and sign-out - see services/sessionGuard.js.
        authEpoch: 0,
        authInfo: {},
        authMenu: [],
        resetInfo: {
            email: null,
        },
        authPermission: {},
        authDefaultPermission: {},
        phone: {},
        email: {},
        // The one-time proof verify-phone/verify-email hands this browser.
        // Register, login-verify and reset-password refuse without it, so a
        // code verified here cannot be used from another session.
        otpProof: null,
        authDefaultMenu: {},
    },
    getters: {
        authStatus: function (state) {
            return state.authStatus;
        },
        authToken: function (state) {
            return state.authToken;
        },
        authEpoch: function (state) {
            return state.authEpoch || 0;
        },
        authInfo: function (state) {
            return state.authInfo;
        },
        authMenu: function (state) {
            return state.authMenu;
        },
        authPermission: function (state) {
            return state.authPermission;
        },
        authDefaultPermission: function (state) {
            return state.authDefaultPermission;
        },
        resetInfo: function (state) {
            return state.resetInfo;
        },
        phone: function (state) {
            return state.phone;
        },
        email: function (state) {
            return state.email;
        },
        authDefaultMenu: function (state) {
            return state.authDefaultMenu;
        },
        otpProof: function (state) {
            return state.otpProof;
        },
    },
    actions: {
        profile: function (context, payload) {
            return new Promise((resolve, reject) => {
                axios
                    .get("/profile", payload)
                    .then((res) => {
                        context.commit("authInfo", res.data.data);
                        resolve(res);
                    })
                    .catch((err) => {
                        reject(err);
                    });
            });
        },
        login: function (context, payload) {
            return new Promise((resolve, reject) => {
                axios
                    .post("auth/login", payload)
                    .then((res) => {
                        // A staff sign-in from a new device answers 202 with
                        // a challenge instead of a session: nothing is signed
                        // in until loginOtp succeeds.
                        if (!res.data.mfa_required) {
                            context.commit("authLogin", res.data);
                            // Earlier anonymous checkout events can carry this
                            // customer now (App\Support\AnonymousEventHold).
                            pixelService.identify();
                        }
                        resolve(res);
                    })
                    .catch((err) => {
                        reject(err);
                    });
            });
        },
        loginOtp: function (context, payload) {
            return new Promise((resolve, reject) => {
                axios
                    .post("auth/login/otp", payload)
                    .then((res) => {
                        context.commit("authLogin", res.data);
                        pixelService.identify();
                        resolve(res);
                    })
                    .catch((err) => {
                        reject(err);
                    });
            });
        },
        loginOtpResend: function (context, payload) {
            return axios.post("auth/login/otp/resend", payload);
        },
        authcheck: function (context, payload) {
            return new Promise((resolve, reject) => {
                axios
                    .post("auth/authcheck", payload)
                    .then((res) => {
                        if (res.data.status === false) {
                            context.commit("authLogout");
                        }
                        resolve(res);
                    })
                    .catch((err) => {
                        reject(err);
                    });
            });
        },
        logout: function (context) {
            return new Promise((resolve, reject) => {
                axios
                    .post("auth/logout")
                    .then((res) => {
                        context.commit("authLogout");
                        resolve(res);
                    })
                    .catch((err) => {
                        reject(err);
                    });
            });
        },
        forgotPassword: function (context, payload) {
            return new Promise((resolve, reject) => {
                axios
                    .post("auth/forgot-password", payload)
                    .then((res) => {
                        context.commit("email", payload);
                        context.commit("phone", payload);
                        resolve(res);
                    })
                    .catch((err) => {
                        reject(err);
                    });
            });
        },
        forgotPasswordVerifyPhone: function (context, payload) {
            return new Promise((resolve, reject) => {
                let url = "auth/forgot-password/verify-phone";
                axios
                    .post(url, payload)
                    .then((res) => {
                        context.commit("otpProof", res.data.proof || null);
                        resolve(res);
                    })
                    .catch((err) => {
                        reject(err);
                    });
            });
        },
        forgotPasswordVerifyEmail: function (context, payload) {
            return new Promise((resolve, reject) => {
                let url = "auth/forgot-password/verify-email";
                axios
                    .post(url, payload)
                    .then((res) => {
                        context.commit("otpProof", res.data.proof || null);
                        resolve(res);
                    })
                    .catch((err) => {
                        reject(err);
                    });
            });
        },
        otpPhone: function (context, payload) {
            return new Promise((resolve, reject) => {
                let url = "auth/forgot-password/otp-phone";
                axios
                    .post(url, payload)
                    .then((res) => {
                        context.commit("phone", payload);
                        resolve(res);
                    })
                    .catch((err) => {
                        reject(err);
                    });
            });
        },
        otpEmail: function (context, payload) {
            return new Promise((resolve, reject) => {
                let url = "auth/forgot-password/otp-email";
                axios
                    .post(url, payload)
                    .then((res) => {
                        context.commit("email", payload);
                        resolve(res);
                    })
                    .catch((err) => {
                        reject(err);
                    });
            });
        },
        resetPassword: function (context, payload) {
            return new Promise((resolve, reject) => {
                axios
                    .post("auth/forgot-password/reset-password", payload)
                    .then((res) => {
                        context.commit("authLogin", res.data);
                        resolve(res);
                    })
                    .catch((err) => {
                        reject(err);
                    });
            });
        },
        updateAuthInfo: function (context, payload) {
            return new Promise((resolve, reject) => {
                if (context.state.authInfo.id === payload.id) {
                    context.commit("authInfo", payload);
                    resolve(payload);
                } else {
                    reject("user data not match");
                }
            });
        },
        verifyPhone: function (context, payload) {
            return new Promise((resolve, reject) => {
                let url = "auth/signup/verify-phone";
                axios
                    .post(url, payload)
                    .then((res) => {
                        context.commit("otpProof", res.data.proof || null);
                        resolve(res);
                    })
                    .catch((err) => {
                        reject(err);
                    });
            });
        },
        verifyEmail: function (context, payload) {
            return new Promise((resolve, reject) => {
                let url = "auth/signup/verify-email";
                axios
                    .post(url, payload)
                    .then((res) => {
                        context.commit("otpProof", res.data.proof || null);
                        resolve(res);
                    })
                    .catch((err) => {
                        reject(err);
                    });
            });
        },
        signupLoginVerify: function (context, payload) {
            return new Promise((resolve, reject) => {
                axios
                    .post("auth/signup/login-verify", payload)
                    .then((res) => {
                        context.commit("authLogin", res.data);
                        pixelService.identify();
                        resolve(res);
                    })
                    .catch((err) => {
                        reject(err);
                    });
            });
        },
        loginDataReset: function (context) {
            context.commit("authLogout");
        },
        reset: function (context) {
            context.commit("reset");
        },
    },
    mutations: {
        authLogin: function (state, payload) {
            state.authStatus = true;
            // null when the server put the token in the cookie instead.
            state.authToken = payload.token || null;
            state.authEpoch = (state.authEpoch || 0) + 1;
            state.authInfo = payload.user;
            state.authMenu = payload.menu;
            state.authPermission = payload.permission;
            state.authDefaultPermission = payload.defaultPermission;
            state.authDefaultMenu = payload.defaultMenu;
        },
        // The sidebar and page permissions as the server has them now
        // (services/accessRefresh.js). Only these four: the session itself -
        // token, epoch, user - is sign-in's business.
        authAccess: function (state, payload) {
            state.authMenu = payload.menu;
            state.authPermission = payload.permission;
            state.authDefaultPermission = payload.defaultPermission;
            state.authDefaultMenu = payload.defaultMenu;
        },
        // The token this page still held has been moved into the cookie.
        authTokenMoved: function (state) {
            state.authToken = null;
        },
        authLogout: function (state) {
            state.authStatus = false;
            state.authToken = null;
            state.authEpoch = (state.authEpoch || 0) + 1;
            state.authInfo = {};
            state.authMenu = [];
            state.authPermission = {};
            state.authDefaultPermission = {};
            state.authDefaultMenu = {};
        },
        forgotPassword: function (state, payload) {
            state.resetInfo = {
                email: payload.email,
            };
        },
        resetPassword: function (state) {
            state.resetInfo = {
                email: null,
            };
        },
        authInfo: function (state, payload) {
            state.authInfo = payload;
        },
        phone: function (state, payload) {
            state.phone.otp = payload;
        },
        email: function (state, payload) {
            state.email.otp = payload;
        },
        otpProof: function (state, payload) {
            state.otpProof = payload;
        },
        reset: function (state) {
            state.phone = {};
            state.email = {};
            state.otpProof = null;
        },
    },
};
