<template>
    <div class="fixed inset-0 z-50 p-2 sm:p-4 w-screen h-dvh overflow-y-auto bg-black/50 transition-all duration-300 modal-active"
        @click.self="close" @keydown="touch" @pointerdown="touch">
        <!-- Wide enough, once open, for a 31-day month and its totals to fit a
             till's screen without scrolling sideways. -->
        <div class="w-full rounded-xl mx-auto bg-white transition-all duration-300" :class="state ? 'max-w-[1280px]' : 'max-w-sm'">
            <div class="flex items-center justify-between gap-2 py-4 px-4 border-b border-slate-100">
                <h3 class="text-lg font-bold flex items-center gap-2">
                    <i class="fa-solid fa-lock text-base text-gray-400" aria-hidden="true"></i>
                    <span>{{ tr('admin_title') }}</span>
                </h3>
                <button type="button" class="text-danger text-xl leading-none" :aria-label="tr('close_admin')" @click="close">
                    <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                </button>
            </div>

            <!-- The gate. Nothing below it exists until the server has taken the PIN. -->
            <form v-if="!state" class="p-4" @submit.prevent="open">
                <label for="attendanceAdminPin" class="db-field-title">{{ tr('admin_pin') }}</label>
                <AttendancePinInput id="attendanceAdminPin" v-model="pin" class="text-center text-xl tracking-[0.4em]" />
                <p class="mt-2 text-xs text-gray-500">{{ tr('admin_pin_help') }}</p>
                <p v-if="notice" class="mt-3 rounded-md bg-emerald-50 text-emerald-800 p-2 text-sm" role="status">{{ notice }}</p>
                <p v-if="message" class="mt-3 rounded-md bg-red-50 text-red-700 p-2 text-sm" role="alert">{{ message }}</p>
                <button type="submit" class="db-btn w-full justify-center py-3 mt-4 text-base font-semibold text-white bg-primary disabled:opacity-50"
                    :disabled="busy || pin.length < 4">
                    {{ busy ? tr('working') : tr('open_admin') }}
                </button>
            </form>

            <template v-else>
                <div class="px-4 pt-3 space-y-2">
                    <p v-if="state.default_pin" class="rounded-md bg-amber-50 text-amber-800 p-2 text-sm" role="alert">
                        {{ tr('default_pin_warning') }}
                    </p>
                    <p v-if="wrongTriesNote" class="rounded-md bg-red-50 text-red-700 p-2 text-sm" role="alert">
                        {{ wrongTriesNote }}
                    </p>
                    <p v-if="message" class="rounded-md bg-slate-100 text-heading p-2 text-sm" role="status">{{ message }}</p>
                </div>

                <div class="px-4 pt-3 flex flex-wrap gap-2 border-b border-slate-100">
                    <button v-for="name in tabs" :key="name" type="button"
                        class="px-4 py-2 -mb-px rounded-t-lg text-sm font-medium border border-b-0 transition"
                        :class="tab === name ? 'bg-white text-primary border-gray-200' : 'bg-gray-50 text-gray-600 border-transparent'"
                        @click="tab = name">
                        {{ tr('tab_' + name) }}
                    </button>
                </div>

                <div class="p-3 sm:p-4">
                    <AttendanceMonthTab v-if="tab === 'month'" :pin="pin" :outlets="state.outlets" :today="state.today"
                        @refused="refused" @touched="touch" />
                    <AttendancePinsTab v-else-if="tab === 'pins'" :pin="pin" :state="state"
                        @state="take" @refused="refused" @touched="touch" />
                    <AttendanceSettingsTab v-else-if="tab === 'settings'" :pin="pin" :state="state" :today="state.today"
                        @state="take" @refused="refused" @touched="touch" @pin-changed="pinChanged" />
                    <AttendanceHistoryTab v-else :pin="pin" :state="state" @refused="refused" @touched="touch" />
                </div>
            </template>
        </div>
    </div>
</template>

