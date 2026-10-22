import { createApp, defineAsyncComponent } from 'vue';
import DefaultComponent from "./components/DefaultComponent";
import router from './router';
import store from './store';
import axios from 'axios';
import i18n from "./i18n.js";
import Toast from "vue-toastification";
import "vue-toastification/dist/index.css";
import ENV from './config/env.js';
import { takeBootResponse, bootAdapter } from './services/bootApi.js';
import { isDeadSession } from './services/sessionGuard.js';
// The shop's typeface and icon set. Public Sans and Font Awesome are admin-only
// and now load with the admin panel - see adminAssets.js.
import "../../public/themes/default/fonts/urbanist/urbanist.css";
import "../../public/themes/default/fonts/iconly/iconly.css";
// sweetalert2 (the confirmation dialogs) is loaded on first use - see
// confirmDialog in services/appService.js. Nothing used the globals that
// app.use(VueSimpleAlert) installed.
import { createHead } from '@vueuse/head';
import reveal from './directives/reveal.js';
const head = createHead();

const toastOptions = {
    timeout: 2000,
    closeOnClick: true,
    pauseOnFocusLoss: true,
    pauseOnHover: true,
    draggable: true,
    draggablePercent: 0.6,
    showCloseButtonOnHover: false,
    hideProgressBar: false,
    closeButton: "button",
    icon: true,
    rtl: false
};

const API_URL = ENV.API_URL;
const API_KEY = ENV.API_KEY;

axios.defaults.baseURL = API_URL + '/api';

axios.interceptors.request.use(
    config => {
        config.headers['x-api-key'] = API_KEY;
        // The sign-in token lives in an HttpOnly cookie the browser sends on
        // its own (App\Support\AuthCookie); this header asks the server to
        // keep it there and never put a token in a JSON answer. The cookie
        // alone signs nothing: the server also wants x-api-key above, which
        // no other site's page can send.
        config.headers['X-Token-Cookie'] = '1';
        // A token still held from before the cookie existed is sent as
        // before until the page has moved it into the cookie (below).
        const token = store.getters.authToken;
        if (token) {
            config.headers['Authorization'] = `Bearer ${token}`;
        }
        // Which sign-in this request belongs to - see services/sessionGuard.js.
        config.authEpoch = store.getters.authEpoch;
        const language = store.state.globalState?.lists?.language_code;
        if (language) {
            config.headers['x-localization'] = language;
        }
        // An answer the server already put in the page (the product, on a
        // product page) - see services/bootApi.js.
        const boot = takeBootResponse(config, { boot: window.__BOOT_API__, guest: !store.getters.authStatus, language });
        if (boot) {
            config.adapter = bootAdapter(boot);
        }
        return config;
    },
    error => Promise.reject(error),
);

// A request that never got an answer - dropped mobile data, a timeout - has no
// `response`, and 47 catch handlers across the storefront read
// `err.response.data` or `err.response.status` straight off it. Each of those
// threw inside its own catch, so the shopper saw nothing at all: the button
// just did not work. Giving such errors a response of status 0 with a readable
// message makes every one of those handlers show "check your internet".
axios.interceptors.response.use(
    response => response,
    error => {
        if (error && !error.response && !axios.isCancel(error)) {
            error.isNetworkError = true;
            error.response = {
                status: 0,
                data: { status: false, message: i18n.global.t('message.check_connection') },
                headers: {},
                config: error.config,
            };
        }
        // The server refused the token this browser holds: that session is
        // over (see services/sessionGuard.js). Forget it here, once, so every
        // screen falls back to its signed-out state - checkout to the guest
        // form - instead of each request failing with "Unauthenticated.".
        if (isDeadSession(error, {
            authStatus: store.getters.authStatus,
            authToken: store.getters.authToken,
            authEpoch: store.getters.authEpoch,
        })) {
            store.dispatch('loginDataReset');
        }
        return Promise.reject(error);
    },
);

// A session that began before this release still keeps its token in
// localStorage. Move it into the HttpOnly cookie once and forget it here, so
// nobody is signed out by the change and no script on the page can read it
// afterwards. A dead token is answered 401, which the interceptor above
// turns into a signed-out store.
if (store.getters.authToken) {
    axios.post('auth/cookie')
        .then(() => store.commit('authTokenMoved'))
        .catch(() => {});
}

const app = createApp(DefaultComponent);
// <vue-select> is on admin screens and one account page, none of them a first
// screen, so it and its stylesheet load when the first one renders instead of
// with the bundle every storefront visitor waits for.
app.component('vue-select', defineAsyncComponent(() =>
    Promise.all([import('vue-next-select'), import('vue-next-select/dist/index.css')])
        .then(([module]) => module.default)
))
app.use(router)
app.use(store)
// app.use(VueApexCharts) registered <apexchart> eagerly, which pulled the whole
// 704 kB chart library into the bundle every storefront visitor downloads.
// Only the three admin dashboard widgets use it, so it now loads on demand.
app.component('apexchart', defineAsyncComponent(() => import('vue3-apexcharts')))
app.use(Toast, toastOptions)
app.use(i18n)
app.use(head)
app.directive('reveal', reveal)
app.mount('#app');
