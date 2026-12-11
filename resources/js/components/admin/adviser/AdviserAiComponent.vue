<template>
    <div>
        <!-- Her AI: the key, the model, the daily limit, the switch. -->
        <div class="db-card mb-4">
            <div class="db-card-header">
                <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                    <h3 class="db-card-title">{{ $t("adviser_admin.ai_title") }}</h3>
                    <!-- Saves the moment it is flipped. It stays locked until
                         a key, a model and a daily limit are there, and the
                         line below says which one is missing. -->
                    <div class="flex items-center gap-2">
                        <span class="text-sm text-paragraph">{{ $t("adviser_admin.ai_switch_label") }}</span>
                        <div class="custom-switch">
                            <input id="adviser_ai_status" type="checkbox" :checked="on"
                                :disabled="!on && locked !== null"
                                :aria-label="$t('adviser_admin.ai_switch_label')"
                                @change="switchTo($event.target.checked)" />
                            <label for="adviser_ai_status">{{ on ? $t("label.on") : $t("label.off") }}</label>
                        </div>
                    </div>
                </div>
            </div>
            <div class="db-card-body">
                <p class="text-sm text-paragraph mb-1">{{ $t("adviser_admin.ai_intro") }}</p>
                <p class="text-sm font-medium mb-5" role="status" :class="status.tone">
                    {{ statusLine }}
                </p>

                <!-- 1. The key. It goes in and never comes out: the page is
                     only ever told that one is saved and how it ends. -->
                <div class="mb-6">
                    <p class="db-field-title">{{ $t("adviser_admin.ai_key_title") }}</p>
                    <template v-if="ai.has_key && !replacing">
                        <p class="text-sm mb-3">
                            <i class="fa-solid fa-circle-check text-green-600 mr-1"></i>
                            {{ $t("adviser_admin.ai_key_saved", { hint: ai.key_hint || "····" }) }}
                        </p>
                        <div class="flex flex-wrap gap-2">
                            <button type="button" class="db-btn py-2 text-white bg-primary" :disabled="working" @click="check">
                                <i class="fa-solid fa-plug-circle-check"></i>
                                <span>{{ checking ? $t("adviser_admin.ai_key_checking") : $t("adviser_admin.ai_key_check") }}</span>
                            </button>
                            <button type="button" class="db-btn py-2 bg-gray-100" :disabled="working" @click="replacing = true">
                                <span>{{ $t("adviser_admin.ai_key_replace") }}</span>
                            </button>
                            <button type="button" class="db-btn py-2 text-white bg-red-600" :disabled="working" @click="forgetKey">
                                <i class="fa-solid fa-trash-can"></i>
                                <span>{{ $t("adviser_admin.ai_key_remove") }}</span>
                            </button>
                        </div>
                    </template>
                    <template v-else>
                        <div class="flex flex-wrap gap-2">
                            <input v-model="key" id="adviser_ai_key" type="password" autocomplete="off" spellcheck="false"
                                autocapitalize="off" autocorrect="off" maxlength="320"
                                class="db-field-control flex-1 min-w-[240px]" :class="keyError ? 'invalid' : ''"
                                :aria-label="$t('adviser_admin.ai_key_title')"
                                :placeholder="$t('adviser_admin.ai_key_placeholder')"
                                @keydown.enter.prevent="saveKey" />
                            <button type="button" class="db-btn py-2 text-white bg-primary" :disabled="working || key.trim() === ''" @click="saveKey">
                                <i class="fa-solid fa-key"></i>
                                <span>{{ $t("adviser_admin.ai_key_save") }}</span>
                            </button>
                            <button v-if="ai.has_key" type="button" class="db-btn py-2 bg-gray-100" :disabled="working" @click="cancelReplace">
                                <span>{{ $t("button.cancel") }}</span>
                            </button>
                        </div>
                        <small class="db-field-alert" v-if="keyError">{{ keyError }}</small>
                    </template>
                    <p v-if="checked" class="mt-3 text-sm font-medium" role="status" :class="checked.ok ? 'text-green-600' : 'text-red-600'">
                        <template v-if="checked.ok">{{ $t("adviser_admin.ai_key_ok") }}</template>
                        <template v-else>
                            {{ failText(checked.kind) }}
                            <span v-if="checked.message" class="block mt-1 text-xs font-normal text-gray-500">{{ checked.message }}</span>
                        </template>
                    </p>
                    <p class="text-xs text-gray-500 mt-3">{{ $t("adviser_admin.ai_key_help") }}</p>
                </div>

                <form @submit.prevent="save" class="block w-full">
                    <div class="form-row">
                        <!-- 2. The model. -->
                        <div class="form-col-12 sm:form-col-6">
                            <label for="adviser_ai_model" class="db-field-title">{{ $t("adviser_admin.ai_model_title") }}</label>
                            <select v-model="form.ai_model" id="adviser_ai_model" class="db-field-control" :class="errors.ai_model ? 'invalid' : ''">
                                <option :value="null">{{ $t("adviser_admin.ai_model_choose") }}</option>
                                <option v-for="model in ai.models" :key="model.id" :value="model.id">
                                    {{ modelLine(model) }}
                                </option>
                            </select>
                            <small class="db-field-alert" v-if="errors.ai_model">{{ errors.ai_model[0] }}</small>
                            <p class="text-xs text-gray-500 mt-2">{{ $t("adviser_admin.ai_model_hint") }}</p>
                        </div>

                        <!-- 3. The daily limit, in US dollars: what the AI company bills in. -->
                        <div class="form-col-12 sm:form-col-6">
                            <label for="adviser_ai_budget" class="db-field-title">{{ $t("adviser_admin.ai_budget_title") }}</label>
                            <input v-model="form.ai_budget" id="adviser_ai_budget" type="number" min="0" max="1000" step="0.01" inputmode="decimal"
                                class="db-field-control" :class="errors.ai_budget ? 'invalid' : ''" />
                            <small class="db-field-alert" v-if="errors.ai_budget">{{ errors.ai_budget[0] }}</small>
                            <p class="text-xs text-gray-500 mt-2">{{ $t("adviser_admin.ai_budget_hint") }}</p>
                        </div>

                        <div class="form-col-12">
                            <div class="flex items-center gap-2">
                                <div class="custom-switch">
                                    <input id="adviser_ai_signin" type="checkbox" :checked="signinOnly"
                                        @change="form.ai_signin = $event.target.checked ? enable : disable" />
                                    <label for="adviser_ai_signin">{{ signinOnly ? $t("label.on") : $t("label.off") }}</label>
                                </div>
                                <span class="text-sm">{{ $t("adviser_admin.ai_signin_label") }}</span>
                            </div>
                            <p class="text-xs text-gray-500 mt-2">{{ $t("adviser_admin.ai_signin_hint") }}</p>
                        </div>

                        <div class="form-col-12">
                            <small class="db-field-alert mb-2" v-if="errors.ai_status">{{ errors.ai_status[0] }}</small>
                            <button type="submit" class="db-btn text-white bg-primary" :disabled="working">
                                <i class="lab lab-fill-save"></i>
                                <span>{{ $t("button.save") }}</span>
                            </button>
                            <p class="text-sm text-paragraph mt-4" role="status">{{ todayLine }}</p>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <!-- Improve her brain: the notes and the lessons. All of it is kept
             in the shop's own database, not in the AI. -->
        <div class="db-card mb-4">
            <div class="db-card-header">
                <h3 class="db-card-title">{{ $t("adviser_admin.ai_brain_title") }}</h3>
            </div>
            <div class="db-card-body">
                <p class="text-sm text-paragraph mb-5">{{ $t("adviser_admin.ai_brain_intro") }}</p>

                <label for="adviser_ai_notes" class="db-field-title">{{ $t("adviser_admin.ai_notes_label") }}</label>
                <textarea v-model="form.ai_notes" id="adviser_ai_notes" rows="6" maxlength="6000"
                    class="db-field-control" :class="errors.ai_notes ? 'invalid' : ''"></textarea>
                <small class="db-field-alert" v-if="errors.ai_notes">{{ errors.ai_notes[0] }}</small>
                <p class="text-xs text-gray-500 mt-2 mb-3">{{ $t("adviser_admin.ai_notes_hint") }}</p>
                <button type="button" class="db-btn py-2 text-white bg-primary mb-6" :disabled="working" @click="save">
                    <i class="lab lab-fill-save"></i>
                    <span>{{ $t("adviser_admin.ai_notes_save") }}</span>
                </button>

                <AdviserLessonsComponent ref="lessons" :lessons="lessons" :brain="brain" @changed="apply" />
            </div>
        </div>

        <AdviserAskComponent :ready="ai.has_key && !!ai.ai_model" @teach="teach" @asked="refresh" />

        <!-- What she was asked and what it cost. -->
        <div class="db-card mb-4">
            <div class="db-card-header border-none">
                <h3 class="db-card-title">{{ $t("adviser_admin.ai_figures_title") }}</h3>
            </div>
            <div class="db-table-responsive">
                <table class="db-table stripe">
                    <thead class="db-table-head">
                        <tr class="db-table-head-tr">
                            <th class="db-table-head-th">{{ $t("adviser_admin.col_event") }}</th>
                            <th class="db-table-head-th">{{ $t("adviser_admin.col_today") }}</th>
                            <th class="db-table-head-th">{{ $t("adviser_admin.col_7") }}</th>
                            <th class="db-table-head-th">{{ $t("adviser_admin.col_30") }}</th>
                        </tr>
                    </thead>
                    <tbody class="db-table-body">
                        <tr class="db-table-body-tr" v-for="row in figureRows" :key="row.name">
                            <td class="db-table-body-td">{{ $t("adviser_admin.ai_fig_" + row.name) }}</td>
                            <td class="db-table-body-td">{{ figure("today", row) }}</td>
                            <td class="db-table-body-td">{{ figure("last_7", row) }}</td>
                            <td class="db-table-body-td">{{ figure("last_30", row) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <AdviserChatLogComponent @teach="teach" />
    </div>
</template>

<script>
import alertService from "../../../services/alertService";
import appService from "../../../services/appService";
import activityEnum from "../../../enums/modules/activityEnum";
import AdviserLessonsComponent from "./AdviserLessonsComponent";
import AdviserAskComponent from "./AdviserAskComponent";
import AdviserChatLogComponent from "./AdviserChatLogComponent";
import api, { money, settingsOf, lockedBy, statusOf, failLabel } from "../../../services/adviser/adviserAiAdmin.js";

// Admin -> AI Helper, the AI part (2026-12-06). The owner pastes a Claude
// API key here; from then on the mascot answers any beauty question with
// the AI and shows products from the shop.
//
// THE KEY: typed into a password box, sent once (api.saveKey) and emptied
// whatever the server answers. It is not kept in the store, in the
// browser's storage or anywhere on this page; the server never sends it
// back, only "a key is saved, it ends in ...".
//
// What she is taught (the notes and the lessons) lives in the shop's own
// database. Changing the key or the model changes nothing of it.
export default {
    name: "AdviserAiComponent",
    components: { AdviserLessonsComponent, AdviserAskComponent, AdviserChatLogComponent },
    // Whether the mascot is shown on the shop (the card above this one).
    // Hidden, no customer can reach the AI whatever its own switch says.
    props: { shown: { type: Boolean, default: false } },
    data() {
        return {
            ai: { has_key: false, key_hint: null, models: [], ai_model: null },
            lessons: [],
            brain: {},
            figures: {},
            today: { spent_micro: 0, budget_micro: 0 },
            form: settingsOf(null),
            errors: {},
            key: "",
            keyError: "",
            replacing: false,
            checked: null,
            checking: false,
            working: false,
            enable: activityEnum.ENABLE,
            disable: activityEnum.DISABLE,
            // AdviserSpend::figures(), in the order a question goes.
            figureRows: [
                { name: "questions" },
                { name: "answered" },
                { name: "fell_back" },
                { name: "cost_micro", money: true },
                { name: "test_cost_micro", money: true },
            ],
        };
    },
    computed: {
        on: function () {
            return Number(this.ai.ai_status) === activityEnum.ENABLE;
        },
        signinOnly: function () {
            return Number(this.form.ai_signin) === activityEnum.ENABLE;
        },
        // What is still missing before she may be switched on, or null.
        locked: function () {
            return lockedBy(this.ai, this.form);
        },
        status: function () {
            return statusOf({ on: this.on, shown: this.shown, locked: this.locked });
        },
        statusLine: function () {
            return this.$t("adviser_admin." + this.status.label);
        },
        todayLine: function () {
            if (!(Number(this.today.budget_micro) > 0)) {
                return this.$t("adviser_admin.ai_today_no_limit");
            }

            return this.$t("adviser_admin.ai_today", { spent: money(this.today.spent_micro), budget: money(this.today.budget_micro) });
        },
    },
    mounted() {
        api.page().then((page) => {
            this.apply(page);
            this.fill();
        }).catch((err) => {
            alertService.error(this.messageOf(err));
        });
    },
    methods: {
        // Every answer of the server is the whole page again. The form is
        // not touched here: a lesson saved or a key checked must not wipe
        // notes the owner is still typing.
        apply: function (page) {
            const data = page || {};

            this.ai = data.ai || this.ai;
            this.lessons = data.lessons || [];
            this.brain = data.brain || {};
            this.figures = data.figures || {};
            this.today = data.today || this.today;

            if (data.check) {
                this.checked = data.check;
            }
        },
        // The figures again, after a try: its cost is in them.
        refresh: function () {
            api.page().then(this.apply).catch(() => {
                // The next visit shows it.
            });
        },
        // The form as the server has it: on arrival and after a save.
        fill: function () {
            this.form = settingsOf(this.ai);
        },
        messageOf: function (err) {
            return (err && err.response && err.response.data && err.response.data.message)
                || this.$t("message.something_went_wrong");
        },
        failText: function (kind) {
            return this.$t("adviser_admin." + failLabel(kind));
        },
        modelLine: function (model) {
            const line = this.$t("adviser_admin.ai_model_price", { name: model.name, in: model.in, out: model.out });

            return model.usable === false ? line + " - " + this.$t("adviser_admin.ai_model_unusable") : line;
        },
        figure: function (range, row) {
            const value = Number((this.figures[range] || {})[row.name]) || 0;

            return row.money ? money(value) : value;
        },
        save: function () {
            if (this.working) {
                return Promise.resolve(false);
            }

            this.working = true;

            return api.save({ ...this.form, ai_status: this.on ? this.enable : this.disable }).then((page) => {
                this.errors = {};
                this.apply(page);
                this.fill();
                alertService.success(this.$t("adviser_admin.ai_saved"));
                return true;
            }).catch((err) => {
                this.errors = (err && err.response && err.response.data && err.response.data.errors) || {};
                alertService.error(this.messageOf(err));
                return false;
            }).finally(() => {
                this.working = false;
            });
        },
        // The switch saves at once, with whatever the form holds. When the
        // server refuses, it stays where it was: the page never shows On
        // while customers get the shop search.
        switchTo: function (checked) {
            if (this.working) {
                return;
            }

            this.working = true;

            api.save({ ...this.form, ai_status: checked ? this.enable : this.disable }).then((page) => {
                this.errors = {};
                this.apply(page);
                this.fill();
                alertService.success(this.$t("adviser_admin.ai_saved"));
            }).catch((err) => {
                this.errors = (err && err.response && err.response.data && err.response.data.errors) || {};
                alertService.error(this.messageOf(err));
                // Vue keeps the box as the browser left it: put it back.
                const box = document.getElementById("adviser_ai_status");
                if (box) {
                    box.checked = this.on;
                }
            }).finally(() => {
                this.working = false;
            });
        },
        saveKey: function () {
            const key = this.key.trim();

            if (this.working || key === "") {
                return;
            }

            this.working = true;
            this.keyError = "";

            api.saveKey(key).then((page) => {
                this.replacing = false;
                this.checked = null;
                this.apply(page);
                alertService.success(this.$t("adviser_admin.ai_key_saved_msg"));
            }).catch((err) => {
                this.keyError = this.messageOf(err);
            }).finally(() => {
                this.key = "";
                this.working = false;
            });
        },
        cancelReplace: function () {
            this.key = "";
            this.keyError = "";
            this.replacing = false;
        },
        forgetKey: function () {
            appService.destroyConfirmation().then(() => {
                this.working = true;

                api.forgetKey().then((page) => {
                    this.checked = null;
                    this.apply(page);
                    alertService.success(this.$t("adviser_admin.ai_key_removed_msg"));
                }).catch((err) => {
                    alertService.error(this.messageOf(err));
                }).finally(() => {
                    this.working = false;
                });
            }).catch(() => {
                // Cancelled.
            });
        },
        // Asks the AI company which models the key can use. Costs nothing.
        check: function () {
            if (this.working) {
                return;
            }

            this.working = true;
            this.checking = true;
            this.checked = null;

            api.check().then(this.apply).catch((err) => {
                this.checked = { ok: false, kind: "down", message: this.messageOf(err) };
            }).finally(() => {
                this.working = false;
                this.checking = false;
            });
        },
        // "Teach her", from the try-box or the chat log: opens a new lesson
        // with the question and what she said, ready to be corrected.
        teach: function (exchange) {
            if (this.$refs.lessons) {
                this.$refs.lessons.draft(exchange && exchange.question, exchange && exchange.answer);
            }
        },
    },
};
</script>
