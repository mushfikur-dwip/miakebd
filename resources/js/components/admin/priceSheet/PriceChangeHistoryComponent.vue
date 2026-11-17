<template>
    <div class="db-card mt-6" id="priceChangeHistory">
        <div class="db-card-header border-none">
            <h3 class="db-card-title">
                <i class="fa-solid fa-clock-rotate-left text-gray-400" aria-hidden="true"></i>
                {{ $t('price_sheet.history_title') }}
            </h3>
        </div>

        <!-- The till loads its prices when its page opens, so a till that was
             already open goes on selling at the old ones. -->
        <p class="px-4 sm:px-5 pb-3 text-xs text-gray-500">
            <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
            {{ $t('price_sheet.pos_reload_hint') }}
        </p>

        <p v-if="changes.length === 0" class="px-4 sm:px-5 pb-5 text-sm text-gray-500">{{ $t('price_sheet.history_empty') }}</p>

        <ul v-else class="px-4 sm:px-5 pb-5 flex flex-col gap-2">
            <li v-for="change in changes" :key="change.id"
                class="price-change-line rounded-lg border border-[#EFF0F6] px-4 py-3 flex flex-wrap items-center gap-x-4 gap-y-2"
                :class="change.undone ? 'bg-gray-50 text-gray-400' : 'bg-white'">
                <span class="inline-flex items-center justify-center w-8 h-8 rounded-full flex-shrink-0"
                    :class="change.undone ? 'bg-gray-200 text-gray-500' : (change.direction === 'increase' ? 'bg-emerald-100 text-emerald-700' : 'bg-rose-100 text-rose-700')">
                    <i class="fa-solid" :class="change.direction === 'increase' ? 'fa-arrow-up' : 'fa-arrow-down'" aria-hidden="true"></i>
                </span>

                <div class="min-w-0 flex-1">
                    <p class="text-sm font-semibold" :class="change.undone ? 'line-through' : 'text-heading'">{{ line(change) }}</p>
                    <p class="text-xs text-gray-500">
                        {{ change.at }}<span v-if="change.by"> · {{ change.by }}</span>
                        · {{ $t('price_sheet.history_counts', { count: change.changed }) }}
                    </p>
                    <p v-if="change.undone" class="text-xs text-gray-500">
                        {{ $t('price_sheet.undone', { date: change.undone_at, restored: change.restored, left: change.left_alone }) }}
                    </p>
                </div>

                <!-- Only the newest change that still stands can be undone:
                     an older one is put back after it, in order. -->
                <template v-if="change.can_undo">
                    <div v-if="confirming === change.id" class="flex flex-wrap items-center gap-2">
                        <span class="text-sm">{{ $t('price_sheet.undo_confirm') }}</span>
                        <button type="button" class="price-undo-yes db-btn-outline danger" :disabled="busy" @click="undo(change)">
                            {{ $t('price_sheet.undo_yes') }}
                        </button>
                        <button type="button" class="price-undo-no db-btn-outline" :disabled="busy" @click="cancelUndo">
                            {{ $t('price_sheet.undo_no') }}
                        </button>
                    </div>
                    <button v-else type="button" class="price-undo db-btn-outline" @click="askUndo(change)">
                        <i class="fa-solid fa-rotate-left" aria-hidden="true"></i>
                        <span>{{ $t('price_sheet.undo') }}</span>
                    </button>
                </template>
            </li>
        </ul>
    </div>
</template>

<script>
import appService from "../../../services/appService";
import alertService from "../../../services/alertService";

// The record of every one-click price change, newest first, under the Price
// Sheet. "Decrease 10%" does not undo "increase 10%" (550 -> 605 -> 545), so
// the way back is Undo here, which puts every price back exactly.
export default {
    name: "PriceChangeHistoryComponent",
    props: {
        // Bumped by the page after a change, to read the list again.
        reload: {
            type: Number,
            default: 0,
        },
    },
    emits: ["undone"],
    data() {
        return {
            // The change whose Undo was pressed and is waiting for a yes.
            confirming: null,
            busy: false,
        };
    },
    computed: {
        changes: function () {
            return this.$store.getters["priceSheet/history"];
        },
        setting: function () {
            return this.$store.getters["frontendSetting/lists"];
        },
    },
    watch: {
        reload: function () {
            this.load();
        },
    },
    mounted() {
        this.load();
    },
    methods: {
        load: function () {
            return this.$store.dispatch("priceSheet/history").then().catch(() => {});
        },
        // "Increased 10% · all products"
        line: function (change) {
            const amount = change.mode === "percent"
                ? change.amount + "%"
                : appService.currencyFormat(
                    change.amount,
                    this.setting.site_digit_after_decimal_point,
                    this.setting.site_default_currency_symbol,
                    this.setting.site_currency_position
                );
            const verb = this.$t(change.direction === "increase" ? "price_sheet.history_increase" : "price_sheet.history_decrease");
            let scope = this.$t("price_sheet.history_scope_all");

            if (change.scope === "category") {
                scope = this.$t("price_sheet.history_scope_category", { name: change.scope_name });
            } else if (change.scope === "brand") {
                scope = this.$t("price_sheet.history_scope_brand", { name: change.scope_name });
            }

            return verb + " " + amount + " · " + scope;
        },
        // "1565 prices put back." - and, only when some were edited by hand
        // since and so left alone, how many.
        undoneMessage: function (result) {
            const message = this.$t("price_sheet.undone_done", { restored: result.restored });

            return result.left_alone > 0
                ? message + " " + this.$t("price_sheet.undone_left", { left: result.left_alone })
                : message;
        },
        askUndo: function (change) {
            this.confirming = change.id;
        },
        cancelUndo: function () {
            this.confirming = null;
        },
        undo: function (change) {
            this.busy = true;

            this.$store
                .dispatch("priceSheet/undo", change.id)
                .then((res) => {
                    this.busy = false;
                    this.confirming = null;
                    alertService.success(this.undoneMessage(res.data.data));
                    this.$emit("undone", res.data.data);
                    this.load();
                })
                .catch((err) => {
                    this.busy = false;
                    this.confirming = null;
                    alertService.downloadError(err);
                    this.load();
                });
        },
    },
};
</script>
