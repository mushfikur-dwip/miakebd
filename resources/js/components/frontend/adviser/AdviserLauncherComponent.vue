<template>
    <!-- The mascot's round button (Admin -> AI Helper switches her on). The
         box is a fixed size and nothing here moves the page: she is drawn
         over it, above the phone's bottom bar and under the drawers and the
         cookie pop-up. -->
    <div v-if="visible" v-show="!opened" class="adviser-launcher fixed z-20 ltr:right-4 rtl:left-4 lg:ltr:right-6 lg:rtl:left-6"
        :class="lifted ? 'adviser-launcher-lifted' : ''">
        <div v-if="teaser" class="adviser-teaser absolute bottom-1 ltr:right-[68px] rtl:left-[68px] lg:ltr:right-[76px] lg:rtl:left-[76px] flex items-start gap-1 w-max max-w-[220px] py-2 ltr:pl-3 ltr:pr-1 rtl:pr-3 rtl:pl-1 rounded-2xl shadow-widget bg-white"
            role="status">
            <button type="button" class="text-sm leading-snug ltr:text-left rtl:text-right text-heading" @click="open">
                {{ $t("adviser.teaser") }}
            </button>
            <button type="button" class="shrink-0 w-7 h-7 -mt-1 inline-flex items-center justify-center text-lg leading-none text-text"
                :aria-label="$t('adviser.teaser_close')" @click="dismissTeaser">
                <span aria-hidden="true">&times;</span>
            </button>
        </div>

        <button ref="button" type="button"
            class="adviser-launcher-button relative block w-14 h-14 lg:w-16 lg:h-16 rounded-full shadow-cart bg-blush"
            aria-haspopup="dialog" :aria-label="$t('adviser.open', { name: name })"
            @click="open" @touchstart.passive="prefetch" @mouseenter="prefetch" @focus="prefetch">
            <img :src="picture" alt="" width="64" height="64" decoding="async"
                class="block w-full h-full rounded-full object-cover border-2 border-white" />
            <span class="absolute -bottom-0.5 ltr:-right-0.5 rtl:-left-0.5 px-1.5 rounded-full text-[10px] font-bold leading-4 border border-white bg-heading text-white"
                aria-hidden="true">{{ $t("adviser.ai_label") }}</span>
        </button>
    </div>

    <AdviserPanelComponent v-if="wanted" :open="opened" @close="close" />
</template>

<script>
import { defineAsyncComponent } from "vue";
import alertService from "../../../services/alertService";
import whenVisitorIsHere from "../../../services/visitorHere.js";
import adviserApi from "../../../services/adviser/adviserApi.js";
import { launcherUrl } from "../../../services/adviser/adviserArt.js";
import { showLauncher } from "../../../services/adviser/adviserGate.js";
import { browserStorage, createMemory } from "../../../services/adviser/adviserMemory.js";
import { adviserName } from "../../../services/adviser/adviserWords.js";

// Her chat panel - with her clips, the quiz and the product cards - is a
// chunk of its own, fetched on the first touch. Nothing of it is in the
// bundle every shopper downloads.
const loadPanel = () => import("./AdviserPanelComponent.vue");
const AdviserPanelComponent = defineAsyncComponent(loadPanel);

// The teaser bubble: a moment after the button, and away again by itself.
const TEASER_AFTER_MS = 1500;
const TEASER_FOR_MS = 12000;

