<template>
    <!-- The mascot's chat panel: a bottom sheet on a phone, a card at the
         bottom corner on a desktop. Above the phone bar and the cart drawer,
         under the cookie pop-up. The layer itself lets taps through, so on a
         desktop the shop stays usable beside her. -->
    <div v-show="open" class="adviser-layer fixed inset-0 z-40 pointer-events-none">
        <!-- Phone only: the dimmed page behind the sheet. A tap on it closes her. -->
        <div class="lg:hidden absolute inset-0 pointer-events-auto bg-black/40" @click="$emit('close')"></div>

        <section ref="panel" role="dialog" aria-modal="false" tabindex="-1"
            :aria-label="$t('adviser.dialog_label', { name: name })"
            class="adviser-panel pointer-events-auto absolute max-lg:inset-x-0 bottom-0 h-[85%] flex flex-col overflow-hidden rounded-t-2xl outline-none shadow-widget bg-white lg:ltr:right-6 lg:rtl:left-6 lg:bottom-6 lg:w-[380px] lg:h-[600px] lg:max-h-[calc(100vh-48px)] lg:rounded-2xl lg:border lg:border-line"
            :style="sheet">
            <header class="shrink-0 flex items-center gap-3 px-4 py-3 border-b border-line bg-cream">
                <AdviserPortraitComponent :mood="mood" @ended="onEnded" @refused="onRefused" />
                <div class="min-w-0 flex-1">
                    <p class="flex items-center gap-2">
                        <span class="text-base font-bold truncate text-heading">{{ name }}</span>
                        <span class="shrink-0 px-1.5 rounded-full text-[10px] font-bold leading-4 bg-heading text-white">{{ $t("adviser.ai_label") }}</span>
                    </p>
                    <p class="text-xs text-text">{{ $t("adviser.role") }}</p>
                </div>
                <button type="button" class="shrink-0 w-10 h-10 inline-flex items-center justify-center rounded-full text-heading"
                    :aria-label="$t('adviser.close')" @click="$emit('close')">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true">
                        <path d="M6 6l12 12M18 6L6 18" />
                    </svg>
                </button>
            </header>

            <div ref="messages" class="adviser-messages relative flex-1 min-h-0 overflow-y-auto px-4 py-3 space-y-3" aria-live="polite">
                <template v-for="message in messages" :key="message.id">
                    <!-- The shopper's side: what they tapped or typed. -->
                    <div v-if="message.from === 'me'" class="flex justify-end">
                        <p class="max-w-[80%] px-3 py-2 rounded-2xl text-sm break-words bg-primary text-white">
                            <span class="sr-only">{{ $t("adviser.you") }}: </span>
                            <template v-for="(line, index) in message.lines" :key="index">{{ lineText(line) }}</template>
                        </p>
                    </div>

                    <!-- Her side. -->
                    <div v-else class="flex justify-start">
                        <div class="w-full max-w-[94%] min-w-0 space-y-2">
                            <p v-if="message.kind === 'greeting'" class="w-fit max-w-full px-3 py-2 rounded-2xl text-sm leading-relaxed bg-cream text-heading">{{ greeting }}</p>

                            <template v-else-if="message.kind === 'text'">
                                <p v-for="(line, index) in message.lines" :key="index"
                                    class="w-fit max-w-full px-3 py-2 rounded-2xl text-sm leading-relaxed whitespace-pre-line break-words bg-cream text-heading">{{ lineText(line) }}</p>
                            </template>

                            <!-- A routine: one pick per step, the rest folded away. -->
                            <template v-else-if="message.kind === 'routine'">
                                <p class="w-fit max-w-full px-3 py-2 rounded-2xl text-sm leading-relaxed bg-cream text-heading">{{ $t("adviser.routine_ready") }}</p>

                                <div v-for="(step, index) in message.reply.steps" :key="step.step" class="space-y-1.5">
                                    <p class="flex items-baseline justify-between gap-2">
                                        <span class="text-xs font-bold text-heading">{{ index + 1 }}. {{ $t("adviser.step_" + step.step) }}</span>
                                        <router-link v-if="step.more_url" :to="step.more_url"
                                            class="shrink-0 text-xs font-semibold underline text-primary-dark" @click="onLeave">
                                            {{ $t("adviser.see_more") }}
                                        </router-link>
                                    </p>

                                    <template v-if="step.products && step.products.length">
                                        <AdviserProductCardComponent :product="step.products[0]"
                                            @added="onAdded" @bought="onBought" @opened="onOpened" />
                                        <p v-if="!step.fits" class="text-xs text-text">{{ $t("adviser.over_budget_step") }}</p>

                                        <template v-if="step.products.length > 1">
                                            <template v-if="unfolded[message.id + ':' + step.step]">
                                                <AdviserProductCardComponent v-for="other in step.products.slice(1)" :key="other.id" :product="other"
                                                    @added="onAdded" @bought="onBought" @opened="onOpened" />
                                            </template>
                                            <button type="button" class="text-xs font-semibold underline text-primary-dark"
                                                :aria-expanded="unfolded[message.id + ':' + step.step] ? 'true' : 'false'"
                                                @click="unfold(message, step)">
                                                {{ unfolded[message.id + ':' + step.step]
                                                    ? $t("adviser.fewer_picks")
                                                    : $t("adviser.more_picks", { count: step.products.length - 1 }) }}
                                            </button>
                                        </template>
                                    </template>
                                    <p v-else class="text-xs text-text">{{ $t("adviser.empty_step") }}</p>
                                </div>

                                <div class="pt-1 space-y-1.5">
                                    <p class="text-sm font-bold text-heading">{{ $t("adviser.total", { amount: message.reply.total_currency }) }}</p>
                                    <p v-if="message.reply.budget && !message.reply.within_budget" class="text-xs text-text">{{ $t("adviser.over_budget_total") }}</p>
                                    <button type="button" class="w-full h-10 rounded-full text-sm font-semibold bg-primary text-white disabled:opacity-50"
                                        :disabled="addingAll || message.allAdded" @click="addAll(message)">
                                        {{ message.allAdded ? $t("adviser.added") : $t("adviser.add_all") }}
                                    </button>
                                </div>
                            </template>

                            <!-- "Find a product": up to six picks. -->
                            <template v-else-if="message.kind === 'find'">
                                <p class="w-fit max-w-full px-3 py-2 rounded-2xl text-sm leading-relaxed bg-cream text-heading">{{ $t("adviser.find_ready") }}</p>
                                <p v-if="!message.reply.fits" class="text-xs text-text">{{ $t("adviser.over_budget_find") }}</p>
                                <AdviserProductCardComponent v-for="item in message.reply.products" :key="item.id" :product="item"
                                    @added="onAdded" @bought="onBought" @opened="onOpened" />
                                <router-link v-if="message.reply.more_url" :to="message.reply.more_url"
                                    class="inline-block text-xs font-semibold underline text-primary-dark" @click="onLeave">
                                    {{ $t("adviser.see_more") }}
                                </router-link>
                            </template>

                            <!-- Typed text: the shop's own search. -->
                            <template v-else-if="message.kind === 'search'">
                                <p class="w-fit max-w-full px-3 py-2 rounded-2xl text-sm leading-relaxed break-words bg-cream text-heading">{{ $t("adviser.search_ready", { term: message.term }) }}</p>
                                <AdviserProductCardComponent v-for="item in message.products" :key="item.id" :product="item"
                                    @added="onAdded" @bought="onBought" @opened="onOpened" />
                            </template>

                            <!-- Her own answer, from the AI: plain text (never markup),
                                 cards of the shop's own products, and a person
                                 when she says the question is one for the team. -->
                            <template v-else-if="message.kind === 'ai'">
                                <p class="w-fit max-w-full px-3 py-2 rounded-2xl text-sm leading-relaxed whitespace-pre-line break-words bg-cream text-heading">{{ message.text }}</p>
                                <AdviserProductCardComponent v-for="item in message.products" :key="item.id" :product="item"
                                    @added="onAdded" @bought="onBought" @opened="onOpened" />
                                <template v-if="message.handover">
                                    <div class="grid grid-cols-2 gap-2">
                                        <a :href="whatsapp" target="_blank" rel="noopener noreferrer"
                                            class="flex items-center justify-center h-10 px-3 rounded-full text-sm font-semibold bg-primary text-white"
                                            @click="contacted">{{ $t("button.whatsapp") }}</a>
                                        <a :href="contact.call"
                                            class="flex items-center justify-center h-10 px-3 rounded-full text-sm font-semibold bg-primary-light text-primary-dark"
                                            @click="contacted">{{ $t("button.phone_call") }}</a>
                                    </div>
                                    <p class="text-xs text-text" dir="ltr">{{ contact.display }}</p>
                                </template>
                            </template>

                            <!-- Only signed-in customers may ask the AI here. -->
                            <template v-else-if="message.kind === 'signin'">
                                <p class="w-fit max-w-full px-3 py-2 rounded-2xl text-sm leading-relaxed bg-cream text-heading">
                                    {{ $t("adviser.ai_signin") }}
                                    <router-link :to="{ name: 'auth.login' }" class="font-semibold underline text-primary-dark" @click="onLeave">{{ $t("adviser.ai_signin_link") }}</router-link>
                                </p>
                            </template>

                            <!-- She cannot help, or a person was asked for. -->
                            <template v-else-if="message.kind === 'handover'">
                                <p class="w-fit max-w-full px-3 py-2 rounded-2xl text-sm leading-relaxed bg-cream text-heading">{{ $t(message.key) }}</p>
                                <div class="grid grid-cols-2 gap-2">
                                    <a :href="whatsapp" target="_blank" rel="noopener noreferrer"
                                        class="flex items-center justify-center h-10 px-3 rounded-full text-sm font-semibold bg-primary text-white"
                                        @click="contacted">{{ $t("button.whatsapp") }}</a>
                                    <a :href="contact.call"
                                        class="flex items-center justify-center h-10 px-3 rounded-full text-sm font-semibold bg-primary-light text-primary-dark"
                                        @click="contacted">{{ $t("button.phone_call") }}</a>
                                </div>
                                <p class="text-xs text-text" dir="ltr">{{ contact.display }}</p>
                            </template>

                            <!-- No connection. -->
                            <template v-else-if="message.kind === 'offline'">
                                <p class="w-fit max-w-full px-3 py-2 rounded-2xl text-sm leading-relaxed bg-cream text-heading">{{ $t("adviser.offline") }}</p>
                                <button type="button" class="h-9 px-4 rounded-full text-sm font-semibold bg-primary-light text-primary-dark disabled:opacity-50"
                                    :disabled="busy" @click="retry">{{ $t("adviser.retry") }}</button>
                            </template>
                        </div>
                    </div>
                </template>

                <!-- The AI is working on an answer. -->
                <p v-if="thinking" class="w-fit max-w-full px-3 py-2 rounded-2xl text-sm leading-relaxed bg-cream text-text">{{ $t("adviser.ai_thinking") }}</p>
            </div>

            <footer class="adviser-footer shrink-0 px-4 pt-2 border-t border-line bg-white">
                <div v-if="chips.length" class="adviser-chips flex flex-wrap gap-2 mb-2 max-h-[136px] overflow-y-auto">
                    <template v-for="chip in chips" :key="chip.id">
                        <router-link v-if="chip.to" :to="chip.to"
                            class="inline-flex items-center h-10 px-3.5 rounded-full border text-sm font-medium border-primary bg-white text-primary-dark"
                            @click="onLeave">{{ $t(chip.key) }}</router-link>
                        <!-- A quick question is the owner's own text and may run
                             to a few lines; every other chip is a short label. -->
                        <button v-else type="button"
                            class="inline-flex items-center max-w-full px-3.5 border text-sm font-medium bg-white"
                            :class="[chip.text ? 'min-h-[40px] py-2 rounded-2xl text-start break-words' : 'h-10 rounded-full',
                                chip.id === 'cancel' ? 'border-line text-text' : 'border-primary text-primary-dark']"
                            @click="choose(chip)">{{ chip.text || $t(chip.key) }}</button>
                    </template>
                </div>

                <form class="flex items-center gap-2" @submit.prevent="send">
                    <input v-model="typed" type="text" enterkeyhint="search" autocomplete="off" :maxlength="ai ? 300 : 80"
                        :placeholder="$t(ai ? 'adviser.ai_placeholder' : 'adviser.placeholder')"
                        :aria-label="$t(ai ? 'adviser.ai_placeholder' : 'adviser.placeholder')"
                        class="min-w-0 flex-1 h-11 px-4 rounded-full border text-base border-line bg-white text-heading"
                        @input="onKey" @focus="onFocus" />
                    <button type="submit" :disabled="busy" :aria-label="$t('adviser.send')"
                        class="shrink-0 w-11 h-11 inline-flex items-center justify-center rounded-full bg-primary text-white disabled:opacity-50">
                        <svg class="rtl:-scale-x-100" width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                            <path d="M3.4 20.6l17.8-7.7a1 1 0 000-1.8L3.4 3.4a1 1 0 00-1.4 1.2L4.5 11l8.5 1-8.5 1L2 19.4a1 1 0 001.4 1.2z" />
                        </svg>
                    </button>
                </form>

                <!-- The honesty line: a notice, not a tick box. With the AI on
                     it also says that what is typed goes to an AI service. -->
                <p v-if="notice" class="mt-1.5 text-[11px] leading-snug text-text">{{ $t(ai ? 'adviser.ai_honesty' : 'adviser.honesty') }}</p>
                <button type="button" class="mt-1 py-1 text-xs font-semibold underline text-primary-dark" @click="handOff">
                    {{ $t("adviser.talk_to_person") }}
                </button>
            </footer>
        </section>
    </div>
