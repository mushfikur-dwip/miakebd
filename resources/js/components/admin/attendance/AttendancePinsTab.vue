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
                        <label class="db-field-title">{{ tr('new_pin') }}</label>
                        <input v-model="form.new_pin" type="password" inputmode="numeric" autocomplete="new-password"
                            maxlength="8" class="db-field-control" />
                    </div>
                    <div>
                        <label class="db-field-title">{{ tr('confirm_pin') }}</label>
                        <input v-model="form.confirm" type="password" inputmode="numeric" autocomplete="new-password"
                            maxlength="8" class="db-field-control" />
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
import { tr, reasonText } from "./attendanceText";
import { dmy } from "./attendanceTime";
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
            form: { new_pin: "", confirm: "" },
        };
    },
    computed: {
        employees: function () {
            return (this.state && this.state.employees) || [];
        },
    },
    methods: {
        tr: tr,
        dmy: dmy,
        start: function (employee) {
            this.editing = employee.id;
            this.confirming = null;
            this.formMessage = "";
            this.form = { new_pin: "", confirm: "" };
            this.$emit("touched");
        },
        stop: function () {
            this.editing = null;
            this.form = { new_pin: "", confirm: "" };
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

            const newPin = this.form.new_pin;
            this.busy = true;
            this.formMessage = "";

            return post("admin/employee-pin", {
                pin: this.pin,
                employee_id: employee.id,
                action: "set",
                new_pin: newPin,
            }).then((result) => {
                // Off the screen whatever happened.
                this.form = { new_pin: "", confirm: "" };
                if (this.took(result, tr("pin_saved"))) {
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
