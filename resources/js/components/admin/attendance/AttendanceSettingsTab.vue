<template>
    <div class="space-y-5">
        <p v-if="message" class="rounded-md bg-slate-100 text-heading p-2 text-sm" role="status">{{ message }}</p>

        <!-- The rules -->
        <form class="rounded-lg border p-4" @submit.prevent="saveSettings">
            <h4 class="font-semibold mb-3">{{ tr('tab_settings') }}</h4>

            <fieldset class="mb-4">
                <legend class="db-field-title">{{ tr('off_days_label') }}</legend>
                <p class="text-xs text-gray-500 mb-2">{{ tr('off_days_help') }}</p>
                <div class="flex flex-wrap gap-2">
                    <label v-for="day in weekdays" :key="day" class="flex items-center gap-1.5 rounded-md border px-3 py-1.5 text-sm cursor-pointer"
                        :class="form.off_days.includes(day) ? 'border-primary bg-primary/5 text-primary' : 'border-gray-200'">
                        <input v-model="form.off_days" type="checkbox" :value="day" class="accent-primary" />
                        <span>{{ weekday(day) }}</span>
                    </label>
                </div>
            </fieldset>

            <div class="grid gap-4 sm:grid-cols-2">
                <!-- Three selects, never a native time input: custom.css
                     restyles those so the browser picker opens on any click. -->
                <div>
                    <span class="db-field-title">{{ tr('opens_at_label') }}</span>
                    <div class="flex items-center gap-1.5">
                        <select v-model.number="opens.hour" class="db-field-control w-auto" :aria-label="tr('hour')">
                            <option v-for="hour in HOURS" :key="hour" :value="hour">{{ hour }}</option>
                        </select>
                        <span class="font-semibold">:</span>
                        <select v-model.number="opens.minute" class="db-field-control w-auto" :aria-label="tr('minute')">
                            <option v-for="minute in MINUTES" :key="minute" :value="minute">{{ pad2(minute) }}</option>
                        </select>
                        <select v-model="opens.ampm" class="db-field-control w-auto" :aria-label="tr('opens_at_label')">
                            <option value="AM">{{ tr('am') }}</option>
                            <option value="PM">{{ tr('pm') }}</option>
                        </select>
                    </div>
                </div>
                <div>
                    <span class="db-field-title">{{ tr('last_time_label') }}</span>
                    <div class="flex items-center gap-1.5">
                        <select v-model.number="last.hour" class="db-field-control w-auto" :aria-label="tr('hour')">
                            <option v-for="hour in HOURS" :key="hour" :value="hour">{{ hour }}</option>
                        </select>
                        <span class="font-semibold">:</span>
                        <select v-model.number="last.minute" class="db-field-control w-auto" :aria-label="tr('minute')">
                            <option v-for="minute in MINUTES" :key="minute" :value="minute">{{ pad2(minute) }}</option>
                        </select>
                        <select v-model="last.ampm" class="db-field-control w-auto" :aria-label="tr('last_time_label')">
                            <option value="AM">{{ tr('am') }}</option>
                            <option value="PM">{{ tr('pm') }}</option>
                        </select>
                    </div>
                    <p class="mt-1 text-xs text-gray-500">{{ tr('last_time_help') }}</p>
                </div>
                <div>
                    <span class="db-field-title">{{ tr('closes_at_label') }}</span>
                    <div class="flex items-center gap-1.5">
                        <select v-model.number="closes.hour" class="db-field-control w-auto" :aria-label="tr('hour')">
                            <option v-for="hour in HOURS" :key="hour" :value="hour">{{ hour }}</option>
                        </select>
                        <span class="font-semibold">:</span>
                        <select v-model.number="closes.minute" class="db-field-control w-auto" :aria-label="tr('minute')">
                            <option v-for="minute in MINUTES" :key="minute" :value="minute">{{ pad2(minute) }}</option>
                        </select>
                        <select v-model="closes.ampm" class="db-field-control w-auto" :aria-label="tr('closes_at_label')">
                            <option value="AM">{{ tr('am') }}</option>
                            <option value="PM">{{ tr('pm') }}</option>
                        </select>
                    </div>
                    <p class="mt-1 text-xs text-gray-500">{{ tr('closes_at_help') }}</p>
                </div>
                <div>
                    <label for="attendanceMaxTries" class="db-field-title">{{ tr('max_tries_label') }}</label>
                    <select id="attendanceMaxTries" v-model.number="form.max_tries" class="db-field-control">
                        <option v-for="n in 10" :key="n" :value="n">{{ n }}</option>
                    </select>
                </div>
                <div>
                    <label for="attendanceLockMinutes" class="db-field-title">{{ tr('lock_minutes_label') }}</label>
                    <input id="attendanceLockMinutes" v-model.number="form.lock_minutes" type="number" min="1" max="1440"
                        class="db-field-control" />
                </div>
                <div>
                    <label for="attendanceFinePerMinute" class="db-field-title">{{ tr('fine_per_minute_label') }}</label>
                    <input id="attendanceFinePerMinute" v-model.number="form.fine_per_minute" type="number" min="0" max="1000"
                        class="db-field-control" />
                    <p class="mt-1 text-xs text-gray-500">{{ tr('fine_per_minute_help') }}</p>
                </div>
            </div>

            <label class="mt-4 flex items-start gap-2 text-sm cursor-pointer">
                <input v-model="form.devices_only" type="checkbox" class="mt-1 accent-primary" />
                <span>
                    <span class="font-medium block">{{ tr('devices_only_label') }}</span>
                    <span class="text-xs text-gray-500">{{ tr('devices_only_help') }}</span>
                </span>
            </label>

            <label class="mt-3 flex items-start gap-2 text-sm cursor-pointer">
                <input v-model="form.telegram_sign_in" type="checkbox" class="mt-1 accent-primary" />
                <span>
                    <span class="font-medium block">{{ tr('telegram_sign_in_label') }}</span>
                    <span class="text-xs text-gray-500">{{ tr('telegram_sign_in_help') }}</span>
                </span>
            </label>

            <p v-if="settingsMessage" class="mt-3 rounded-md bg-red-50 text-red-700 p-2 text-sm" role="alert">{{ settingsMessage }}</p>

            <button type="submit" class="db-btn py-2 mt-4 text-white bg-primary disabled:opacity-50" :disabled="busy">
                <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
                <span>{{ busy ? tr('saving') : tr('save_settings') }}</span>
            </button>
        </form>

        <!-- Approved devices -->
        <div class="rounded-lg border p-4">
            <h4 class="font-semibold mb-1">{{ tr('devices_title') }}</h4>
            <ul v-if="devices.length" class="divide-y text-sm mb-3">
                <li v-for="device in devices" :key="device.id" class="py-2 flex flex-wrap items-center justify-between gap-2">
                    <div class="min-w-0">
                        <span class="font-medium">{{ device.name }}</span>
                        <span v-if="device.current" class="ml-1 rounded bg-emerald-100 text-emerald-700 px-1.5 py-0.5 text-[10px]">
                            {{ tr('this_device') }}
                        </span>
                        <span class="block text-xs text-gray-500">
                            {{ tr('approved_by', { by: device.approved_by || tr('system') }) }} ·
                            {{ device.last_used_at ? tr('last_used', { t: stamp(device.last_used_at) }) : tr('never_used') }}
                        </span>
                    </div>
                    <button type="button" class="db-btn py-1.5 text-white bg-red-500" :disabled="busy" @click="removeDevice(device)">
                        {{ tr('remove') }}
                    </button>
                </li>
            </ul>
            <p v-else class="text-sm text-gray-500 mb-3">{{ tr('no_devices') }}</p>

            <form class="flex flex-wrap items-end gap-2" @submit.prevent="approveDevice">
                <div class="flex-1 min-w-[180px]">
                    <label for="attendanceDeviceName" class="db-field-title">{{ tr('device_name') }}</label>
                    <input id="attendanceDeviceName" v-model="deviceName" type="text" maxlength="80"
                        :placeholder="tr('device_name_placeholder')" class="db-field-control" />
                </div>
                <button type="submit" class="db-btn py-2 text-white bg-primary disabled:opacity-50" :disabled="busy || !deviceName">
                    {{ tr('approve_device') }}
                </button>
            </form>
        </div>

        <!-- Special days -->
        <div class="rounded-lg border p-4">
            <h4 class="font-semibold mb-1">{{ tr('special_days_title') }}</h4>
            <p class="text-xs text-gray-500 mb-3">{{ tr('special_days_help') }}</p>

            <ul v-if="specialDays.length" class="divide-y text-sm mb-3">
                <li v-for="day in specialDays" :key="day.date" class="py-2 flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <span class="font-medium">{{ dmy(day.date) }}</span>
                        <span class="ml-2 rounded px-1.5 py-0.5 text-[11px]"
                            :class="day.kind === 'closed' ? 'bg-sky-100 text-sky-700' : 'bg-emerald-100 text-emerald-700'">
                            {{ day.kind === 'closed' ? tr('kind_closed') : tr('kind_working') }}
                        </span>
                        <span v-if="day.note" class="block text-xs text-gray-500">{{ day.note }}</span>
                    </div>
                    <button type="button" class="db-btn py-1.5 bg-gray-100" :disabled="busy" @click="clearDay(day)">
                        {{ tr('remove') }}
                    </button>
                </li>
            </ul>
            <p v-else class="text-sm text-gray-500 mb-3">{{ tr('no_special_days') }}</p>

            <form class="grid gap-2 sm:grid-cols-4 items-end" @submit.prevent="saveDay">
                <div>
                    <span class="db-field-title">{{ tr('date') }}</span>
                    <!-- The vuepic picker with the truthy utc="false" string: a
                         Date would reach PHP as an unparseable 1970-01-01. -->
                    <Datepicker v-model="special.picked" hideInputIcon autoApply :enableTimePicker="false"
                        :clearable="false" format="dd-MM-yyyy" utc="false" />
                </div>
                <div>
                    <label for="attendanceDayKind" class="db-field-title">{{ tr('kind') }}</label>
                    <select id="attendanceDayKind" v-model="special.kind" class="db-field-control">
                        <option value="closed">{{ tr('kind_closed') }}</option>
                        <option value="working">{{ tr('kind_working') }}</option>
                        <option value="">{{ tr('kind_normal') }}</option>
                    </select>
                </div>
                <div>
                    <label for="attendanceDayNote" class="db-field-title">{{ tr('note') }}</label>
                    <input id="attendanceDayNote" v-model="special.note" type="text" maxlength="255" class="db-field-control" />
                </div>
                <button type="submit" class="db-btn py-2 text-white bg-primary disabled:opacity-50" :disabled="busy || !special.picked">
                    {{ tr('save_day') }}
                </button>
            </form>

            <!-- Making a date that is already past a working day writes an
                 absence for everybody, so it is asked about first. -->
            <div v-if="warning" class="mt-3 rounded-md bg-amber-50 text-amber-900 p-3 text-sm">
                <p class="flex items-start gap-2">
                    <i class="fa-solid fa-triangle-exclamation mt-0.5" aria-hidden="true"></i>
                    <span>{{ warning }}</span>
                </p>
                <span class="mt-2 flex flex-wrap gap-2">
                    <button type="button" class="db-btn py-1.5 text-white bg-amber-600" :disabled="busy" @click="sendDay(true)">
                        {{ tr('yes_save') }}
                    </button>
                    <button type="button" class="db-btn py-1.5 bg-white" :disabled="busy" @click="warning = ''">{{ tr('cancel') }}</button>
                </span>
            </div>
        </div>

        <!-- The admin PIN itself -->
        <form class="rounded-lg border p-4" @submit.prevent="changePin">
            <h4 class="font-semibold mb-3">{{ tr('change_admin_pin') }}</h4>
            <div class="grid gap-2 sm:grid-cols-2">
                <div>
                    <label for="attendanceNewAdminPin" class="db-field-title">{{ tr('new_pin') }}</label>
                    <AttendancePinInput id="attendanceNewAdminPin" v-model="pinForm.new_pin" />
                </div>
                <div>
                    <label for="attendanceConfirmAdminPin" class="db-field-title">{{ tr('confirm_pin') }}</label>
                    <AttendancePinInput id="attendanceConfirmAdminPin" v-model="pinForm.confirm" />
                </div>
            </div>
            <p v-if="pinMessage" class="mt-3 rounded-md bg-red-50 text-red-700 p-2 text-sm" role="alert">{{ pinMessage }}</p>
            <p class="mt-2 text-xs text-gray-500">{{ tr('forgot_pin_help') }}</p>
            <button type="submit" class="db-btn py-2 mt-3 text-white bg-primary disabled:opacity-50" :disabled="busy">
                {{ tr('change_admin_pin') }}
            </button>
        </form>
    </div>