</template>

<script>
import adviserApi from "../../../services/adviser/adviserApi.js";
import { clipUrl } from "../../../services/adviser/adviserArt.js";
import { contactNumbers, whatsappLink } from "../../../services/adviser/adviserContact.js";
import { browserStorage, createMemory } from "../../../services/adviser/adviserMemory.js";
import { createMoods } from "../../../services/adviser/adviserMoods.js";
import {
    BUDGETS, FIND_TYPES, HAIR_CONCERNS, MAX_CONCERNS, SKIN_CONCERNS, SKIN_TYPES,
    addAllPlan, findQuery, routineQuery,
} from "../../../services/adviser/adviserQuiz.js";
import { sheetStyle } from "../../../services/adviser/adviserSheet.js";
import { aiMessage, quickAnswer, quickList, signinOnly, talk, usesAi } from "../../../services/adviser/adviserTalk.js";
import { adviserGreeting, adviserName } from "../../../services/adviser/adviserWords.js";
import { cardCartLine, lineInCart } from "../../../services/cardCartLine.js";
import pixelService from "../../../services/pixelService";
import AdviserPortraitComponent from "./AdviserPortraitComponent.vue";
import AdviserProductCardComponent from "./AdviserProductCardComponent.vue";

// Stage 1 of the mascot (2026-12-05): chips walk the shopper through a skin
// routine, a hair routine or one product; typed text runs the shop's own
// search; anything she cannot do ends at WhatsApp or a call.
//
// Stage 2 (2026-12-06), three stages, cheapest first (adviserTalk.js):
//   1. a quick question - tapped, or typed as it is written - is answered
//      from the owner's own list, with no AI;
//   2. with "AI answers" on, anything else typed goes to the AI;
//   3. whenever the AI did not answer, the shop's own search runs on the
//      same words, and a person is the last stage.
// With the AI off the panel is stage 1 plus the quick questions.
//
// A message is { id, at, from: "her" | "me", kind, ... }:
//   greeting                      her first line, from Admin -> AI Helper
//   text      lines               each line a language key or typed text
//   routine   reply               GET frontend/adviser/routine, as sent
//   find      reply               GET frontend/adviser/find, as sent
//   search    term, products      the shop search's cards
//   ai        text, products,     her own answer from the AI: plain text,
//             handover            the shop's cards, WhatsApp and Call
//   signin                        only signed-in customers may ask the AI
//   handover  key                 WhatsApp and Call
//   offline                       no connection; never saved
const PHONE_BELOW_PX = 1024;
const SEARCH_CARDS = 8;
const SHOWN_MESSAGES = 40;

