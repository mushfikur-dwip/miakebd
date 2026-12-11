<template>
    <div class="db-card mb-4">
        <div class="db-card-header border-none">
            <div class="flex flex-wrap items-center justify-between gap-3 w-full">
                <h3 class="db-card-title">{{ $t("adviser_admin.ai_log_title") }}</h3>
                <label class="flex items-center gap-2 text-sm cursor-pointer">
                    <input type="checkbox" class="h-4 w-4" :checked="unanswered" :disabled="loading" @change="filter($event.target.checked)" />
                    <span>{{ $t("adviser_admin.ai_log_unanswered") }}</span>
                </label>
            </div>
        </div>
        <p class="px-4 sm:px-5 text-xs text-gray-500">{{ $t("adviser_admin.ai_log_hint") }}</p>

        <p v-if="rows.length === 0" class="px-4 sm:px-5 py-4 text-sm text-gray-500" role="status">
            {{ loading ? "" : $t("adviser_admin.ai_log_none") }}
        </p>
        <div v-else class="db-table-responsive mt-3">
            <table class="db-table stripe">
                <thead class="db-table-head">
                    <tr class="db-table-head-tr">
                        <th class="db-table-head-th">{{ $t("adviser_admin.ai_log_when") }}</th>
                        <th class="db-table-head-th">{{ $t("adviser_admin.ai_log_question") }}</th>
                        <th class="db-table-head-th">{{ $t("adviser_admin.ai_log_messages") }}</th>
                        <th class="db-table-head-th">{{ $t("adviser_admin.ai_log_cost") }}</th>
                        <th class="db-table-head-th"></th>
                    </tr>
                </thead>
                <tbody class="db-table-body">
                    <template v-for="row in rows" :key="row.token">
                        <tr class="db-table-body-tr">
                            <td class="db-table-body-td whitespace-nowrap">{{ when(row.at) }}</td>
                            <td class="db-table-body-td">
                                <span class="break-words">{{ row.first_question }}</span>
                                <span v-if="row.test" class="db-table-badge ml-1 text-[10px] bg-gray-100 text-gray-600">{{ $t("adviser_admin.ai_log_test") }}</span>
                                <span v-if="row.flags" class="db-table-badge ml-1 text-[10px] bg-red-100 text-red-600">{{ $t("adviser_admin.ai_log_failed") }}</span>
                            </td>
                            <td class="db-table-body-td">{{ row.messages }}</td>
                            <td class="db-table-body-td whitespace-nowrap">{{ money(row.cost_micro) }}</td>
                            <td class="db-table-body-td">
                                <button type="button" class="db-btn py-1.5 bg-gray-100" :disabled="reading" @click="toggle(row)">
                                    <span>{{ open === row.token ? $t("button.close") : $t("adviser_admin.ai_log_open") }}</span>
                                </button>
                            </td>
                        </tr>
                        <!-- The chat as it was said. What a customer typed is shown as text, never as markup. -->
                        <tr v-if="open === row.token && chat">
                            <td class="db-table-body-td" colspan="5">
                                <ul class="space-y-3 py-2">
                                    <li v-for="(message, index) in chat.messages" :key="index" class="text-sm">
                                        <p class="text-xs font-semibold" :class="message.role === 'user' ? 'text-primary' : 'text-gray-500'">
                                            {{ message.role === "user" ? $t("adviser_admin.ai_log_customer") : $t("adviser_admin.ai_log_her") }}
                                        </p>
                                        <p class="whitespace-pre-line break-words">{{ message.text }}</p>
                                        <ul v-if="message.products.length" class="mt-1 space-y-1">
                                            <li v-for="product in message.products" :key="product.id" class="text-xs text-gray-600 break-words">
                                                <i class="fa-solid fa-bag-shopping mr-1"></i>{{ product.name || ("#" + product.id) }}
                                            </li>
                                        </ul>
                                        <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1">
                                            <span v-if="message.role === 'assistant'" class="text-xs text-gray-500">{{ money(message.cost_micro) }}</span>
                                            <button type="button" class="text-xs font-semibold text-primary underline" @click="teach(index)">
                                                <i class="fa-solid fa-graduation-cap mr-1"></i>{{ $t("adviser_admin.ai_teach") }}
                                            </button>
                                        </div>
                                    </li>
                                </ul>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>

        <div v-if="pages > 1" class="flex items-center justify-between gap-3 px-4 sm:px-5 py-4">
            <button type="button" class="db-btn py-1.5 bg-gray-100" :disabled="loading || page <= 1" @click="go(page - 1)">
                <span>{{ $t("adviser_admin.ai_log_prev") }}</span>
            </button>
            <span class="text-sm text-gray-500">{{ $t("adviser_admin.ai_log_page", { page: page, pages: pages }) }}</span>
            <button type="button" class="db-btn py-1.5 bg-gray-100" :disabled="loading || page >= pages" @click="go(page + 1)">
                <span>{{ $t("adviser_admin.ai_log_next") }}</span>
            </button>
        </div>
    </div>
</template>

<script>
import alertService from "../../../services/alertService";
import api, { money, teachFrom } from "../../../services/adviser/adviserAiAdmin.js";

// The chat log (2026-12-06): what customers asked the AI adviser and what
// she said, newest first, with the cost of each chat. "Only what she could
// not answer" is where to look for the next lesson: open the chat and
// press "Teach her" beside the question.
//
// A chat is known by a random token, never by a name or a phone number,
// and is deleted 60 days after it was last used.
export default {
    name: "AdviserChatLogComponent",
    emits: ["teach"],
    data() {
        return {
            rows: [],
            page: 1,
            pages: 1,
            unanswered: false,
            loading: false,
            reading: false,
            open: null,
            chat: null,
        };
    },
    mounted() {
        this.go(1);
    },
    methods: {
        money: money,
        go: function (page) {
            if (this.loading) {
                return;
            }

            this.loading = true;

            api.chats(page, this.unanswered).then((list) => {
                this.rows = (list && list.rows) || [];
                this.page = Number(list && list.page) || 1;
                this.pages = Number(list && list.pages) || 1;
                this.open = null;
                this.chat = null;
            }).catch((err) => {
                alertService.error(this.messageOf(err));
            }).finally(() => {
                this.loading = false;
            });
        },
        filter: function (unanswered) {
            this.unanswered = !!unanswered;
            this.go(1);
        },
        toggle: function (row) {
            if (this.open === row.token) {
                this.open = null;
                this.chat = null;
                return;
            }

            this.reading = true;

            api.chat(row.token).then((chat) => {
                this.chat = { ...chat, messages: (chat && chat.messages) || [] };
                this.open = row.token;
            }).catch((err) => {
                alertService.error(this.messageOf(err));
            }).finally(() => {
                this.reading = false;
            });
        },
        when: function (at) {
            const date = at ? new Date(at) : null;

            return date && !Number.isNaN(date.getTime())
                ? date.toLocaleString(undefined, { day: "numeric", month: "short", hour: "2-digit", minute: "2-digit" })
                : "";
        },
        messageOf: function (err) {
            return (err && err.response && err.response.data && err.response.data.message)
                || this.$t("message.something_went_wrong");
        },
        // The question and its answer become a new lesson to correct.
        teach: function (index) {
            this.$emit("teach", teachFrom(this.chat.messages, index));
        },
    },
};
</script>