<script>
import AttendanceMonthTab from "./AttendanceMonthTab";
import AttendancePinsTab from "./AttendancePinsTab";
import AttendanceSettingsTab from "./AttendanceSettingsTab";
import AttendanceHistoryTab from "./AttendanceHistoryTab";
import AttendancePinInput from "./AttendancePinInput";
import { tr, at, reasonText } from "./attendanceText";
import { post } from "./attendanceHttp";

// The admin area forgets the PIN after five quiet minutes (spec, fixed).
const IDLE_MS = 300000;

/**
 * The admin area: the PIN gate and the four tabs behind it.
 *
 * This component is the only place the admin PIN exists. It never goes into
 * Vuex, into browser storage of any kind, into a cookie, into a URL or into a
 * log line: it sits in `pin`, is handed to the tabs as a prop so each request
 * can put it in its body, and is dropped when this component goes away, after
 * five quiet minutes, and the moment the server answers with any reason that
 * starts `admin_` (a wrong PIN or a lock - what is on screen is no good).
 */
export default {
    name: "AttendanceAdminComponent",
    components: { AttendanceMonthTab, AttendancePinsTab, AttendanceSettingsTab, AttendanceHistoryTab, AttendancePinInput },
    props: {
        today: { type: String, default: "" },
        maxTries: { type: Number, default: 2 },
    },
    emits: ["close"],
    data() {
        return {
            pin: "",
            state: null,
            tab: "month",
            tabs: ["month", "pins", "settings", "history"],
            // A refusal (red), and good news shown on the gate (green).
            message: "",
            notice: "",
            busy: false,
        };
    },
    computed: {
        wrongTriesNote: function () {
            const tries = this.state && this.state.wrong_tries;
            if (!tries || !tries.count) {
                return "";
            }
            const line = Number(tries.count) === 1
                ? tr("wrong_tries_notice_one")
                : tr("wrong_tries_notice", { n: tries.count });

            return tries.last_at ? line + " " + tr("wrong_tries_last", { t: at(tries.last_at) }) : line;
        },
    },
    mounted() {
        this.touch();
    },
    beforeUnmount() {
        clearTimeout(this.idle);
        // Belt and braces: the component is going anyway, but this makes the
        // PIN unreachable even if something is still holding the instance.
        this.pin = "";
        this.state = null;
    },
    methods: {
        tr: tr,
        /** Someone is using it: start the five quiet minutes again. */
        touch: function () {
            clearTimeout(this.idle);
            this.idle = setTimeout(this.lock, IDLE_MS);
        },
        /** Forget the PIN and shut the area; the board stays open. */
        lock: function () {
            this.pin = "";
            this.state = null;
            this.message = "";
            this.notice = "";
        },
        close: function () {
            this.lock();
            this.$emit("close");
        },
        open: function () {
            this.busy = true;
            this.message = "";
            this.notice = "";

            return post("admin/open", { pin: this.pin }).then((result) => {
                this.busy = false;
                if (result.ok) {
                    this.state = result.data;
                    this.touch();
                } else {
                    this.refused(result);
                }
            });
        },
        /**
         * The admin PIN itself was changed. What is in memory is the old one,
         * so the gate comes back and the new PIN is typed once.
         */
        pinChanged: function () {
            this.lock();
            this.notice = tr("admin_pin_changed");
        },
        /** A tab sent a fresh State back. */
        take: function (state) {
            this.state = state;
            this.message = "";
            this.touch();
        },
        /**
         * A refusal from any tab. `admin_wrong_pin`, `admin_locked` and
         * `admin_pin_required` all mean the PIN in memory is no good, so it
         * goes and the gate comes back, with the reason on it. Anything else
         * is about the request, not the PIN: the area stays open and the tab
         * says what was wrong beside the thing that was tapped, so it is not
         * repeated up here - where it used to stay long after the next save
         * had gone through.
         */
        refused: function (result) {
            if (result && result.reason && result.reason.indexOf("admin_") === 0) {
                this.message = reasonText(result);
                this.pin = "";
                this.state = null;
                clearTimeout(this.idle);
            } else {
                this.message = "";
                this.touch();
            }
        },
    },
};
</script>
