<template>
    <LoadingComponent :props="loading" />
    <div class="col-12">
        <!-- The switch, her name and her greeting. -->
        <div class="db-card mb-4">
            <div class="db-card-header">
                <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                    <h3 class="db-card-title">{{ $t("adviser_admin.title") }}</h3>
                    <!-- Saves the moment it is flipped, like the cookie
                         pop-up's switch. Off hides her from every visitor. -->
                    <div class="flex items-center gap-2">
                        <span class="text-sm text-paragraph">{{ $t("adviser_admin.switch_label") }}</span>
                        <div class="custom-switch">
                            <input id="adviser_status" type="checkbox" :checked="on"
                                :aria-label="$t('adviser_admin.switch_label')"
                                @change="switchTo($event.target.checked)" />
                            <label for="adviser_status">{{ on ? $t("label.on") : $t("label.off") }}</label>
                        </div>
                    </div>
                </div>
            </div>
            <div class="db-card-body">
                <p class="text-sm text-paragraph mb-1">{{ $t("adviser_admin.intro") }}</p>
                <p class="text-sm font-medium mb-5" :class="on ? 'text-green-600' : 'text-gray-500'">
                    {{ on ? $t("adviser_admin.on_hint") : $t("adviser_admin.off_hint") }}
                </p>

                <form @submit.prevent="save" class="block w-full">
                    <div class="form-row">
                        <div class="form-col-12 sm:form-col-6">
                            <label for="adviser_name_bn" class="db-field-title required">{{ $t("adviser_admin.name_bn") }}</label>
                            <input v-model="form.adviser_name_bn" id="adviser_name_bn" type="text" maxlength="30"
                                class="db-field-control" :class="errors.adviser_name_bn ? 'invalid' : ''" />
                            <small class="db-field-alert" v-if="errors.adviser_name_bn">{{ errors.adviser_name_bn[0] }}</small>
                        </div>
                        <div class="form-col-12 sm:form-col-6">
                            <label for="adviser_name_en" class="db-field-title required">{{ $t("adviser_admin.name_en") }}</label>
                            <input v-model="form.adviser_name_en" id="adviser_name_en" type="text" maxlength="30"
                                class="db-field-control" :class="errors.adviser_name_en ? 'invalid' : ''" />
                            <small class="db-field-alert" v-if="errors.adviser_name_en">{{ errors.adviser_name_en[0] }}</small>
                        </div>
                        <div class="form-col-12 sm:form-col-6">
                            <label for="adviser_greeting_bn" class="db-field-title required">{{ $t("adviser_admin.greeting_bn") }}</label>
                            <textarea v-model="form.adviser_greeting_bn" id="adviser_greeting_bn" maxlength="200" rows="3"
                                class="db-field-control" :class="errors.adviser_greeting_bn ? 'invalid' : ''"></textarea>
                            <small class="db-field-alert" v-if="errors.adviser_greeting_bn">{{ errors.adviser_greeting_bn[0] }}</small>
                        </div>
                        <div class="form-col-12 sm:form-col-6">
                            <label for="adviser_greeting_en" class="db-field-title required">{{ $t("adviser_admin.greeting_en") }}</label>
                            <textarea v-model="form.adviser_greeting_en" id="adviser_greeting_en" maxlength="200" rows="3"
                                class="db-field-control" :class="errors.adviser_greeting_en ? 'invalid' : ''"></textarea>
                            <small class="db-field-alert" v-if="errors.adviser_greeting_en">{{ errors.adviser_greeting_en[0] }}</small>
                        </div>
                        <div class="form-col-12">
                            <p class="text-xs text-gray-500 mb-3">{{ $t("adviser_admin.greeting_hint") }}</p>
                            <button type="submit" class="db-btn text-white bg-primary" :disabled="saving">
                                <i class="lab lab-fill-save"></i>
                                <span>{{ $t("button.save") }}</span>
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <!-- Her AI (2026-12-06): the key, "Improve her brain", "Ask her",
             what she costs and the chat log. A file of its own. -->
        <AdviserAiComponent :shown="on" />

        <!-- The daily counters. -->
        <div class="db-card mb-4">
            <div class="db-card-header border-none">
                <h3 class="db-card-title">{{ $t("adviser_admin.figures_title") }}</h3>
            </div>
            <p class="px-4 sm:px-5 text-xs text-gray-500">{{ $t("adviser_admin.figures_hint") }}</p>
            <div class="db-table-responsive mt-3">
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
                        <tr class="db-table-body-tr" v-for="name in events" :key="name">
                            <td class="db-table-body-td">{{ $t("adviser_admin.event_" + name) }}</td>
                            <td class="db-table-body-td">{{ count("today", name) }}</td>
                            <td class="db-table-body-td">{{ count("last_7", name) }}</td>
                            <td class="db-table-body-td">{{ count("last_30", name) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- The request-ceiling probe: run once after this release. -->
        <div class="db-card">
            <div class="db-card-header border-none">
                <h3 class="db-card-title">{{ $t("adviser_admin.probe_title") }}</h3>
            </div>
            <div class="db-card-body">
                <p class="text-sm text-paragraph mb-4">{{ $t("adviser_admin.probe_hint") }}</p>
                <div class="flex flex-wrap items-end gap-3">
                    <div>
                        <label for="adviser_probe_seconds" class="db-field-title">{{ $t("adviser_admin.probe_seconds") }}</label>
                        <input v-model="probe.seconds" id="adviser_probe_seconds" type="number" min="1" max="40" step="1"
                            class="db-field-control w-28" :disabled="probe.running" />
                    </div>
                    <button type="button" class="db-btn text-white bg-primary" :disabled="probe.running" @click="runProbe">
                        <i class="fa-solid fa-stopwatch"></i>
                        <span>{{ probe.running ? $t("adviser_admin.probe_running") : $t("adviser_admin.probe_run") }}</span>
                    </button>
                </div>
                <!-- Four different things can be said here, and stage 2 is
                     designed from this one line: the request was allowed,
                     the hosting stopped it, it was cut off, or the test
                     itself was refused and measured nothing. -->
                <p v-if="probe.result" class="mt-4 text-sm font-medium" role="status" :class="probeTone">
                    <template v-if="probe.result.ok">
                        {{ $t("adviser_admin.probe_ok", { seconds: probe.result.seconds, asked: probe.result.asked }) }}
                    </template>
                    <template v-else-if="probe.result.kind === 'refused'">
                        {{ $t("adviser_admin.probe_refused", { status: probe.result.status }) }}
                    </template>
                    <template v-else-if="probe.result.kind === 'stopped'">
                        {{ $t("adviser_admin.probe_stopped", { seconds: probe.result.seconds, status: probe.result.status }) }}
                    </template>
                    <template v-else>
                        {{ $t("adviser_admin.probe_cut", { seconds: probe.result.seconds }) }}
                    </template>
                </p>
            </div>
        </div>
    </div>
</template>

<script>
import LoadingComponent from "../components/LoadingComponent";
import alertService from "../../../services/alertService";
import activityEnum from "../../../enums/modules/activityEnum";
import { probeFailure } from "../../../services/adviser/adviserProbe.js";
import AdviserAiComponent from "./AdviserAiComponent";

// Admin -> AI Helper (2026-12-05). Three things on one page: the storefront
// mascot's switch with her name and greeting, the counters of how her panel
// is used, and a one-off server test stage 2 (the AI chat) needs the answer
// of. The switch ships Off: nothing changes on the shop until it is flipped.
export default {
    name: "AdviserComponent",
    components: { LoadingComponent, AdviserAiComponent },
    data() {
        return {
            loading: {
                isActive: false,
            },
            saving: false,
            form: {
                adviser_status: activityEnum.DISABLE,
                adviser_name_bn: "",
                adviser_name_en: "",
                adviser_greeting_bn: "",
                adviser_greeting_en: "",
            },
            errors: {},
            // AdviserEvents::NAMES, in the order a shopper goes through them.
            events: ["panel_opened", "quiz_started", "quiz_finished", "search_typed", "card_opened", "add_to_cart", "buy_now", "hand_off", "faq_answered"],
            probe: {
                seconds: 30,
                running: false,
                result: null,
            },
        };
    },
    computed: {
        on: function () {
            return Number(this.form.adviser_status) === activityEnum.ENABLE;
        },
        figures: function () {
            return this.$store.getters["adviser/figures"] || {};
        },
        // Green: allowed. Red: a ceiling was found. Amber: the test was
        // refused, so there is nothing to read from it.
        probeTone: function () {
            if (!this.probe.result) {
                return "";
            }
            if (this.probe.result.ok) {
                return "text-green-600";
            }

            return this.probe.result.kind === "refused" ? "text-amber-600" : "text-red-600";
        },
    },
    mounted() {
        this.loading.isActive = true;
        this.$store.dispatch("adviser/show").then(() => {
            this.fill();
        }).catch((err) => {
            alertService.error(this.messageOf(err));
        }).finally(() => {
            this.loading.isActive = false;
        });
    },
    methods: {
        fill: function () {
            const settings = this.$store.getters["adviser/settings"] || {};

            Object.keys(this.form).forEach((key) => {
                if (settings[key] !== undefined && settings[key] !== null) {
                    this.form[key] = settings[key];
                }
            });
        },
        count: function (range, name) {
            const column = this.figures[range] || {};

            return Number(column[name]) || 0;
        },
        messageOf: function (err) {
            return (err && err.response && err.response.data && err.response.data.message)
                || this.$t("message.something_went_wrong");
        },
        save: function () {
            if (this.saving) {
                return Promise.resolve(false);
            }

            this.saving = true;
            this.loading.isActive = true;

            return this.$store.dispatch("adviser/save", this.form).then(() => {
                this.errors = {};
                this.fill();
                alertService.success(this.$t("adviser_admin.saved"));
                return true;
            }).catch((err) => {
                this.errors = (err && err.response && err.response.data && err.response.data.errors) || {};
                alertService.error(this.messageOf(err));
                return false;
            }).finally(() => {
                this.saving = false;
                this.loading.isActive = false;
            });
        },
        // The switch saves at once. If the save is refused (an empty name,
        // say) it goes back to where it was, so the page never shows On
        // while the shop is Off.
        switchTo: function (checked) {
            const before = this.form.adviser_status;

            this.form.adviser_status = checked ? activityEnum.ENABLE : activityEnum.DISABLE;
            this.save().then((saved) => {
                if (!saved) {
                    this.form.adviser_status = before;
                }
            });
        },
        // Times the request from the browser: a request the host cuts off
        // never answers, so only this side can say how long it lasted.
        runProbe: function () {
            if (this.probe.running) {
                return;
            }

            const asked = Math.max(1, Math.min(40, Math.round(Number(this.probe.seconds) || 30)));
            const started = Date.now();
            const elapsed = () => ((Date.now() - started) / 1000).toFixed(1);

            this.probe.seconds = asked;
            this.probe.running = true;
            this.probe.result = null;

            this.$store.dispatch("adviser/probe", asked).then(() => {
                this.probe.result = { ok: true, seconds: elapsed(), asked: asked };
            }).catch((err) => {
                this.probe.result = { ok: false, seconds: elapsed(), asked: asked, ...probeFailure(err) };
            }).finally(() => {
                this.probe.running = false;
            });
        },
    },
};
</script>
