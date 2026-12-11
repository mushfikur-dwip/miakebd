<template>
    <div>
        <div class="flex flex-wrap items-end gap-2 mb-3">
            <div>
                <label for="attendanceHistoryEmployee" class="db-field-title">{{ tr('employee') }}</label>
                <select id="attendanceHistoryEmployee" v-model="employeeId" class="db-field-control w-auto" @change="reload">
                    <option :value="null">{{ tr('all_employees') }}</option>
                    <option v-for="employee in employees" :key="employee.id" :value="employee.id">{{ employee.name }}</option>
                </select>
            </div>
            <label class="flex items-center gap-2 text-sm cursor-pointer pb-2">
                <input v-model="wrongOnly" type="checkbox" class="accent-primary" @change="reload" />
                <span>{{ tr('wrong_only') }}</span>
            </label>
        </div>

        <p v-if="message" class="mb-3 rounded-md bg-red-50 text-red-700 p-2 text-sm" role="alert">{{ message }}</p>

        <div class="db-table-responsive border rounded-md">
            <table class="db-table">
                <thead class="db-table-head border-t-0">
                    <tr class="db-table-head-tr">
                        <th class="db-table-head-th">{{ tr('when') }}</th>
                        <th class="db-table-head-th">{{ tr('what') }}</th>
                        <th class="db-table-head-th">{{ tr('employee') }}</th>
                        <th class="db-table-head-th">{{ tr('who') }}</th>
                        <th class="db-table-head-th">{{ tr('details') }}</th>
                    </tr>
                </thead>
                <tbody class="db-table-body">
                    <tr v-for="event in events" :key="event.id" class="db-table-body-tr">
                        <td class="db-table-body-td whitespace-nowrap">
                            <span class="block">{{ dmy(event.at) }}</span>
                            <span class="block text-xs text-gray-500">{{ at(event.at) }}</span>
                        </td>
                        <td class="db-table-body-td whitespace-nowrap" :class="actionClass(event.action)">
                            {{ actionName(event.action) }}
                        </td>
                        <td class="db-table-body-td">{{ event.employee || '-' }}</td>
                        <td class="db-table-body-td">
                            <span class="block">{{ event.actor || tr('system') }}</span>
                            <span v-if="event.device" class="block text-xs text-gray-500">{{ event.device }}</span>
                        </td>
                        <td class="db-table-body-td text-xs text-gray-600">{{ detailsText(event) }}</td>
                    </tr>
                    <tr v-if="events.length === 0" class="db-table-body-tr">
                        <td class="db-table-body-td text-center text-gray-500" colspan="5">{{ tr('no_events') }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="hasMore" class="mt-3 text-center">
            <button type="button" class="db-btn py-2 bg-gray-100" :disabled="busy" @click="more">{{ tr('load_more') }}</button>
        </div>
    </div>
</template>

<script>
import { tr, at, weekday, stateName, reasonText } from "./attendanceText";
import { dmy } from "./attendanceTime";
import { post } from "./attendanceHttp";

/**
 * The History tab: every change and every wrong try, newest first, with
 * filters for one employee and for wrong tries only.
 *
 * The server never writes a PIN into an event, so nothing here can leak one.
 * `details` is a small object whose shape depends on the action; it is put
 * into words rather than printed as JSON.
 */
export default {
    name: "AttendanceHistoryTab",
    props: {
        pin: { type: String, required: true },
        state: { type: Object, required: true },
    },
    emits: ["refused", "touched"],
    data() {
        return {
            events: [],
            page: 1,
            hasMore: false,
            employeeId: null,
            wrongOnly: false,
            busy: false,
            message: "",
        };
    },
    computed: {
        employees: function () {
            return (this.state && this.state.employees) || [];
        },
    },
    mounted() {
        this.reload();
    },
    methods: {
        tr: tr,
        at: at,
        dmy: dmy,
        reload: function () {
            this.page = 1;
            this.events = [];
            this.$emit("touched");

            return this.load();
        },
        more: function () {
            this.page = this.page + 1;
            this.$emit("touched");

            return this.load();
        },
        load: function () {
            this.busy = true;
            this.message = "";

            return post("admin/history", {
                pin: this.pin,
                page: this.page,
                employee_id: this.employeeId,
                wrong_only: this.wrongOnly,
            }).then((result) => {
                this.busy = false;
                if (result.ok) {
                    this.events = this.page > 1 ? this.events.concat(result.data.events) : result.data.events;
                    this.hasMore = !!result.data.has_more;
                } else {
                    this.message = reasonText(result);
                    this.$emit("refused", result);
                }
            });
        },
        actionName: function (action) {
            return tr("action_" + action);
        },
        actionClass: function (action) {
            if (action === "wrong_pin" || action === "admin_wrong_pin" || action === "locked" || action === "admin_locked") {
                return "text-red-700 font-medium";
            }
            if (action === "sign_in") {
                return "text-emerald-700";
            }

            return "";
        },
        /** `details` in words, one action at a time; never raw JSON. */
        detailsText: function (event) {
            const details = event.details || {};
            const action = event.action;

            if (action === "sign_in") {
                return at(details.time);
            }
            if (action === "mark") {
                const from = details.from ? stateName(details.from) : tr("nothing_recorded");
                const line = dmy(details.date) + ": " + from + " → " + stateName(details.to);

                return details.note ? line + " (" + details.note + ")" : line;
            }
            if (action === "clear") {
                return dmy(details.date) + ": " + (details.from ? stateName(details.from) : "");
            }
            if (action === "wrong_pin" || action === "admin_wrong_pin") {
                return Number(details.tries_left) === 1 ? tr("tries_left_one") : tr("tries_left", { n: details.tries_left });
            }
            if (action === "locked" || action === "admin_locked") {
                return tr("locked_badge", { n: details.minutes });
            }
            if (action === "special_day") {
                const kind = details.kind === "closed" ? tr("kind_closed")
                    : (details.kind === "working" ? tr("kind_working") : tr("kind_normal"));

                return dmy(details.date) + ": " + kind + (details.note ? " (" + details.note + ")" : "");
            }
            if (action === "time_set") {
                // One employee's own last time; no time means the shop's.
                const show = (value) => (value ? at(value) : tr("shop_time"));

                return show(details.from) + " → " + show(details.to);
            }
            if (action === "settings_changed") {
                return this.settingsLine(details);
            }
            if (action === "device_approved" || action === "device_removed") {
                return details.name || "";
            }

            return "";
        },
        /** Only the keys that changed, each as "label: old → new". */
        settingsLine: function (details) {
            const from = details.from || {};
            const to = details.to || {};

            return Object.keys(to).map((key) => {
                return this.settingLabel(key) + ": " + this.settingValue(key, from[key]) + " → " + this.settingValue(key, to[key]);
            }).join(", ");
        },
        settingLabel: function (key) {
            const labels = {
                off_days: "off_days_label",
                opens_at: "opens_at_label",
                last_time: "last_time_label",
                max_tries: "max_tries_label",
                lock_minutes: "lock_minutes_label",
                devices_only: "devices_only_label",
                telegram_sign_in: "telegram_sign_in_label",
            };

            return labels[key] ? tr(labels[key]) : key;
        },
        settingValue: function (key, value) {
            if (value === undefined || value === null) {
                return "-";
            }
            if (key === "off_days") {
                return [].concat(value).map((day) => weekday(day)).join(", ") || "-";
            }
            if (key === "opens_at" || key === "last_time") {
                return at(value);
            }
            if (key === "devices_only" || key === "telegram_sign_in") {
                return value ? tr("switch_on") : tr("switch_off");
            }

            return String(value);
        },
    },
};
</script>
