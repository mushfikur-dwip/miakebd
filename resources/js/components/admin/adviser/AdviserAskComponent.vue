<template>
    <div class="db-card mb-4">
        <div class="db-card-header">
            <div class="flex flex-wrap items-center justify-between gap-3 w-full">
                <h3 class="db-card-title">{{ $t("adviser_admin.ai_ask_title") }}</h3>
                <button v-if="messages.length" type="button" class="db-btn py-1.5 bg-gray-100" :disabled="thinking" @click="reset">
                    <i class="fa-solid fa-rotate-left"></i>
                    <span>{{ $t("adviser_admin.ai_ask_new") }}</span>
                </button>
            </div>
        </div>
        <div class="db-card-body">
            <p class="text-sm text-paragraph mb-4">{{ $t("adviser_admin.ai_ask_intro") }}</p>
            <p v-if="!ready" class="text-sm font-medium text-amber-600">{{ $t("adviser_admin.ai_ask_need") }}</p>

            <template v-else>
                <ul v-if="messages.length || thinking" class="space-y-3 mb-4" aria-live="polite">
                    <li v-for="(message, index) in messages" :key="index" class="flex"
                        :class="message.role === 'user' ? 'justify-end' : 'justify-start'">
                        <div class="max-w-[85%] rounded-xl px-4 py-3 text-sm" :class="message.role === 'user' ? 'bg-primary/10' : 'bg-gray-100'">
                            <template v-if="message.failed">
                                <p class="font-medium text-red-600">{{ failText(message) }}</p>
                                <!-- The AI company's own words, so the owner can act on them. -->
                                <p v-if="message.error" class="mt-1 text-xs text-gray-500 break-words">{{ message.error }}</p>
                            </template>
                            <p v-else class="whitespace-pre-line break-words">{{ message.text }}</p>

                            <ul v-if="message.products && message.products.length" class="mt-2 space-y-1">
                                <li v-for="product in message.products" :key="product.id" class="text-xs text-gray-600 break-words">
                                    <i class="fa-solid fa-bag-shopping mr-1"></i>{{ product.name }}
                                    <span v-if="price(product)">- {{ price(product) }}</span>
                                </li>
                            </ul>

                            <div v-if="message.role === 'assistant'" class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1">
                                <span v-if="message.total && message.total.requests" class="text-xs text-gray-500">{{ costLine(message.total) }}</span>
                                <button type="button" class="text-xs font-semibold text-primary underline" @click="teach(index)">
                                    <i class="fa-solid fa-graduation-cap mr-1"></i>{{ $t("adviser_admin.ai_teach") }}
                                </button>
                            </div>
                        </div>
                    </li>
                    <li v-if="thinking" class="text-sm text-gray-500" role="status">{{ $t("adviser_admin.ai_ask_thinking") }}</li>
                </ul>

                <form class="flex flex-wrap gap-2" @submit.prevent="send">
                    <input v-model="text" type="text" maxlength="500" class="db-field-control flex-1 min-w-[220px]"
                        :disabled="thinking" :aria-label="$t('adviser_admin.ai_ask_placeholder')"
                        :placeholder="$t('adviser_admin.ai_ask_placeholder')" />
                    <button type="submit" class="db-btn py-2 text-white bg-primary" :disabled="thinking || text.trim().length < 2">
                        <i class="fa-solid fa-paper-plane"></i>
                        <span>{{ $t("adviser_admin.ai_ask_send") }}</span>
                    </button>
                </form>
            </template>
        </div>
    </div>
</template>

<script>
import api, { askHer, money, teachFrom, failLabel } from "../../../services/adviser/adviserAiAdmin.js";

// "Ask her" (2026-12-06): the owner's try-box. A question typed here goes
// to the AI exactly as a customer's would, with the same instructions,
// notes and lessons, so the owner sees what customers will get before the
// switch is on. Each answer shows what it cost, and "Teach her" turns it
// into a lesson.
//
// These chats are marked as tests on the server: they do not count
// against the daily limit and stay out of the customers' figures.
export default {
    name: "AdviserAskComponent",
    props: {
        // A key is saved and a model is chosen.
        ready: { type: Boolean, default: false },
    },
    emits: ["teach", "asked"],
    data() {
        return {
            messages: [],
            conversation: null,
            text: "",
            thinking: false,
        };
    },
    methods: {
        send: function () {
            const text = this.text.trim();

            if (this.thinking || text.length < 2) {
                return;
            }

            this.messages.push({ role: "user", text: text });
            this.text = "";
            this.thinking = true;

            askHer(api, text, this.conversation, this.$i18n && this.$i18n.locale === "bn" ? "bn" : "en").then((chat) => {
                if (chat.state === "ok") {
                    this.conversation = chat.conversation;
                    this.messages.push({ role: "assistant", text: chat.reply, products: chat.products || [], total: chat.total || null });
                    return;
                }

                // A question she could not answer ends its chat on the
                // server; the next question starts a new one.
                if (chat.state === "fallback") {
                    this.conversation = null;
                }

                this.messages.push({
                    role: "assistant", failed: true, text: "", state: chat.state,
                    kind: chat.kind || null, error: chat.error || null, total: chat.total || null,
                });
            }).finally(() => {
                this.thinking = false;
                // The page shows what the owner's own tests have cost.
                this.$emit("asked");
            });
        },
        reset: function () {
            this.messages = [];
            this.conversation = null;
        },
        failText: function (message) {
            if (message.state === "busy") {
                return this.$t("adviser_admin.ai_ask_busy");
            }
            if (message.state === "error") {
                return this.$t("adviser_admin.ai_ask_failed");
            }

            return this.$t("adviser_admin." + failLabel(message.kind));
        },
        costLine: function (total) {
            return this.$t("adviser_admin.ai_ask_cost", {
                requests: Number(total.requests) || 0,
                cost: money(total.cost_micro),
                seconds: ((Number(total.ms) || 0) / 1000).toFixed(1),
            });
        },
        price: function (product) {
            return product.is_offer ? product.discounted_price : product.currency_price;
        },
        // The question and what she said become a new lesson to correct.
        teach: function (index) {
            this.$emit("teach", teachFrom(this.messages, index));
        },
    },
};
</script>
