import { createApp, defineAsyncComponent } from 'vue';
import DefaultComponent from "./components/DefaultComponent";
import router from './router';
import store from './store';
import axios from 'axios';
import i18n from "./i18n.js";
import Toast from "vue-toastification";
import "vue-toastification/dist/index.css";
import VueSimpleAlert from "vue3-simple-alert";
import VueNextSelect from 'vue-next-select';
import 'vue-next-select/dist/index.css';
import ENV from './config/env.js';
// The shop's typeface and icon set. Public Sans and Font Awesome are admin-only
// and now load with the admin panel - see adminAssets.js.
import "../../public/themes/default/fonts/urbanist/urbanist.css";
import "../../public/themes/default/fonts/iconly/iconly.css";
import 'sweetalert2/dist/sweetalert2.min.css';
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
        // Vuex already restores persisted state safely. Reading it directly
        // also uses the current login and avoids parsing corrupt localStorage
        // on every request (which previously prevented every API call).
        const token = store.getters.authToken;
        config.headers['Authorization'] = token ? `Bearer ${token}` : '';
        const language = store.state.globalState?.lists?.language_code;
        if (language) {
            config.headers['x-localization'] = language;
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
        return Promise.reject(error);
    },
);

const app = createApp(DefaultComponent);
app.component('vue-select', VueNextSelect)
app.use(router)
app.use(store)
app.use(VueSimpleAlert)
// app.use(VueApexCharts) registered <apexchart> eagerly, which pulled the whole
// 704 kB chart library into the bundle every storefront visitor downloads.
// Only the three admin dashboard widgets use it, so it now loads on demand.
app.component('apexchart', defineAsyncComponent(() => import('vue3-apexcharts')))
app.use(Toast, toastOptions)
app.use(i18n)
app.use(head)
app.directive('reveal', reveal)
app.mount('#app');
