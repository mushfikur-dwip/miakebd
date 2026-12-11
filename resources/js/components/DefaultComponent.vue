<template>
    <div v-if="theme === 'loading'">
        <LoadingComponent :props="{isActive:true}" />
    </div>

    <!-- pb on mobile reserves the height of FrontendMobileNavBarComponent,
         which is `fixed bottom-0` and therefore out of flow. Nothing was
         compensating for it, so the last element on every page — the
         Previous/Next pagination, the footer's bottom row — was rendered
         underneath the bar and the floating cart button. lg:pb-0 because the
         bar is `lg:hidden`. -->
    <div v-if="theme === 'frontend'" class="storefront-shell pb-[84px] lg:pb-0">
        <a class="storefront-skip-link" href="#main">Skip to content</a>
        <!-- Offer Banner for Mobile -->
        <div v-if="setting.site_offer_banner_text" class="lg:hidden w-full bg-blush text-heading py-[0.25rem] px-4 text-center animate-slideDown">
            <p class="text-sm font-medium">{{ setting.site_offer_banner_text }}</p>
        </div>

        <FrontendNavbarComponent />
        <FrontendCartComponent />
        <!-- min-height: while a page's sections wait for their data the footer
             used to render near the top of the screen and was then shoved down
             by the content - a 0.34 layout shift on the desktop home page.
             Starting it below the fold keeps that movement off screen. Phones
             too, now that they show the footer: 0.14 of the home page's 0.18
             there was the footer moving. -->
        <main id="main" tabindex="-1" class="min-h-screen">
            <router-view></router-view>
        </main>
        <FrontendMobileSideBarComponent />
        <FrontendMobileNavBarComponent />
        <FrontendMobileCategoryComponent />
        <FrontendMobileAccountComponent />
        <FrontendCookiesComponent />
        <AdviserLauncherComponent />
        <FrontendFooterComponent />
    </div>

    <div v-if="theme === 'backend'">
        <main class="db-main" v-if="logged">
            <BackendNavbarComponent />
            <BackendMenuComponent />
            <router-view></router-view>
        </main>
        <div v-if="!logged">
            <router-view></router-view>
        </div>
    </div>
</template>

<script>
import { defineAsyncComponent } from "vue";

// Async: the admin chrome is rendered only when theme === 'backend', but a
// static import put it - and the admin-only stylesheets it pulls in - in the
// bundle every shopper downloads.
const BackendNavbarComponent = defineAsyncComponent(() => import("./layouts/backend/BackendNavbarComponent"));
const BackendMenuComponent = defineAsyncComponent(() => import("./layouts/backend/BackendMenuComponent"));
import FrontendNavbarComponent from "./layouts/frontend/FrontendNavBarComponent";
import FrontendFooterComponent from "./layouts/frontend/FrontendFooterComponent";
import FrontendCartComponent from "./layouts/frontend/FrontendCartComponent";
import FrontendMobileNavBarComponent from "./layouts/frontend/FrontendMobileNavBarComponent";
import FrontendMobileCategoryComponent from "./layouts/frontend/FrontendMobileCategoryComponent";
import FrontendMobileAccountComponent from "./layouts/frontend/FrontendMobileAccountComponent";
import FrontendMobileSideBarComponent from "./layouts/frontend/FrontendMobileSideBarComponent";
import FrontendCookiesComponent from "./layouts/frontend/FrontendCookiesComponent";
// The mascot's round button (Admin -> AI Helper). Her chat panel is a chunk
// of its own that the button fetches on its first tap.
import AdviserLauncherComponent from "./frontend/adviser/AdviserLauncherComponent.vue";
import DisplayModeEnum from "../enums/modules/displayModeEnum";
import env from "../config/env";
import LoadingComponent from "../components/frontend/components/LoadingComponent.vue";

export default {
    name: "DefaultComponent",
    components: {
        FrontendMobileSideBarComponent,
        FrontendMobileAccountComponent,
        FrontendMobileCategoryComponent,
        FrontendMobileNavBarComponent,
        FrontendCartComponent,
        FrontendNavbarComponent,
        FrontendFooterComponent,
        BackendNavbarComponent,
        BackendMenuComponent,
        FrontendCookiesComponent,
        AdviserLauncherComponent,
        LoadingComponent
    },
    data() {
        return {
            theme: this.initialTheme(),
        }
    },
    beforeMount() {
        this.displayModeDefine();
        this.$store.dispatch('frontendSetting/lists').then(res => {
            this.$store.dispatch("globalState/init", {
                language_id: res.data.data.site_default_language,
                search_restaurant: "",
                location: null,
                latitude: null,
                longitude: null
            });
        }).catch();

        if (env.DEMO === "true" || env.DEMO === true || env.DEMO === "1" || env.DEMO === 1) {
            this.$store.dispatch("authcheck").then(res => {
                if (res.data.status === false) {
                    this.$router.push({ name: "frontend.home" });
                };
            }).catch();
        }
    },
    computed: {
        logged: function () {
            return this.$store.getters.authStatus;
        },
        displayMode: function () {
            return this.$store.getters['globalState/lists'].display_mode;
        },
        setting: function () {
            return this.$store.getters['frontendSetting/lists'];
        },
    },
    methods: {
        /**
         * The storefront's header and footer are the same on every shop page,
         * so on a shop address they are drawn as soon as the app starts. The
         * theme used to wait for the router's first navigation, which on a
         * product, category or brand page waits for that page's own chunk to
         * download: a 4G phone saw a blank screen for that whole extra trip.
         * The page itself still appears where <router-view> is once its chunk
         * arrives; `main` is min-h-screen, so the footer stays below the fold.
         * Admin addresses (and anything not marked isFrontend) still wait.
         */
        initialTheme: function () {
            try {
                const { pathname, search, hash } = window.location;
                return this.$router.resolve(pathname + search + hash).meta.isFrontend === true ? "frontend" : "loading";
            } catch (e) {
                return "loading";
            }
        },
        displayModeDefine: function () {
            const attributes = {
                dir: "ltr",
            };
            // Right-to-left only when the language says so. This used to test
            // for LTR and fall through to RTL - and on a first visit nothing is
            // stored yet, so every new visitor (every ad click) saw the whole
            // shop mirrored for a second or two until the language request
            // answered, then watched it flip back.
            const dir = this.$store.getters['globalState/lists'].display_mode === DisplayModeEnum.RTL ? "rtl" : "ltr";
            Object.keys(attributes).forEach(attr => {
                document.documentElement.setAttribute(attr, dir);
            });
        }
    },

    watch: {
        $route(e) {
            if (e.meta.isFrontend === true) {
                this.theme = "frontend";
            } else {
                this.theme = "backend";
            }
        },
        // The shop's colours come from the Suglow logo; the admin panel keeps
        // its own (app.css, :root.admin-theme). On <html>, so teleported
        // dialogs and bars follow too. While an admin address is still
        // loading, the class the server sent stays as it is.
        theme: {
            immediate: true,
            handler(theme) {
                if (theme === "backend" || theme === "frontend") {
                    document.documentElement.classList.toggle("admin-theme", theme === "backend");
                }
            },
        },
        displayMode() {
            this.displayModeDefine();
        }
    },
}
</script>