</template>

<script>
import Datepicker from "@vuepic/vue-datepicker";
import "@vuepic/vue-datepicker/dist/main.css";
import AttendancePinInput from "./AttendancePinInput";
import { tr, at, weekday, reasonText } from "./attendanceText";
import { HOURS, MINUTES, pad2, toParts, fromParts, ymd, parseYmd, dmy } from "./attendanceTime";
import { post } from "./attendanceHttp";

const WEEKDAYS = [1, 2, 3, 4, 5, 6, 7];

/** The rules form as the server's State holds it. */
function readRules(state) {
    const settings = (state && state.settings) || {};

    return {
        form: {
            off_days: [].concat(settings.off_days || []),
            max_tries: settings.max_tries || 2,
            lock_minutes: settings.lock_minutes || 15,
            devices_only: !!settings.devices_only,
            // On unless the shop turned it off (and on for a server that
            // does not send it yet).
            telegram_sign_in: settings.telegram_sign_in !== false,
            // Taka per late minute; 0 is a real answer (no fine).
            fine_per_minute: settings.fine_per_minute ?? 2,
        },
        opens: toParts(settings.opens_at || "06:00"),
        last: toParts(settings.last_time || "10:15"),
        // When shift-in shuts; late (fined) between the last time and this.
        closes: toParts(settings.closes_at || "12:30"),
    };
}