export default {
    name: "AdviserPanelComponent",
    components: { AdviserPortraitComponent, AdviserProductCardComponent },
    props: {
        open: { type: Boolean, default: false },
    },
    emits: ["close"],
    data() {
        return {
            messages: [],
            // The quiz in progress, or null: { name, step, concerns, max,
            // picked, answers }.
            flow: null,
            typed: "",
            // adviserMoods' state, for her portrait.
            mood: { pose: "idle", loop: true, still: false, tick: false },
            // The honesty line shows from the first use of the text box.
            notice: false,
            // An answer is being fetched / "Add all" is running.
            busy: false,
            addingAll: false,
            // "2 more" opened, by message and step.
            unfolded: {},
            // The sheet's fit over a phone keyboard (adviserSheet.js).
            sheet: {},
            // The owner's quick questions: [{ id, question, answer }].
            faq: [],
            // The AI is working on an answer.
            thinking: false,
        };
    },
    computed: {
        setting: function () {
            return this.$store.getters["frontendSetting/lists"];
        },
        locale: function () {
            return this.$i18n?.locale;
        },
        name: function () {
            return adviserName(this.setting, this.locale);
        },
        greeting: function () {
            return adviserGreeting(this.setting, this.locale);
        },
        contact: function () {
            return contactNumbers(this.setting);
        },
        // One fixed line. It never says which page the shopper is on.
        whatsapp: function () {
            return whatsappLink(this.setting, this.$t("adviser.whatsapp_text"));
        },
        // The fashion department exists once its root category does: the
        // header menu's own test (FrontendNavBarComponent.hasFashion).
        hasFashion: function () {
            return (this.$store.getters["frontendProductCategory/trees"] || []).some((category) => category.slug === "fashion");
        },
        signedIn: function () {
            return Boolean(this.$store.getters.authStatus);
        },
        // What this visitor types goes to the AI.
        ai: function () {
            return usesAi(this.setting) && (!signinOnly(this.setting) || this.signedIn);
        },
        // The AI is on, but only for customers who are signed in.
        aiLocked: function () {
            return usesAi(this.setting) && !this.ai;
        },
        // What can be tapped right now.
        chips: function () {
            if (this.busy) {
                return [];
            }

            const flow = this.flow;
            const chip = (id, key) => ({ id: id, key: key });
            const cancel = chip("cancel", "adviser.chip_cancel");

            if (!flow) {
                const ways = ["skin", "hair", "find"].map((name) => chip(name, "adviser.chip_" + name));

                if (this.faq.length) {
                    ways.unshift(chip("faq", "adviser.chip_faq"));
                }

                if (this.hasFashion) {
                    ways.push({ id: "fashion", key: "adviser.chip_fashion", to: { name: "frontend.fashion" } });
                }

                return ways;
            }

            // The questions themselves, in the owner's words.
            if (flow.step === "faq") {
                return [...this.faq.map((entry) => ({ id: "faq:" + entry.id, text: entry.question })), cancel];
            }

            if (flow.step === "skin") {
                return [...SKIN_TYPES.map((skin) => chip(skin, "adviser.skin_" + skin)), cancel];
            }

            if (flow.step === "type") {
                return [...FIND_TYPES.map((entry) => chip(entry.type, "adviser.type_" + entry.type)), cancel];
            }

            if (flow.step === "budget") {
                return [...BUDGETS.map((budget) => chip(String(budget), "adviser.budget_" + budget)), cancel];
            }

            const list = Object.keys(flow.concerns === "hair" ? HAIR_CONCERNS : SKIN_CONCERNS)
                .filter((name) => !flow.picked.includes(name))
                .map((name) => chip(name, "adviser.concern_" + name));

            // Hair has its own "general care"; skin gets a way past.
            if (flow.concerns === "skin") {
                list.push(flow.picked.length ? chip("done", "adviser.chip_done") : chip("any", "adviser.chip_any"));
            }

            return [...list, cancel];
        },
    },
    created() {
        this.moods = createMoods({ reduced: this.reducedMotion() });
        // Before the first paint: her portrait is drawn once ahead of
        // opened(), and must not start on a clip for a visitor who gets
        // stills only.
        this.mood = this.moods.state();
        this.memory = createMemory(browserStorage());
        this.seq = 0;
        this.last = null;
        this.ticker = null;
        this.warmed = [];
        this.faqAsked = false;
    },
    mounted() {
        this.restore();

        if (this.open) {
            this.opened();
        }
    },
    beforeUnmount() {
        this.closed();
    },
    watch: {
        open: function (open) {
            if (open) {
                this.opened();
            } else {
                this.closed();
            }
        },
    },
    methods: {
        // Stills only for a visitor who asked for less motion, or whose
        // phone is saving data.
        reducedMotion: function () {
            try {
                return window.matchMedia("(prefers-reduced-motion: reduce)").matches === true
                    || navigator.connection?.saveData === true;
            } catch (_) {
                return false;
            }
        },
        narrow: function () {
            return window.innerWidth < PHONE_BELOW_PX;
        },

        // --- opening and closing ------------------------------------------
        opened: function () {
            this.closed();
            this.setMood(this.moods.send("open"));
            this.ticker = window.setInterval(() => this.setMood(this.moods.send("tick")), 250);
            document.addEventListener("keydown", this.onKeydown);

            if (window.visualViewport) {
                window.visualViewport.addEventListener("resize", this.fit);
                window.visualViewport.addEventListener("scroll", this.fit);
            }

            this.fit();
            this.warm("idle");
            this.loadFaq();
            this.$nextTick(() => {
                this.$refs.panel?.focus();
                this.scrollDown();
            });
        },
        closed: function () {
            if (this.ticker !== null) {
                window.clearInterval(this.ticker);
                this.ticker = null;
            }

            document.removeEventListener("keydown", this.onKeydown);

            if (window.visualViewport) {
                window.visualViewport.removeEventListener("resize", this.fit);
                window.visualViewport.removeEventListener("scroll", this.fit);
            }

            this.sheet = {};
        },
        onKeydown: function (event) {
            if (event && event.key === "Escape") {
                this.$emit("close");
            }
        },
        fit: function () {
            this.sheet = sheetStyle({
                innerWidth: window.innerWidth,
                innerHeight: window.innerHeight,
                viewport: window.visualViewport,
            });
        },
        // Leaving for a shop page: on a phone the sheet would cover it.
        onLeave: function () {
            if (this.narrow()) {
                this.$emit("close");
            }
        },

        // --- her portrait -------------------------------------------------
        // The ticker asks four times a second; the portrait is only told
        // when something changed.
        setMood: function (next) {
            const now = this.mood;

            if (next.pose !== now.pose || next.loop !== now.loop || next.still !== now.still || next.tick !== now.tick) {
                this.mood = next;
            }
        },
        onEnded: function (pose) {
            this.setMood(this.moods.send("ended", pose));
        },
        onRefused: function () {
            this.setMood(this.moods.send("stills"));
        },
        // Fetches a clip ahead of its moment, so it starts at once: the
        // standing clip with the panel, the writing clip with the first
        // focus. Every other clip is fetched the first time it is needed.
        warm: function (pose) {
            if (this.mood.still || this.warmed.includes(pose) || typeof window.fetch !== "function") {
                return;
            }

            this.warmed.push(pose);
            try {
                window.fetch(clipUrl("", pose)).catch(() => {});
            } catch (_) {
                // Decoration: never worth an error.
            }
        },

        // --- the chat -----------------------------------------------------
        restore: function () {
            const saved = this.memory.load();
            const start = saved.length ? saved : [{ from: "her", kind: "greeting", at: Date.now() }];

            this.messages = start.map((message) => ({ ...message, id: ++this.seq }));
            this.notice = this.memory.noticeSeen();
        },
        remember: function () {
            this.memory.save(this.messages
                .filter((message) => message.kind !== "offline")
                .map(({ id, ...message }) => message));
        },
        push: function (message) {
            this.messages.push({ ...message, id: ++this.seq, at: Date.now() });

            if (this.messages.length > SHOWN_MESSAGES) {
                this.messages.splice(0, this.messages.length - SHOWN_MESSAGES);
            }

            this.remember();
            this.scrollDown();
        },
        say: function (from, line) {
            this.push({ from: from, kind: "text", lines: [line] });
        },
        lineText: function (line) {
            return line.key ? this.$t(line.key, line.params || {}) : String(line.text ?? "");
        },
        // The newest message is brought to the top of what is visible, so a
        // long routine is read from its first line.
        scrollDown: function () {
            this.$nextTick(() => {
                const box = this.$refs.messages;
                const newest = box?.lastElementChild;

                if (newest) {
                    box.scrollTop = Math.max(0, newest.offsetTop - 8);
                }
            });
        },
        unfold: function (message, step) {
            const key = message.id + ":" + step.step;

            this.unfolded[key] = !this.unfolded[key];
        },

        // --- typing -------------------------------------------------------
        onKey: function () {
            this.setMood(this.moods.send("key"));
        },
        onFocus: function () {
            if (!this.notice) {
                this.notice = true;
                this.memory.markNotice();
            }

            this.warm("noting");
        },
        send: function () {
            const term = this.typed.trim();

            if (term.length < 2 || this.busy) {
                return;
            }

            this.typed = "";
            this.flow = null;
            this.say("me", { text: term });
            this.setMood(this.moods.send("sent"));

            // Stage one: a quick question, typed as it is written.
            const known = quickAnswer(this.faq, term);

            if (known) {
                this.quick(known);
                return;
            }

            // Stage two: the AI.
            if (this.ai) {
                this.ask(term);
                return;
            }

            if (this.aiLocked) {
                this.tellSignin();
            }

            this.search(term);
        },
        // The shop's own search: all there is with the AI off, and what
        // answers whenever the AI did not.
        search: function (term) {
            adviserApi.event("search_typed");

            return this.answer(() => adviserApi.search(term), (products) => {
                const cards = Array.isArray(products) ? products.slice(0, SEARCH_CARDS) : [];

                return cards.length
                    ? { kind: "search", term: term, products: cards, mood: "found" }
                    : { kind: "handover", key: "adviser.handover_nothing", mood: "handover" };
            });
        },

        // --- the AI -------------------------------------------------------
        // adviserTalk.talk() follows the question to its answer and never
        // throws; anything but an answer is the shop search's turn.
        ask: function (term) {
            this.busy = true;
            this.thinking = true;
            this.setMood(this.moods.send("waiting"));

            return talk(adviserApi, this.memory, term, this.locale === "bn" ? "bn" : "en").then((chat) => {
                this.thinking = false;

                if (chat.state === "ok") {
                    const { mood, ...message } = aiMessage(chat);

                    this.busy = false;
                    this.push({ from: "her", ...message });
                    this.setMood(this.moods.send("answer", mood));
                    return;
                }

                if (chat.state === "signin") {
                    this.tellSignin();
                }

                return this.search(term);
            });
        },
        // Said once in a chat, not before every search.
        tellSignin: function () {
            if (!this.messages.some((message) => message.kind === "signin")) {
                this.push({ from: "her", kind: "signin" });
            }
        },

        // --- the quick questions ------------------------------------------
        // Fetched the first time she is opened: a visitor who never opens
        // her costs no request. A list that cannot be fetched is no list.
        loadFaq: function () {
            if (this.faqAsked) {
                return;
            }

            this.faqAsked = true;
            try {
                Promise.resolve(adviserApi.faq()).then((list) => {
                    this.faq = quickList(list);
                }).catch(() => {});
            } catch (_) {
                // The panel works without them.
            }
        },
        // The owner's own answer, word for word. No AI and no search.
        quick: function (entry) {
            this.say("her", { text: entry.answer });
            this.setMood(this.moods.send("answer", "caring"));
            adviserApi.event("faq_answered");
        },

        // --- the quiz -----------------------------------------------------
        choose: function (chip) {
            if (!chip || this.busy) {
                return;
            }

            if (chip.id === "cancel") {
                this.flow = null;
                return;
            }

            this.say("me", chip.text ? { text: chip.text } : { key: chip.key });
            this.setMood(this.moods.send("sent"));

            const flow = this.flow;

            if (!flow) {
                if (chip.id === "faq") {
                    this.flow = { name: "faq", step: "faq" };
                    this.say("her", { key: "adviser.faq_pick" });
                    return;
                }

                this.start(chip.id);
                return;
            }

            if (flow.step === "faq") {
                const entry = this.faq.find((item) => "faq:" + item.id === chip.id);

                this.flow = null;

                if (entry) {
                    this.quick(entry);
                }

                return;
            }

            if (flow.step === "skin") {
                flow.answers.skin = chip.id;
                flow.step = "concerns";
                this.say("her", { key: "adviser.ask_concerns" });
            } else if (flow.step === "type") {
                const entry = FIND_TYPES.find((item) => item.type === chip.id);

                flow.answers.type = chip.id;

                if (entry && entry.concerns) {
                    flow.concerns = entry.concerns;
                    flow.step = "concerns";
                    this.say("her", { key: entry.concerns === "hair" ? "adviser.ask_hair" : "adviser.ask_concern_one" });
                } else {
                    this.toBudget();
                }
            } else if (flow.step === "concerns") {
                // "General care", "Nothing in particular" and "Done" carry
                // no concern of their own.
                const slug = (flow.concerns === "hair" ? HAIR_CONCERNS : SKIN_CONCERNS)[chip.id];

                if (slug) {
                    flow.picked.push(chip.id);
                    flow.answers.concerns.push(slug);
                }

                if (!slug || flow.picked.length >= flow.max) {
                    this.toBudget();
                } else {
                    this.say("her", { key: "adviser.ask_concern_more" });
                }
            } else if (flow.step === "budget") {
                flow.answers.budget = Number(chip.id) || 0;
                this.finish();
            }
        },
        start: function (name) {
            adviserApi.event("quiz_started");

            if (name === "skin") {
                this.flow = { name: "skin", step: "skin", concerns: "skin", max: MAX_CONCERNS, picked: [], answers: { kind: "skin", concerns: [] } };
                this.say("her", { key: "adviser.ask_skin" });
            } else if (name === "hair") {
                this.flow = { name: "hair", step: "concerns", concerns: "hair", max: 1, picked: [], answers: { kind: "hair", concerns: [] } };
                this.say("her", { key: "adviser.ask_hair" });
            } else {
                this.flow = { name: "find", step: "type", concerns: null, max: 1, picked: [], answers: { concerns: [] } };
                this.say("her", { key: "adviser.ask_type" });
            }
        },
        toBudget: function () {
            this.flow.step = "budget";
            this.say("her", { key: this.flow.name === "find" ? "adviser.ask_budget_one" : "adviser.ask_budget_routine" });
        },
        finish: function () {
            const flow = this.flow;
            const kind = flow.name === "find" ? "find" : "routine";
            const query = kind === "find" ? findQuery(flow.answers) : routineQuery(flow.answers);

            this.flow = null;
            this.answer(
                () => (kind === "find" ? adviserApi.find(query) : adviserApi.routine(query)),
                // Which ending she plays is the server's call (reply.mood):
                // "found" with products, "handover" with none.
                (reply) => (reply && reply.mood === "found"
                    ? { kind: kind, reply: reply, mood: "found" }
                    : { kind: "handover", key: "adviser.handover_nothing", mood: "handover" }),
                "quiz_finished"
            );
        },

        // --- asking the server --------------------------------------------
        // The result is shown the moment it arrives; her pose only follows.
        answer: function (request, toMessage, counter) {
            this.last = { request: request, toMessage: toMessage, counter: counter };
            this.busy = true;
            this.setMood(this.moods.send("waiting"));

            // The chips left the footer while she fetched. They are back
            // before her answer is put in the chat: the chat scrolls to a
            // new message, and chips returning after that would cover the
            // last lines of it (the WhatsApp and Call buttons).
            return request().then((reply) => {
                const { mood, ...message } = toMessage(reply);

                this.busy = false;
                this.push({ from: "her", ...message });
                this.setMood(this.moods.send("answer", mood));
                this.last = null;

                if (counter) {
                    adviserApi.event(counter);
                }
            }).catch(() => {
                this.busy = false;
                this.setMood(this.moods.send("offline"));
                this.push({ from: "her", kind: "offline" });
            });
        },
        retry: function () {
            if (this.busy || !this.last) {
                return;
            }

            this.messages = this.messages.filter((message) => message.kind !== "offline");
            this.answer(this.last.request, this.last.toMessage, this.last.counter);
        },

        // --- her cards ----------------------------------------------------
        onAdded: function () {
            this.setMood(this.moods.send("added"));
            adviserApi.event("add_to_cart");
        },
        onBought: function () {
            adviserApi.event("buy_now");
        },
        onOpened: function () {
            adviserApi.event("card_opened");
            this.onLeave();
        },
        // The first pick of every step, through the cart's own rules. What
        // the shopper already put in the cart from a card stays as it is: a
        // routine is one of each. One run at a time, and once the routine is
        // in the cart the button is done: a second tap must not double it.
        addAll: async function (message) {
            if (this.addingAll || message.allAdded) {
                return false;
            }

            this.addingAll = true;
            try {
                const plan = addAllPlan(message.reply.steps);
                let added = 0;
                let already = 0;

                for (const product of plan.add) {
                    const line = cardCartLine(product);

                    if (lineInCart(this.$store.getters["frontendCart/lists"], line)) {
                        already += 1;
                        continue;
                    }

                    try {
                        await this.$store.dispatch("frontendCart/lists", line);
                        added += 1;
                    } catch (_) {
                        // The cart refused this one (its limit, or it just sold out).
                        continue;
                    }

                    // A blocked tracker must never stop a purchase.
                    try {
                        pixelService.addToCart(product, 1);
                    } catch (_) {
                        // Nothing to do.
                    }
                }

                const lines = [added > 0
                    ? { key: "adviser.added_all", params: { count: added } }
                    : { key: already > 0 ? "adviser.already_in_cart" : "adviser.added_none" }];

                if (plan.open.length) {
                    lines.push({ key: "adviser.needs_options", params: { names: plan.open.map((product) => product.name).join(", ") } });
                }

                if (added > 0 || already > 0) {
                    message.allAdded = true;
                }

                if (added > 0) {
                    this.setMood(this.moods.send("added"));
                    adviserApi.event("add_to_cart");
                }

                this.push({ from: "her", kind: "text", lines: lines });
                return true;
            } finally {
                this.addingAll = false;
            }
        },

        // --- a person -----------------------------------------------------
        handOff: function () {
            this.flow = null;
            this.push({ from: "her", kind: "handover", key: "adviser.handover_asked" });
            this.setMood(this.moods.send("answer", "handover"));
        },
        // Counted when WhatsApp or Call is actually tapped.
        contacted: function () {
            adviserApi.event("hand_off");
        },
    },
};
</script>

<style scoped>
.adviser-panel {
    animation: adviser-rise 0.25s ease-out both;
}

.adviser-messages,
.adviser-chips {
    overscroll-behavior: contain;
}

.adviser-footer {
    padding-bottom: calc(10px + env(safe-area-inset-bottom));
}

@keyframes adviser-rise {
    from {
        opacity: 0;
        transform: translateY(24px);
    }
    to {
        opacity: 1;
        transform: translateY(0);
    }
}

@media (prefers-reduced-motion: reduce) {
    .adviser-panel {
        animation: none;
    }
}
</style>
