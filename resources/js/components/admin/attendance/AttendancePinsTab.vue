<template>
    <div>
        <p v-if="message" class="mb-3 rounded-md bg-slate-100 text-heading p-2 text-sm" role="status">{{ message }}</p>

        <p v-if="employees.length === 0" class="p-4 text-sm text-gray-500">{{ tr('no_employees') }}</p>

        <ul v-else class="grid gap-2 lg:grid-cols-2">
            <li v-for="employee in employees" :key="employee.id" class="rounded-lg border p-3"
                :class="employee.locked ? 'border-red-200 bg-red-50/40' : 'border-gray-200'">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="min-w-0">
                        <div class="font-semibold truncate">{{ employee.name }}</div>
                        <div class="text-xs" :class="employee.has_pin ? 'text-emerald-700' : 'text-gray-500'">
                            {{ employee.has_pin ? tr('has_pin') : tr('no_pin') }}
                            <span v-if="employee.has_pin && employee.tracked_from" class="text-gray-500">
                                · {{ tr('tracked_from', { d: dmy(employee.tracked_from) }) }}
                            </span>
                            <span v-if="employee.has_pin && employee.last_time" class="text-gray-500">
                                · {{ tr('own_time_row', { t: at(employee.last_time) }) }}
                            </span>
                        </div>
                        <div v-if="employee.locked" class="text-xs text-red-700 font-medium mt-0.5">
                            {{ tr('locked_badge', { n: employee.minutes_left }) }}
                        </div>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button type="button" class="db-btn py-1.5 bg-gray-100" :disabled="busy" @click="start(employee)">
                            {{ employee.has_pin ? tr('change_pin') : tr('set_pin') }}
                        </button>
                        <button v-if="employee.locked" type="button" class="db-btn py-1.5 text-white bg-amber-500"
                            :disabled="busy" @click="unlock(employee)">
                            {{ tr('unlock') }}
                        </button>
                        <button v-if="employee.has_pin" type="button" class="db-btn py-1.5 text-white bg-red-500"
                            :disabled="busy" @click="remove(employee)">
                            {{ tr('remove_pin') }}
                        </button>
                    </div>
                </div>

                <!-- The PIN is on screen only while it is typed, for this one row. -->
                <form v-if="editing === employee.id" class="mt-3 pt-3 border-t grid gap-2 sm:grid-cols-2" @submit.prevent="savePin(employee)">
                    <div>
                        <label :for="'attendanceNewPin' + employee.id" class="db-field-title">{{ tr('new_pin') }}</label>
                        <AttendancePinInput :id="'attendanceNewPin' + employee.id" v-model="form.new_pin" />
                    </div>
                    <div>
                        <label :for="'attendanceConfirmPin' + employee.id" class="db-field-title">{{ tr('confirm_pin') }}</label>
                        <AttendancePinInput :id="'attendanceConfirmPin' + employee.id" v-model="form.confirm" />
                    </div>
                    <p v-if="employee.has_pin" class="sm:col-span-2 text-xs text-gray-500">{{ tr('pin_keep_help') }}</p>

                    <!-- This employee's own last time for sign-in, given beside
                         the PIN. Three selects, as in Settings - never a
                         native time input. -->
                    <div class="sm:col-span-2">
                        <label :for="'attendanceTimeMode' + employee.id" class="db-field-title">{{ tr('own_time_label') }}</label>
                        <div class="flex flex-wrap items-center gap-1.5">
                            <select :id="'attendanceTimeMode' + employee.id" v-model="form.mode" class="db-field-control w-auto">
                                <option value="shop">{{ tr('own_time_shop', { t: at(shopTime) }) }}</option>
                                <option value="own">{{ tr('own_time_own') }}</option>
                            </select>
                            <template v-if="form.mode === 'own'">
                                <select v-model.number="form.time.hour" class="db-field-control w-auto" :aria-label="tr('hour')">
                                    <option v-for="hour in HOURS" :key="hour" :value="hour">{{ hour }}</option>
                                </select>
                                <span class="font-semibold">:</span>
                                <select v-model.number="form.time.minute" class="db-field-control w-auto" :aria-label="tr('minute')">
                                    <option v-for="minute in MINUTES" :key="minute" :value="minute">{{ pad2(minute) }}</option>
                                </select>
                                <select v-model="form.time.ampm" class="db-field-control w-auto" :aria-label="tr('own_time_label')">
                                    <option value="AM">{{ tr('am') }}</option>
                                    <option value="PM">{{ tr('pm') }}</option>
                                </select>
                            </template>
                        </div>
                        <p class="mt-1 text-xs text-gray-500">{{ tr('own_time_help') }}</p>
                    </div>
                    <p v-if="formMessage" class="sm:col-span-2 rounded-md bg-red-50 text-red-700 p-2 text-sm" role="alert">{{ formMessage }}</p>
                    <div class="sm:col-span-2 flex flex-wrap gap-2">
                        <button type="submit" class="db-btn py-2 text-white bg-primary disabled:opacity-50" :disabled="busy">
                            <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
                            <span>{{ busy ? tr('saving') : tr('save') }}</span>
                        </button>
                        <button type="button" class="db-btn py-2 bg-gray-100" :disabled="busy" @click="stop">{{ tr('cancel') }}</button>
                    </div>
                </form>

                <p v-if="confirming === employee.id" class="mt-3 pt-3 border-t text-sm">
                    {{ tr('remove_pin_confirm') }}
                    <span class="mt-2 flex flex-wrap gap-2">
                        <button type="button" class="db-btn py-1.5 text-white bg-red-600" :disabled="busy" @click="removePin(employee)">
                            {{ tr('remove_pin') }}
                        </button>
                        <button type="button" class="db-btn py-1.5 bg-gray-100" :disabled="busy" @click="confirming = null">
                            {{ tr('cancel') }}
                        </button>
                    </span>
                </p>
            </li>
        </ul>
    </div>
