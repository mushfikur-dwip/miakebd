<template>
    <div>
        <!-- Its own month switcher, not MonthFilterComponent: that one stops at
             the current month, and leave is planned ahead. -->
        <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
            <div class="flex items-stretch h-9 rounded-md border border-primary bg-white">
                <button type="button" class="px-3 rounded-s-md text-primary transition hover:bg-primary/5"
                    :aria-label="tr('previous_month')" :disabled="busy" @click="step(-1)">
                    <i class="fa-solid fa-chevron-left rtl:rotate-180" aria-hidden="true"></i>
                </button>
                <span class="h-full min-w-[140px] px-3 flex items-center justify-center text-sm font-medium text-primary border-x border-primary/20">
                    {{ label }}
                </span>
                <button type="button" class="px-3 rounded-e-md text-primary transition hover:bg-primary/5"
                    :aria-label="tr('next_month')" :disabled="busy" @click="step(1)">
                    <i class="fa-solid fa-chevron-right rtl:rotate-180" aria-hidden="true"></i>
                </button>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <button v-if="month !== thisMonth" type="button" class="db-btn py-2 bg-gray-100" :disabled="busy" @click="goThisMonth">
                    {{ tr('this_month') }}
                </button>
                <select v-if="outlets.length > 1" v-model="outletId" class="db-field-control w-auto py-2"
                    :aria-label="tr('branch')" @change="load">
                    <option :value="null">{{ tr('all_branches') }}</option>
                    <option v-for="outlet in outlets" :key="outlet.id" :value="outlet.id">{{ outlet.name }}</option>
                </select>
                <button type="button" class="db-btn py-2 text-white bg-emerald-600" :disabled="busy || exporting" @click="exportMonth">
                    <i class="fa-solid fa-file-excel" aria-hidden="true"></i>
                    <span>{{ exporting ? tr('exporting') : tr('export_excel') }}</span>
                </button>
            </div>
        </div>

        <p v-if="message" class="mb-3 rounded-md bg-slate-100 text-heading p-2 text-sm" role="status">{{ message }}</p>

        <!-- The name column stays put while the days scroll sideways: on a
             phone that is the whole point of the grid. -->
        <div v-if="sheet" class="attendance-grid border rounded-md overflow-x-auto">
            <table class="w-full text-sm border-collapse">
                <thead>
                    <tr class="bg-gray-50">
                        <th class="sticky left-0 z-20 bg-gray-50 text-start px-3 py-2 min-w-[140px] border-e">{{ tr('employee') }}</th>
                        <th v-for="day in sheet.days" :key="day.date"
                            class="px-0 py-2 w-8 text-center font-medium"
                            :class="day.date === sheet.today ? 'text-primary' : 'text-gray-500'"
                            :title="day.note || ''">
                            <span class="block">{{ day.day }}</span>
                            <span class="block text-[10px] font-normal text-gray-400">{{ shortWeekday(day.weekday) }}</span>
                        </th>
                        <th class="px-2 py-2 text-center text-emerald-700 border-s">{{ tr('total_present') }}</th>
                        <th class="px-2 py-2 text-center text-red-700">{{ tr('total_absent') }}</th>
                        <th class="px-2 py-2 text-center text-amber-700">{{ tr('total_leave') }}</th>
                        <th class="px-2 py-2 text-center text-orange-700">{{ tr('total_late') }}</th>
                        <th class="px-2 py-2 text-center text-orange-700 whitespace-nowrap">{{ tr('total_fine') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in sheet.rows" :key="row.id" class="border-t">
                        <th class="sticky left-0 z-10 bg-white text-start font-medium px-3 py-2 min-w-[140px] border-e">
                            <span class="block truncate max-w-[180px]">{{ row.name }}</span>
                            <span v-if="!row.active" class="block text-[10px] font-normal text-gray-400">{{ tr('not_active') }}</span>
                        </th>
                        <td v-for="day in sheet.days" :key="day.date" class="p-0.5 text-center">
                            <button type="button"
                                class="w-7 h-7 rounded text-xs leading-none transition hover:opacity-80"
                                :class="cellClass(row, day)"
                                :title="cellTitle(row, day)"
                                :aria-label="row.name + ' ' + tr('day_of_month', { n: day.day })"
                                @click="openCell(row, day)">
                                {{ markOf(row, day) || '·' }}
                            </button>
                        </td>
                        <td class="px-2 py-2 text-center font-semibold text-emerald-700 border-s">{{ row.totals.present }}</td>
                        <td class="px-2 py-2 text-center font-semibold text-red-700">{{ row.totals.absent }}</td>
                        <td class="px-2 py-2 text-center font-semibold text-amber-700">{{ row.totals.leave }}</td>
                        <td class="px-2 py-2 text-center font-semibold text-orange-700">{{ row.totals.late || 0 }}</td>
                        <td class="px-2 py-2 text-center font-semibold text-orange-700 whitespace-nowrap">{{ taka(row.totals.fine || 0) }}</td>
                    </tr>
                    <tr v-if="sheet.rows.length === 0">
                        <td class="px-3 py-6 text-center text-gray-500" :colspan="sheet.days.length + 6">{{ tr('no_rows') }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <p class="mt-2 text-xs text-gray-400">{{ tr('legend') }} — {{ tr('legend_admin') }}</p>

        <!-- One box, tapped: who, when, the note, and the four choices. -->
        <div v-if="cell" class="fixed inset-0 z-[60] p-3 w-screen h-dvh overflow-y-auto bg-black/50 modal-active" @click.self="cell = null">
            <div class="w-full rounded-xl mx-auto bg-white max-w-sm">
                <div class="flex items-center justify-between gap-2 py-3 px-4 border-b border-slate-100">
                    <div>
                        <h4 class="font-bold">{{ cell.row.name }}</h4>
                        <p class="text-xs text-gray-500">{{ dmy(cell.date) }}</p>
                    </div>
                    <button type="button" class="text-danger text-lg leading-none" :aria-label="tr('cancel')" @click="cell = null">
                        <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                    </button>
                </div>
                <div class="p-4">
                    <p class="text-sm text-gray-600">{{ detailLine }}</p>
                    <p v-if="cell.detail && cell.detail.late_minutes" class="mt-1 text-sm font-medium text-orange-700">
                        {{ lateLine(cell.detail) }}
                    </p>
                    <p v-if="isFuture(cell.date)" class="mt-2 rounded-md bg-sky-50 text-sky-800 p-2 text-xs">{{ tr('future_day_note') }}</p>

                    <div class="grid grid-cols-2 gap-2 mt-4">
                        <button v-for="choice in choicesFor(cell.date)" :key="choice" type="button"
                            class="db-btn py-2.5 justify-center text-sm font-medium"
                            :class="choiceClass(choice)" :disabled="busy" @click="form.status = choice">
                            {{ choice === 'clear' ? tr('clear_mark') : tr(choice) }}
                        </button>
                    </div>

                    <label for="attendanceCellNote" class="db-field-title mt-4">{{ tr('note') }}</label>
                    <input id="attendanceCellNote" v-model="form.note" type="text" maxlength="255"
                        :placeholder="tr('note_placeholder')" class="db-field-control" />

                    <p v-if="cellMessage" class="mt-3 rounded-md bg-red-50 text-red-700 p-2 text-sm" role="alert">{{ cellMessage }}</p>

                    <div class="mt-4 grid grid-cols-2 gap-2">
                        <button type="button" class="db-btn py-2.5 justify-center bg-gray-100" :disabled="busy" @click="cell = null">
                            {{ tr('cancel') }}
                        </button>
                        <button type="button" class="db-btn py-2.5 justify-center text-white bg-primary disabled:opacity-50"
                            :disabled="busy || !form.status" @click="save">
                            {{ busy ? tr('saving') : tr('save') }}
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<script>
import i18n from "../../../i18n";
import { tr, at, reasonText } from "./attendanceText";
import { monthOf, monthShift, monthLabel, dmy } from "./attendanceTime";
import { post, download } from "./attendanceHttp";

// The letters the sheet uses, straight from the server's `cells`.
const COLOURS = {
    P: "bg-emerald-100 text-emerald-800",
    A: "bg-red-100 text-red-800",
    L: "bg-amber-100 text-amber-800",
    "-": "bg-gray-100 text-gray-400",
    H: "bg-sky-100 text-sky-700",
    ".": "bg-white text-gray-300 border border-dashed border-gray-300",
    "": "bg-white text-gray-200",
};

/**
 * The month sheet: one row per employee, one narrow column per day, the name
 * column fixed while the days scroll sideways, the three totals at the end.
 *
 * A mark the admin set is drawn with a ring, so nobody mistakes it for a PIN
 * sign-in or for an absence the website wrote itself; the box's popup says
 * which it is, who set it, when, and the note.
 */
export default {
    name: "AttendanceMonthTab",
    props: {
        pin: { type: String, required: true },
        outlets: { type: Array, default: () => [] },
        today: { type: String, default: "" },
    },
    emits: ["refused", "touched"],
    data() {
        return {
            // Opens on the month of the server's today, never the device's.
            month: monthOf(this.today) || "",
            outletId: null,
            sheet: null,
            busy: false,
            exporting: false,
            message: "",
            cellMessage: "",
            cell: null,
            form: { status: "", note: "" },
        };
    },
    computed: {
        thisMonth: function () {
            return monthOf(this.today);
        },
        label: function () {
            return monthLabel(this.month, i18n.global.locale.value);
        },
        detailLine: function () {
            const detail = this.cell && this.cell.detail;
            if (!detail) {
                return tr("nothing_recorded");
            }
            if (detail.source === "pin") {
                return tr("set_by_pin", { t: at(detail.time) });
            }
            if (detail.source === "auto") {
                return tr("set_by_auto");
            }

            // The day it was set as well as the time: a correction is often
            // made days after the date it is about.
            return tr("set_by_admin_on", { by: detail.by || tr("system"), d: dmy(detail.at), t: at(detail.at) });
        },
    },
    mounted() {
        this.load();
    },
    methods: {
        tr: tr,
        dmy: dmy,
        load: function () {
            this.busy = true;
            this.message = "";

            return post("admin/month", { pin: this.pin, month: this.month, outlet_id: this.outletId }).then((result) => {
                this.busy = false;
                if (result.ok) {
                    this.sheet = result.data;
                } else {
                    this.message = reasonText(result);
                    this.$emit("refused", result);
                }
            });
        },
        step: function (by) {
            this.month = monthShift(this.month, by);
            this.$emit("touched");

            return this.load();
        },
        goThisMonth: function () {
            this.month = this.thisMonth;

            return this.load();
        },
        shortWeekday: function (number) {
            // One letter from the day's own name, so Bangla gets its own.
            return (tr("weekday_" + number) || "").slice(0, 2);
        },
        /** The letter the server put in this row's cell for this day. */
        markOf: function (row, day) {
            const index = this.sheet ? this.sheet.days.findIndex((one) => one.date === day.date) : -1;

            return index < 0 ? "" : (row.cells[index] || "");
        },
        detailOf: function (row, day) {
            return (row.details || {})[day.date] || null;
        },
        /**
         * The box's look: its letter's colour, then a marker for where the
         * record came from. A ring means the admin set it by hand.
         */
        cellClass: function (row, day) {
            const base = COLOURS[this.markOf(row, day)] || COLOURS[""];
            const detail = this.detailOf(row, day);

            if (detail && detail.source === "admin") {
                return base + " ring-2 ring-inset ring-fuchsia-500 font-bold";
            }
            if (detail && detail.source === "auto") {
                return base + " italic opacity-80";
            }
            // A late shift-in: an orange ring, so fines stand out on the grid.
            if (detail && detail.late_minutes) {
                return base + " ring-2 ring-inset ring-orange-400 font-semibold";
            }

            return base + " font-semibold";
        },
        cellTitle: function (row, day) {
            const detail = this.detailOf(row, day);
            if (!detail) {
                return day.note || "";
            }
            if (detail.source === "pin") {
                return tr("set_by_pin", { t: at(detail.time) }) + (detail.late_minutes ? " — " + this.lateLine(detail) : "");
            }
            if (detail.source === "auto") {
                return tr("set_by_auto");
            }

            return tr("set_by_admin", { by: detail.by || tr("system") })
                + (detail.late_minutes ? " — " + this.lateLine(detail) : "")
                + (detail.note ? " — " + detail.note : "");
        },
        /** "Late 17 min, fine Tk 34" for a late shift-in. */
        lateLine: function (detail) {
            return tr("late_fine", { n: detail.late_minutes, f: this.taka(detail.fine || 0) });
        },
        taka: function (amount) {
            return tr("taka", { n: amount });
        },
        isFuture: function (date) {
            return !!date && !!this.today && date > this.today;
        },
        /** A day still to come takes only Leave or Clear (the server's rule). */
        choicesFor: function (date) {
            return this.isFuture(date) ? ["leave", "clear"] : ["present", "absent", "leave", "clear"];
        },
        choiceClass: function (choice) {
            if (this.form.status !== choice) {
                return "bg-gray-100 text-heading";
            }
            if (choice === "present") {
                return "bg-emerald-600 text-white";
            }
            if (choice === "absent") {
                return "bg-red-600 text-white";
            }
            if (choice === "leave") {
                return "bg-amber-500 text-white";
            }

            return "bg-gray-600 text-white";
        },
        openCell: function (row, day) {
            const detail = this.detailOf(row, day);
            this.cellMessage = "";
            this.cell = { row: row, date: day.date, detail: detail };
            this.form = { status: "", note: (detail && detail.note) || "" };
            this.$emit("touched");
        },
        save: function () {
            const cell = this.cell;
            this.busy = true;
            this.cellMessage = "";

            return post("admin/mark", {
                pin: this.pin,
                employee_id: cell.row.id,
                date: cell.date,
                status: this.form.status,
                note: this.form.note || null,
                outlet_id: this.outletId,
            }).then((result) => {
                this.busy = false;
                if (result.ok) {
                    this.sheet = result.data.month;
                    this.cell = null;
                    this.message = tr("saved");
                    this.$emit("touched");
                } else {
                    this.cellMessage = reasonText(result);
                    this.$emit("refused", result);
                }
            });
        },
        exportMonth: function () {
            this.exporting = true;
            this.message = "";

            return download(
                "admin/export",
                { pin: this.pin, month: this.month, outlet_id: this.outletId },
                "Attendance-" + this.month + ".xlsx"
            ).then((result) => {
                this.exporting = false;
                if (!result.ok) {
                    this.message = reasonText(result);
                    this.$emit("refused", result);
                }
                this.$emit("touched");
            });
        },
    },
};
</script>