export default {
    name: "AdviserLauncherComponent",
    components: { AdviserPanelComponent },
    data() {
        return {
            // The page has loaded and the visitor has touched, scrolled or
            // waited ten seconds (services/visitorHere.js): nothing of hers
            // is drawn or fetched before that, so she costs the first paint
            // and PageSpeed's recording nothing.
            here: false,
            // The panel has been asked for at least once (it stays loaded,
            // with its chat) / is open right now.
            wanted: false,
            opened: false,
            opening: false,
            teaser: false,
        };
    },
    computed: {
        setting: function () {
            return this.$store.getters["frontendSetting/lists"];
        },
        allowed: function () {
            return showLauncher({
                setting: this.setting,
                route: this.$route,
                pathname: this.pathname(),
                // Before the router has matched, the shell this launcher is
                // mounted in is already the storefront's.
                isFrontend: this.matched ? this.$route.meta?.isFrontend === true : true,
            });
        },
        matched: function () {
            return Array.isArray(this.$route?.matched) && this.$route.matched.length > 0;
        },
        visible: function () {
            return this.here && this.allowed;
        },
        // On a phone the product page has its own buy bar above the bottom
        // menu; she sits above that too.
        lifted: function () {
            return this.$route?.name === "frontend.product.details";
        },
        name: function () {
            return adviserName(this.setting, this.$i18n?.locale);
        },
        picture: function () {
            return launcherUrl("");
        },
    },
    created() {
        this.memory = createMemory(browserStorage());
        this.stops = [];
        this.timers = [];
    },
    mounted() {
        const wait = () => {
            this.stops.push(whenVisitorIsHere(this.arrive));
        };

        if (document.readyState === "complete") {
            wait();
        } else {
            window.addEventListener("load", wait, { once: true });
            this.stops.push(() => window.removeEventListener("load", wait));
        }
    },
    beforeUnmount() {
        this.stops.forEach((stop) => stop());
        this.timers.forEach((timer) => window.clearTimeout(timer));
    },
    methods: {
        pathname: function () {
            try {
                return window.location.pathname;
            } catch (_) {
                return "";
            }
        },
        arrive: function () {
            this.here = true;

            if (!this.memory.teaserDue()) {
                return;
            }

            this.timers.push(window.setTimeout(() => {
                if (!this.visible || this.opened) {
                    return;
                }

                this.teaser = true;
                this.memory.teaserShown();
                this.timers.push(window.setTimeout(this.dismissTeaser, TEASER_FOR_MS));
            }, TEASER_AFTER_MS));
        },
        dismissTeaser: function () {
            this.teaser = false;
        },
        // A touch or a hover is a second's head start on the tap.
        prefetch: function () {
            loadPanel().catch(() => {});
        },
        open: function () {
            if (this.opened || this.opening) {
                return Promise.resolve(false);
            }

            this.opening = true;
            this.teaser = false;

            return loadPanel().then(() => {
                this.wanted = true;
                this.opened = true;
                adviserApi.event("panel_opened");
                return true;
            }).catch(() => {
                // No connection for the panel's chunk: the button stays.
                alertService.error(this.$t("message.something_went_wrong"));
                return false;
            }).finally(() => {
                this.opening = false;
            });
        },
        close: function () {
            this.opened = false;
            this.$nextTick(() => {
                this.$refs.button?.focus();
            });
        },
    },
    watch: {
        // Buy Now from one of her cards walks into checkout, where she does
        // not belong: the open panel goes with the button.
        allowed: function (allowed) {
            if (!allowed) {
                this.opened = false;
                this.teaser = false;
            }
        },
    },
};
</script>

<style scoped>
.adviser-launcher {
    bottom: calc(84px + env(safe-area-inset-bottom));
}

.adviser-launcher-lifted {
    bottom: calc(146px + env(safe-area-inset-bottom));
}

@media (min-width: 1024px) {
    .adviser-launcher,
    .adviser-launcher-lifted {
        bottom: 24px;
    }
}

.adviser-launcher-button {
    animation: adviser-pop 0.35s ease-out both;
    transition: transform 0.2s ease-out;
}

.adviser-launcher-button:hover,
.adviser-launcher-button:focus-visible {
    transform: scale(1.06);
}

.adviser-teaser {
    animation: adviser-pop 0.3s ease-out both;
}

@keyframes adviser-pop {
    from {
        opacity: 0;
        transform: scale(0.8);
    }
    to {
        opacity: 1;
        transform: scale(1);
    }
}

@media (prefers-reduced-motion: reduce) {
    .adviser-launcher-button,
    .adviser-teaser {
        animation: none;
        transition: none;
    }

    .adviser-launcher-button:hover,
    .adviser-launcher-button:focus-visible {
        transform: none;
    }
}
</style>