/**
 * The Settings tab: the weekly rule, the two times of day, the try and lock
 * numbers, the approved-devices switch and list, special days, and the admin
 * PIN itself.
 *
 * Times of day are three selects (hour, minute, AM/PM) converted to and from
 * the `H:i` the server validates; dates use the vuepic picker. No native date
 * or time input: this project's custom.css restyles them, so the browser's own
 * calendar opens on every click.
 */
export default {
    name: "AttendanceSettingsTab",
    components: { Datepicker, AttendancePinInput },
    props: {
        pin: { type: String, required: true },
        state: { type: Object, required: true },
        today: { type: String, default: "" },
    },
    emits: ["state", "refused", "touched", "pin-changed"],
    data() {
        const stored = readRules(this.state);

        return {
            HOURS: HOURS,
            MINUTES: MINUTES,
            weekdays: WEEKDAYS,
            form: stored.form,
            opens: stored.opens,
            last: stored.last,
            closes: stored.closes,
            special: { picked: null, kind: "closed", note: "" },
            deviceName: "",
            pinForm: { new_pin: "", confirm: "" },
            warning: "",
            busy: false,
            message: "",
            settingsMessage: "",
            pinMessage: "",
        };
    },
    computed: {
        devices: function () {
            return (this.state && this.state.devices) || [];
        },
        specialDays: function () {
            return (this.state && this.state.special_days) || [];
        },
        // The stored rules as one string: it changes only when the rules do.
        rulesKey: function () {
            return JSON.stringify((this.state && this.state.settings) || {});
        },
    },
    methods: {
        tr: tr,
        dmy: dmy,
        pad2: pad2,
        weekday: weekday,
        /** A `Y-m-d H:i:s` stamp as the page shows it: dd-mm-yyyy 9:05 AM. */
        stamp: function (value) {
            return value ? dmy(value) + " " + at(value) : "";
        },
        took: function (result, said, where = "message") {
            this.busy = false;
            if (result.ok) {
                this[where] = "";
                this.message = said;
                this.$emit("state", result.data);
                this.$emit("touched");
                return true;
            }
            this[where] = reasonText(result);
            this.$emit("refused", result);

            return false;
        },
        saveSettings: function () {
            this.busy = true;
            this.settingsMessage = "";

            return post("admin/settings", {
                pin: this.pin,
                off_days: this.form.off_days.slice().sort(),
                opens_at: fromParts(this.opens),
                last_time: fromParts(this.last),
                closes_at: fromParts(this.closes),
                max_tries: this.form.max_tries,
                lock_minutes: this.form.lock_minutes,
                devices_only: this.form.devices_only,
                telegram_sign_in: this.form.telegram_sign_in,
                fine_per_minute: this.form.fine_per_minute,
            }).then((result) => this.took(result, tr("settings_saved"), "settingsMessage"));
        },
        /**
         * A date that has already gone by, becoming a working day, gives every
         * tracked employee an Absent for it. Worth asking about first.
         */
        needsWarning: function (date, kind) {
            return kind === "working" && !!date && !!this.today && date < this.today;
        },
        saveDay: function () {
            const date = ymd(this.special.picked);
            if (this.needsWarning(date, this.special.kind)) {
                this.warning = tr("warn_working_past", { d: dmy(date) });
                return Promise.resolve();
            }

            return this.sendDay(false);
        },
        sendDay: function (confirmed) {
            const date = ymd(this.special.picked);
            this.warning = confirmed ? "" : this.warning;
            this.busy = true;

            return post("admin/day", {
                pin: this.pin,
                date: date,
                kind: this.special.kind || null,
                note: this.special.note || null,
            }).then((result) => {
                this.warning = "";
                if (this.took(result, tr("saved"))) {
                    this.special = { picked: null, kind: "closed", note: "" };
                }
            });
        },
        clearDay: function (day) {
            this.busy = true;

            return post("admin/day", { pin: this.pin, date: day.date, kind: null, note: null })
                .then((result) => this.took(result, tr("saved")));
        },
        approveDevice: function () {
            this.busy = true;

            return post("admin/device", { pin: this.pin, name: this.deviceName }).then((result) => {
                if (this.took(result, tr("saved"))) {
                    this.deviceName = "";
                }
            });
        },
        removeDevice: function (device) {
            this.busy = true;

            return post("admin/device/remove", { pin: this.pin, device_id: device.id })
                .then((result) => this.took(result, tr("saved")));
        },
        /**
         * Changing the admin PIN. The current one is already in `pin` - the
         * server checks it on this request like any other - so it is not asked
         * for twice.
         */
        changePin: function () {
            if (this.pinForm.new_pin !== this.pinForm.confirm) {
                this.pinMessage = tr("pins_differ");
                return Promise.resolve();
            }

            const newPin = this.pinForm.new_pin;
            this.busy = true;
            this.pinMessage = "";

            return post("admin/pin", { pin: this.pin, new_pin: newPin }).then((result) => {
                this.busy = false;
                this.pinForm = { new_pin: "", confirm: "" };
                if (result.ok) {
                    // The PIN held in memory is the old one now, so the area
                    // shuts and the new PIN is typed on the gate.
                    this.$emit("pin-changed");
                } else {
                    this.pinMessage = reasonText(result);
                    this.$emit("refused", result);
                }
            });
        },
    },
    watch: {
        // Only when the stored rules themselves change. Every answer on this
        // tab brings a whole State back, and re-reading the form on each one
        // threw away a rule that was typed but not saved yet whenever a device
        // or a special day was saved first.
        rulesKey: function () {
            const stored = readRules(this.state);
            this.form = stored.form;
            this.opens = stored.opens;
            this.last = stored.last;
            this.closes = stored.closes;
        },
    },
};
</script>
