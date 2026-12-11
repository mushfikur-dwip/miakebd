<template>
    <div>
        <p v-if="message" class="mb-3 rounded-md bg-slate-100 text-heading p-2 text-sm" role="status">{{ message }}</p>

        <p v-if="employees.length === 0" class="p-4 text-sm text-gray-500">{{ tr('no_employees') }}</p>

        <ul v-else class="grid gap-2 lg:grid-cols-2">
            <li v-for="employee in employees" :key="employee.id" class="rounded-lg border p-3 border-gray-200">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="min-w-0">
                        <div class="font-semibold truncate">{{ employee.name }}</div>
                        <div class="text-xs" :class="employee.tracked ? 'text-emerald-700' : 'text-gray-500'">
                            {{ employee.tracked ? tr('on_list') : tr('not_on_list') }}
                            <span v-if="employee.tracked && employee.tracked_from" class="text-gray-500">
                                · {{ tr('tracked_from', { d: dmy(employee.tracked_from) }) }}
                            </span>
                            <span v-if="employee.tracked && employee.last_time" class="text-gray-500">
                                · {{ tr('own_time_row', { t: at(employee.last_time) }) }}
                            </span>
                        </div>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button type="button" class="db-btn py-1.5 bg-gray-100" :disabled="busy" @click="start(employee)">
                            {{ employee.tracked ? tr('change_time') : tr('add_to_list') }}
                        </button>
                        <button v-if="employee.tracked" type="button" class="db-btn py-1.5 text-white bg-red-500"
                            :disabled="busy" @click="remove(employee)">
                            {{ tr('remove_from_list') }}
                        </button>
                    </div>
                </div>

                <form v-if="editing === employee.id" class="mt-3 pt-3 border-t grid gap-2 sm:grid-cols-2" @submit.prevent="save(employee)">
                    <!-- This employee's own last time to shift in. Three
                         selects, as in Settings - never a native time input. -->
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
                    {{ tr('remove_from_list_confirm') }}
                    <span class="mt-2 flex flex-wrap gap-2">
                        <button type="button" class="db-btn py-1.5 text-white bg-red-600" :disabled="busy" @click="removeEmployee(employee)">
                            {{ tr('remove_from_list') }}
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
import { tr, at, reasonText } from "./attendanceText";
import { dmy, HOURS, MINUTES, pad2, toParts, fromParts } from "./attendanceTime";
import { post } from "./attendanceHttp";

/**
 * The Employees tab: who is on the attendance list (and so has a Shift in
 * button on the board), each with an optional last time of their own.
 *
 * Employees had PINs until 2026-12-03; the owner removed them, so this tab
 * only adds, removes and sets the time.
 */
export default {
    name: "AttendancePinsTab",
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
            // This employee's last time to shift in: "shop" follows the
            // Settings tab, "own" is the three selects.
            form: { mode: "shop", time: toParts("10:15") },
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
                mode: employee.last_time ? "own" : "shop",
                time: toParts(employee.last_time || this.shopTime),
            };
            this.$emit("touched");
        },
        stop: function () {
            this.editing = null;
            this.form = { mode: "shop", time: toParts(this.shopTime) };
        },
        /** The time the form holds: `HH:MM`, or null for the shop's own. */
        chosenTime: function () {
            return this.form.mode === "own" ? fromParts(this.form.time) : null;
        },
        /** Add (with the time) for someone not on the list, otherwise only the time. */
        requestFor: function (employee) {
            return {
                pin: this.pin,
                employee_id: employee.id,
                action: employee.tracked ? "time" : "add",
                last_time: this.chosenTime(),
            };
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
        save: function (employee) {
            const body = this.requestFor(employee);
            const said = body.action === "add" ? tr("added_to_list") : tr("time_saved");
            this.busy = true;
            this.formMessage = "";

            return post("admin/employee-pin", body).then((result) => {
                if (this.took(result, said)) {
                    this.editing = null;
                } else {
                    this.formMessage = reasonText(result);
                }
            });
        },
        removeEmployee: function (employee) {
            this.busy = true;

            return post("admin/employee-pin", {
                pin: this.pin,
                employee_id: employee.id,
                action: "remove",
            }).then((result) => {
                if (this.took(result, tr("removed_from_list"))) {
                    this.confirming = null;
                } else {
                    this.message = reasonText(result);
                }
            });
        },
    },
};
</script>