</template>

<script>
import AttendancePinInput from "./AttendancePinInput";
import { tr, at, reasonText } from "./attendanceText";
import { dmy, HOURS, MINUTES, pad2, toParts, fromParts } from "./attendanceTime";
import { post } from "./attendanceHttp";

/**
 * The PINs tab: every employee this login may manage, with Set / Change /
 * Remove PIN and Unlock.
 *
 * A PIN the admin types for an employee is held in `form.new_pin` only while
 * the little form is open, and wiped the moment it is sent or cancelled. No
 * PIN can be read back - the server stores a bcrypt hash and never returns it.
 */
export default {
    name: "AttendancePinsTab",
    components: { AttendancePinInput },
    props: {
        pin: { type: String, required: true },
        state: { type: Object, required: true },
    },
    emits: ["state", "refused", "touched"],
    data() {
        return {
            editing: null,
            confirming: null,
            busy: false,
            message: "",
            formMessage: "",
            HOURS: HOURS,
            MINUTES: MINUTES,
            // The PIN being typed, and this employee's last time for sign-in:
            // "shop" follows the Settings tab, "own" is the three selects.
            form: { new_pin: "", confirm: "", mode: "shop", time: toParts("10:15") },
        };
    },
    computed: {
        employees: function () {
            return (this.state && this.state.employees) || [];
        },
        // The shop's general last time, which everyone without a time of
        // their own follows.
        shopTime: function () {
            return (this.state && this.state.settings && this.state.settings.last_time) || "10:15";
        },
    },
    methods: {
        tr: tr,
        at: at,
        dmy: dmy,
        pad2: pad2,
        start: function (employee) {
            this.editing = employee.id;
            this.confirming = null;
            this.formMessage = "";
            this.form = {
                new_pin: "",
                confirm: "",
                mode: employee.last_time ? "own" : "shop",
                time: toParts(employee.last_time || this.shopTime),
            };
            this.$emit("touched");
        },
        stop: function () {
            this.editing = null;
            this.form = { new_pin: "", confirm: "", mode: "shop", time: toParts(this.shopTime) };
        },
        /** The time the form holds: `HH:MM`, or null for the shop's own. */
        chosenTime: function () {
            return this.form.mode === "own" ? fromParts(this.form.time) : null;
        },
        /**
         * The request this form stands for, or null when there is nothing to
         * send. With a PIN typed, the PIN and the time are saved together;
         * with the boxes left empty only the time is, which needs the
         * employee to have a PIN already.
         */
        requestFor: function (employee) {
            const base = { pin: this.pin, employee_id: employee.id };

            if (this.form.new_pin) {
                return Object.assign(base, { action: "set", new_pin: this.form.new_pin, last_time: this.chosenTime() });
            }

            return employee.has_pin ? Object.assign(base, { action: "time", last_time: this.chosenTime() }) : null;
        },
        remove: function (employee) {
            this.editing = null;
            this.confirming = employee.id;
            this.$emit("touched");
        },
        /** Take a State answer and hand it to the admin component. */
        took: function (result, said) {
            this.busy = false;
            if (result.ok) {
                this.message = said;
                this.$emit("state", result.data);
                return true;
            }
            this.$emit("refused", result);

            return false;
        },
        savePin: function (employee) {
            if (this.form.new_pin !== this.form.confirm) {
                this.formMessage = tr("pins_differ");
                return Promise.resolve();
            }

            const body = this.requestFor(employee);
            if (!body) {
                // No PIN yet and none typed: nothing to save a time against.
                this.formMessage = reasonText({ status: 422, reason: "pin_format", data: {} });
                return Promise.resolve();
            }

            const said = body.action === "set" ? tr("pin_saved") : tr("time_saved");
            this.busy = true;
            this.formMessage = "";

            return post("admin/employee-pin", body).then((result) => {
                // The PIN is off the screen whatever happened; the time stays
                // so a refused one can be corrected.
                this.form.new_pin = "";
                this.form.confirm = "";
                if (this.took(result, said)) {
                    this.editing = null;
                } else {
                    this.formMessage = reasonText(result);
                }
            });
        },
        removePin: function (employee) {
            this.busy = true;

            return post("admin/employee-pin", {
                pin: this.pin,
                employee_id: employee.id,
                action: "remove",
            }).then((result) => {
                if (this.took(result, tr("pin_removed"))) {
                    this.confirming = null;
                } else {
                    this.message = reasonText(result);
                }
            });
        },
        unlock: function (employee) {
            this.busy = true;

            return post("admin/unlock", { pin: this.pin, employee_id: employee.id }).then((result) => {
                if (!this.took(result, tr("unlocked"))) {
                    this.message = reasonText(result);
                }
            });
        },
    },
};
</script>
