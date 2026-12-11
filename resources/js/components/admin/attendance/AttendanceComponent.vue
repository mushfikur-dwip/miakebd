<template>
    <LoadingComponent :props="loading" />
    <div class="col-12">
        <!-- Header: the shop's date and clock, today's state, the Admin button -->
        <div class="db-card mb-5">
            <div class="db-card-header border-none flex-wrap gap-3">
                <h3 class="db-card-title flex flex-wrap items-baseline gap-x-3 gap-y-1">
                    <span>{{ tr('title') }}</span>
                    <span v-if="boardData" class="text-sm font-normal text-gray-500">{{ dateLine }}</span>
                    <span v-if="boardData" class="attendance-clock text-base font-semibold text-primary tabular-nums" role="status">{{ clock }}</span>
                </h3>
                <div class="db-card-filter flex-wrap gap-2">
                    <button type="button" class="db-btn py-2 bg-gray-100" :disabled="updating" @click="load()">
                        <i class="fa-solid fa-arrows-rotate" aria-hidden="true"></i>
                        <span>{{ tr('refresh') }}</span>
                    </button>
                    <button type="button" class="db-btn py-2 text-white bg-primary" @click="adminOpen = true">
                        <i class="fa-solid fa-lock" aria-hidden="true"></i>
                        <span>{{ tr('admin_area') }}</span>
                    </button>
                </div>
            </div>
            <div v-if="boardData" class="px-4 pb-4 flex flex-wrap items-center gap-2">
                <span class="rounded-full px-3 py-1 text-sm font-medium" :class="dayClass">{{ dayLine }}</span>
                <span v-if="boardData.device.required && boardData.device.approved && boardData.device.name"
                    class="rounded-full bg-gray-100 text-gray-600 px-3 py-1 text-xs">
                    {{ tr('device_name_here', { name: boardData.device.name }) }}
                </span>
            </div>
        </div>

        <!-- Could not reach the server: say so, keep what is on screen. -->
        <div v-if="failed" class="mb-4 rounded-lg bg-red-50 text-red-700 p-3 text-sm flex flex-wrap items-center justify-between gap-2" role="alert">
            <span>{{ failedMessage }}</span>
            <button type="button" class="db-btn py-1.5 text-white bg-red-600" :disabled="updating" @click="load()">{{ tr('try_again') }}</button>
        </div>

        <div v-if="notice" class="mb-4 rounded-lg bg-emerald-50 text-emerald-800 p-3 text-sm font-medium" role="status">{{ notice }}</div>

        <div v-if="boardData && boardData.device.required && !boardData.device.approved"
            class="mb-4 rounded-lg bg-amber-50 text-amber-800 p-3 text-sm" role="alert">
            {{ tr('reason_device_not_approved') }}
        </div>

        <!-- One row per tracked employee. Wide enough rows and buttons to be
             tapped on a phone, two columns on a till. -->
        <div v-if="boardData" class="db-card p-3 sm:p-4">
            <p v-if="employees.length === 0" class="p-4 text-sm text-gray-500">{{ tr('no_tracked') }}</p>
            <ul v-else class="grid gap-2 lg:grid-cols-2">
                <li v-for="employee in employees" :key="employee.id"
                    class="attendance-row flex flex-wrap items-center justify-between gap-3 rounded-lg border p-3"
                    :class="rowClass(employee)">
                    <div class="min-w-0">
                        <div class="font-semibold text-base truncate">{{ employee.name }}</div>
                        <div class="text-sm" :class="stateClass(employee)">
                            <template v-if="employee.locked">{{ lockedText(employee) }}</template>
                            <template v-else-if="employee.state === 'present'">{{ presentText(employee) }}</template>
                            <template v-else-if="employee.state === 'waiting'">{{ waitingTextFor(employee) }}</template>
                            <template v-else>{{ stateName(employee.state) }}</template>
                            <span v-if="employee.by_admin" class="ml-1 text-xs text-gray-500">({{ tr('by_admin_note') }})</span>
                        </div>
                    </div>
                    <button v-if="canSignIn(employee)" type="button"
                        class="db-btn py-2.5 px-5 text-base font-semibold text-white bg-primary shrink-0 disabled:opacity-50"
                        :disabled="busyId !== null" @click="signIn(employee)">
                        <i class="fa-solid fa-user-check" aria-hidden="true"></i>
                        <span>{{ busyId === employee.id ? tr('saving') : tr('sign_in') }}</span>
                    </button>
                </li>
            </ul>
        </div>

        <AttendanceAdminComponent v-if="adminOpen" :today="boardData ? boardData.date : ''" :max-tries="maxTries"
            @close="closeAdmin" />
    </div>
</template>

<script>
import i18n from "../../../i18n";
import LoadingComponent from "../components/LoadingComponent";
import AttendanceAdminComponent from "./AttendanceAdminComponent";
import { tr, at, weekday, stateName, reasonText, meridiem } from "./attendanceText";
import { addSeconds, clockText, dateOf, reached, passed, parseYmd } from "./attendanceTime";
import { get, post } from "./attendanceHttp";

// The board is read again often enough that a day closed by someone else, or
// a sign-in on the other till, shows up without anyone reloading the page.
const REFRESH_MS = 180000;
const TICK_MS = 1000;

/**
 * The Attendance board: the shop's date and time, today's state, and one row
 * per tracked employee with a Shift in button (one tap, no PIN).
 *
 * Nothing here trusts the device. The date, the window state and the clock all
 * come from the server's answer; the clock only ticks forward from the `now`
 * it sent, and whenever that ticking crosses the opening time or the end of
 * the last_time minute the board is read again so the server decides what
 * changed. The same happens when the tab comes back into view.
 */
export default {
    name: "AttendanceComponent",
    components: { LoadingComponent, AttendanceAdminComponent },
    data() {
        return {
            loading: { isActive: false },
            // A fresh answer is on its way; what is on screen may be a moment old.
            updating: false,
            failed: false,
            failedMessage: "",
            notice: "",
            boardData: null,
            // Seconds since the server's `now` arrived, and when that was.
            elapsed: 0,
            receivedAt: 0,
            // The window state the ticking clock last worked out, so a
            // boundary is crossed once and not on every tick.
            lastState: "",
            // The employee whose Shift in is on its way, or null.
            busyId: null,
            adminOpen: false,
        };
    },
    computed: {
        maxTries: function () {
            return this.boardData ? this.boardData.max_tries : 2;
        },
        // The server's stamp plus the seconds since it arrived. Never Date.now().
        now: function () {
            return this.boardData ? addSeconds(this.boardData.now, this.elapsed) : "";
        },
        clock: function () {
            return clockText(this.now, meridiem());
        },
        date: function () {
            return this.boardData ? this.boardData.date : "";
        },
        dateLine: function () {
            const date = parseYmd(this.date);
            if (!date) {
                return "";
            }
            try {
                return new Intl.DateTimeFormat(this.locale, { weekday: "short", day: "numeric", month: "short", year: "numeric" }).format(date);
            } catch (e) {
                return this.date;
            }
        },
        locale: function () {
            return i18n.global.locale.value;
        },
        // What today is, in one line. The server's window.state is the truth:
        // the ticking clock only decides when to ask again.
        dayLine: function () {
            if (!this.boardData) {
                return "";
            }
            const day = this.boardData.day;
            if (day.kind === "off") {
                return tr("off_day_line", { d: weekday(this.boardData.weekday) });
            }
            if (day.kind === "closed") {
                return day.note ? tr("closed_day_line", { note: day.note }) : tr("closed_day_plain");
            }
            const current = this.boardData.window;
            if (current.state === "before") {
                return tr("opens_line", { t: at(current.opens_at) });
            }
            if (current.state === "late") {
                return tr("late_line", { t: at(current.last_time), c: at(current.closes_at), f: this.boardData.fine_per_minute ?? 2 });
            }
            if (current.state === "after") {
                return tr("closed_line", { t: at(current.closes_at || current.last_time) });
            }

            return tr("closes_line", { t: at(current.last_time) });
        },
        dayClass: function () {
            if (!this.boardData) {
                return "bg-gray-100 text-gray-600";
            }
            if (this.boardData.day.kind !== "working") {
                return "bg-sky-50 text-sky-700";
            }
            if (this.boardData.window.state === "open") {
                return "bg-emerald-50 text-emerald-700";
            }
            if (this.boardData.window.state === "late") {
                return "bg-orange-50 text-orange-800";
            }

            return "bg-amber-50 text-amber-800";
        },
        employees: function () {
            return this.boardData ? this.boardData.employees : [];
        },
        // Under a name with no record yet. On an off day or a closed day
        // nobody is expected, so "Not signed in" would read as a fault.
        waitingText: function () {
            if (!this.boardData || this.boardData.day.kind === "working") {
                return tr("waiting");
            }

            return this.boardData.day.kind === "off" ? tr("off_day_row") : tr("closed_day_row");
        },
    },
    mounted() {
        document.addEventListener("visibilitychange", this.cameBack);
        this.timer = setInterval(this.beat, TICK_MS);
        this.refresher = setInterval(this.refresh, REFRESH_MS);
        this.load();
    },
    beforeUnmount() {
        clearInterval(this.timer);
        clearInterval(this.refresher);
        clearTimeout(this.noticeTimer);
        document.removeEventListener("visibilitychange", this.cameBack);
    },
    methods: {
        tr: tr,
        at: at,
        stateName: stateName,
        /** Take a board answer: the clock restarts from the server's `now`. */
        apply: function (data) {
            this.boardData = data;
            this.elapsed = 0;
            this.receivedAt = Date.now();
            this.lastState = this.phase(data.now);
        },
        load: function () {
            this.updating = true;
            this.loading.isActive = !this.boardData;

            return get("board").then((result) => {
                this.updating = false;
                this.loading.isActive = false;
                if (result.ok) {
                    this.failed = false;
                    this.apply(result.data);
                } else {
                    this.failed = true;
                    this.failedMessage = reasonText(result);
                }
            });
        },
        refresh: function () {
            if (this.busyId === null && !this.adminOpen && !document.hidden) {
                this.load();
            }
        },
        cameBack: function () {
            if (!document.hidden) {
                this.load();
            }
        },
        /** One second of the clock. */
        beat: function () {
            if (!this.boardData) {
                return;
            }
            this.elapsed = Math.max(0, Math.round((Date.now() - this.receivedAt) / 1000));
            this.tick();
        },
        /**
         * The clock crossed into another part of the day, or into another day:
         * ask the server what that means instead of guessing.
         */
        tick: function () {
            if (!this.boardData) {
                return;
            }
            const now = this.now;
            const state = this.phase(now);

            if (state !== this.lastState || dateOf(now) !== this.boardData.date) {
                this.lastState = state;
                this.load();
            }
        },
        rowClass: function (employee) {
            if (employee.locked) {
                return "border-red-200 bg-red-50/40";
            }
            if (employee.state === "present") {
                return "border-emerald-200 bg-emerald-50/40";
            }
            if (employee.state === "absent") {
                return "border-red-100";
            }
            if (employee.state === "leave") {
                return "border-amber-200 bg-amber-50/40";
            }

            return "border-gray-200";
        },
        stateClass: function (employee) {
            if (employee.locked) {
                return "text-red-700 font-medium";
            }
            if (employee.state === "present") {
                return "text-emerald-700 font-medium";
            }
            if (employee.state === "absent") {
                return "text-red-600";
            }
            if (employee.state === "leave") {
                return "text-amber-700";
            }

            return "text-gray-500";
        },
        lockedText: function (employee) {
            const minutes = employee.minutes_left;

            return Number(minutes) === 1 ? tr("locked_row_one") : tr("locked_row", { n: minutes });
        },
        /**
         * What the board says after a sign-in went through. A Present the
         * admin set has no sign-in time, so that one is not "signed in at".
         */
        signedInText: function (row, already) {
            if (!row.time) {
                return tr("already_plain", { name: row.name });
            }
            const said = tr(already ? "already_ok" : "signed_in_ok", { name: row.name, t: at(row.time) });

            return row.late_minutes
                ? said + " " + tr("late_fine", { n: row.late_minutes, f: tr("taka", { n: row.fine || 0 }) }) + "."
                : said;
        },
        /** "Present 9:05 AM", or plain "Present" when the admin set it and no time was typed. */
        presentText: function (employee) {
            const text = employee.time ? tr("signed_in_at", { t: at(employee.time) }) : tr("present");

            return employee.late_minutes
                ? text + " · " + tr("late_fine", { n: employee.late_minutes, f: tr("taka", { n: employee.fine || 0 }) })
                : text;
        },
        /**
         * This row may sign in now. Each row carries its own window, because
         * an employee can have a last time of their own (PINs tab): one may
         * still be open after the shop's time, another shut before it.
         */
        canSignIn: function (employee) {
            return !!(employee && this.rowOpen(employee) && !employee.locked && employee.state === "waiting");
        },
        /**
         * A working day, this browser allowed to, and inside this row's window:
         * on time, or late with a fine (2026-12-03) until shift-in closes.
         */
        rowOpen: function (employee) {
            if (!this.boardData) {
                return false;
            }
            const device = this.boardData.device;
            if (device.required && !device.approved) {
                return false;
            }
            if (this.boardData.day.kind !== "working") {
                return false;
            }

            const state = employee.window || this.boardData.window.state;

            return state === "open" || state === "late";
        },
        /**
         * Which part of the day the clock is in, as a word that changes each
         * time a boundary is crossed: the opening time, the end of each last
         * (on-time) minute and the end of each shift-in closing minute.
         */
        phase: function (now) {
            const board = this.boardData;
            // The end of each on-time minute and of each shift-in closing.
            const lasts = [board.window.last_time, board.window.closes_at]
                .concat(board.employees.map((employee) => employee.last_time))
                .concat(board.employees.map((employee) => employee.closes_at));
            const gone = Array.from(new Set(lasts.filter(Boolean))).filter((time) => passed(now, time)).length;

            return (reached(now, board.window.opens_at) ? "open" : "before") + ":" + gone;
        },
        /** Under a waiting name: plus "sign in by 2:00 PM" for someone with a time of their own. */
        waitingTextFor: function (employee) {
            const working = this.boardData && this.boardData.day.kind === "working";

            if (working && employee.window === "late") {
                return this.waitingText + " · " + tr("late_now", { f: this.boardData.fine_per_minute ?? 2, c: at(employee.closes_at || this.boardData.window.closes_at) });
            }
            if (working && employee.own_time && employee.window !== "after") {
                return this.waitingText + " · " + tr("sign_in_by", { t: at(employee.last_time) });
            }

            return this.waitingText;
        },
        say: function (message) {
            this.notice = message;
            clearTimeout(this.noticeTimer);
            this.noticeTimer = setTimeout(() => { this.notice = ""; }, 6000);
        },
        /**
         * Shift in: one tap on the row, no PIN (the owner's choice of
         * 2026-12-03). A refusal means the day or the window has moved on,
         * so it is said and the board is read again.
         */
        signIn: function (employee) {
            if (this.busyId !== null) {
                return Promise.resolve();
            }
            this.notice = "";
            this.busyId = employee.id;

            return post("sign-in", { employee_id: employee.id }).then((result) => {
                this.busyId = null;

                if (result.ok) {
                    const row = result.data.employee;
                    this.replace(row);
                    this.say(this.signedInText(row, result.data.already));
                    return;
                }

                this.say(reasonText(result));
                this.load();
            });
        },
        /** Put one row's new state in place without waiting for a whole board. */
        replace: function (row) {
            if (!this.boardData || !row) {
                return;
            }
            this.boardData.employees = this.boardData.employees.map((employee) => (employee.id === row.id ? row : employee));
        },
        closeAdmin: function () {
            this.adminOpen = false;
            this.load();
        },
    },
};
</script>
