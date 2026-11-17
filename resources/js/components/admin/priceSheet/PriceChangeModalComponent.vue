<template>
    <div id="priceChangeModal" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50" @click.self="close">
        <div class="bg-white rounded-2xl shadow-xl w-full max-w-xl mx-4 overflow-hidden max-h-[92vh] overflow-y-auto"
            role="dialog" aria-modal="true" aria-labelledby="priceChangeTitle">
            <div class="p-5 border-b border-gray-200 flex items-center justify-between gap-4">
                <h3 id="priceChangeTitle" class="text-xl font-bold">
                    {{ form.direction === 'increase' ? $t('price_sheet.change_title_increase') : $t('price_sheet.change_title_decrease') }}
                </h3>
                <button type="button" @click="close" class="text-gray-400 hover:text-gray-600" :aria-label="$t('button.close')">
                    <i class="lab lab-line-cross lab-font-size-22"></i>
                </button>
            </div>

            <form @submit.prevent="apply" class="p-5 flex flex-col gap-5">
                <!-- Up or down: the dialog opens on the button that was
                     pressed, and can still be turned round here. -->
                <div class="grid grid-cols-2 gap-2" role="group" :aria-label="$t('price_sheet.direction')">
                    <button type="button" id="priceChangeUp" @click="form.direction = 'increase'"
                        class="h-11 rounded-lg border text-sm font-semibold transition"
                        :class="form.direction === 'increase' ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-gray-200 bg-white text-gray-700'">
                        <i class="fa-solid fa-arrow-up" aria-hidden="true"></i>
                        {{ $t('price_sheet.increase') }}
                    </button>
                    <button type="button" id="priceChangeDown" @click="form.direction = 'decrease'"
                        class="h-11 rounded-lg border text-sm font-semibold transition"
                        :class="form.direction === 'decrease' ? 'border-rose-600 bg-rose-600 text-white' : 'border-gray-200 bg-white text-gray-700'">
                        <i class="fa-solid fa-arrow-down" aria-hidden="true"></i>
                        {{ $t('price_sheet.decrease') }}
                    </button>
                </div>

                <div>
                    <label for="priceChangeAmount" class="text-sm font-medium mb-2 block">{{ $t('price_sheet.amount') }}</label>
                    <div class="flex gap-2">
                        <input id="priceChangeAmount" ref="amount" v-model="form.amount" type="text" inputmode="decimal"
                            autocomplete="off" placeholder="0"
                            class="flex-1 min-w-0 h-11 px-4 rounded-lg border border-gray-200 text-lg font-semibold outline-none focus:border-primary" />
                        <div class="grid grid-cols-2 gap-1 p-1 rounded-lg bg-gray-100" role="group" :aria-label="$t('price_sheet.amount')">
                            <button type="button" id="priceChangePercent" @click="form.mode = 'percent'"
                                class="px-4 rounded-md text-sm font-semibold whitespace-nowrap transition"
                                :class="form.mode === 'percent' ? 'bg-white shadow text-heading' : 'text-gray-500'">
                                {{ $t('price_sheet.percent') }}
                            </button>
                            <button type="button" id="priceChangeTaka" @click="form.mode = 'fixed'"
                                class="px-4 rounded-md text-sm font-semibold whitespace-nowrap transition"
                                :class="form.mode === 'fixed' ? 'bg-white shadow text-heading' : 'text-gray-500'">
                                {{ $t('price_sheet.taka') }}
                            </button>
                        </div>
                    </div>
                    <small v-if="amount > limit" class="block mt-1 text-xs text-red-600">
                        {{ $t('price_sheet.amount_too_big', { limit: limit }) }}
                    </small>
                </div>

                <div class="grid sm:grid-cols-2 gap-4">
                    <div>
                        <label for="priceChangeScope" class="text-sm font-medium mb-2 block">{{ $t('price_sheet.which_products') }}</label>
                        <div class="db-field-down-arrow">
                            <select id="priceChangeScope" :value="form.scope" @change="setScope($event.target.value)"
                                class="db-card-filter-select w-full">
                                <option value="all">{{ $t('price_sheet.scope_all') }}</option>
                                <option value="category">{{ $t('price_sheet.scope_category') }}</option>
                                <option value="brand">{{ $t('price_sheet.scope_brand') }}</option>
                            </select>
                        </div>
                    </div>
                    <div>
                        <label for="priceChangeRound" class="text-sm font-medium mb-2 block">{{ $t('price_sheet.round_to') }}</label>
                        <div class="db-field-down-arrow">
                            <select id="priceChangeRound" v-model.number="form.round_to" class="db-card-filter-select w-full">
                                <option :value="1">{{ $t('price_sheet.round_1') }}</option>
                                <option :value="5">{{ $t('price_sheet.round_5') }}</option>
                                <option :value="10">{{ $t('price_sheet.round_10') }}</option>
                            </select>
                        </div>
                    </div>
                </div>

                <div v-if="form.scope !== 'all'">
                    <label for="priceChangeScopeId" class="text-sm font-medium mb-2 block">
                        {{ form.scope === 'category' ? $t('price_sheet.choose_category') : $t('price_sheet.choose_brand') }}
                    </label>
                    <div class="db-field-down-arrow">
                        <select id="priceChangeScopeId" v-model="form.scope_id" class="db-card-filter-select w-full">
                            <option :value="null">--</option>
                            <template v-if="form.scope === 'category'">
                                <option v-for="category in options.categories" :key="'c' + category.id" :value="category.id">{{ category.label }}</option>
                            </template>
                            <template v-else>
                                <option v-for="brand in options.brands" :key="'b' + brand.id" :value="brand.id">{{ brand.name }}</option>
                            </template>
                        </select>
                    </div>
                </div>

                <label class="flex items-start gap-2 text-sm cursor-pointer">
                    <input id="priceChangeMoveSpecial" type="checkbox" v-model="form.move_special" class="mt-1" />
                    <span>
                        {{ $t('price_sheet.move_special') }}
                        <small class="block text-xs text-gray-500">{{ $t('price_sheet.move_special_hint') }}</small>
                    </span>
                </label>

                <!-- What will change, before anything does. The button below
                     stays off until this is for the figures now in the form. -->
                <div id="priceChangePreview" class="rounded-lg border border-[#EFF0F6] bg-[#F7F7FC] p-4 text-sm" aria-live="polite">
                    <p v-if="!valid" class="text-gray-500">{{ $t('price_sheet.preview_wait') }}</p>
                    <!-- The last try failed, but may have gone through all
                         the same: nothing is armed again until the owner has
                         looked at what a change would do now. -->
                    <div v-else-if="mustLookAgain && !previewing">
                        <p class="text-amber-700">
                            <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                            {{ $t('price_sheet.apply_failed_hint') }}
                        </p>
                        <button type="button" id="priceChangeLookAgain" class="db-btn-outline mt-2" @click="loadPreview">
                            {{ $t('price_sheet.preview_again') }}
                        </button>
                    </div>
                    <p v-else-if="!fresh" class="text-gray-500">
                        <i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i>
                        {{ $t('price_sheet.previewing') }}
                    </p>
                    <template v-else>
                        <p class="text-base font-semibold text-heading">
                            {{ preview.changed > 0 ? $t('price_sheet.preview_changed', { count: preview.changed }) : $t('price_sheet.nothing_changes') }}
                        </p>
                        <ul class="mt-2 flex flex-col gap-1 text-gray-600">
                            <li v-if="preview.unchanged > 0">{{ $t('price_sheet.preview_unchanged', { count: preview.unchanged }) }}</li>
                            <li v-if="preview.skipped > 0">{{ $t('price_sheet.preview_skipped', { count: preview.skipped }) }}</li>
                            <li v-if="preview.specials.kept > 0">{{ $t('price_sheet.preview_specials_kept', { count: preview.specials.kept }) }}</li>
                            <li v-if="preview.specials.moved > 0">{{ $t('price_sheet.preview_specials_moved', { count: preview.specials.moved }) }}</li>
                            <li v-if="preview.specials.dropped > 0" class="text-amber-700">
                                <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                                {{ $t('price_sheet.preview_specials_dropped', { count: preview.specials.dropped }) }}
                            </li>
                            <li v-if="preview.below_cost > 0" class="text-red-600">
                                <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                                {{ $t('price_sheet.preview_below_cost', { count: preview.below_cost }) }}
                            </li>
                        </ul>
                        <div v-if="preview.samples.length > 0" class="mt-3">
                            <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">{{ $t('price_sheet.examples') }}</p>
                            <ul class="mt-1 flex flex-col gap-1">
                                <li v-for="sample in preview.samples" :key="sample.name" class="flex items-baseline justify-between gap-3">
                                    <span class="truncate">{{ sample.name }}</span>
                                    <span class="whitespace-nowrap">
                                        <del class="text-gray-400">{{ money(sample.before) }}</del>
                                        <i class="fa-solid fa-arrow-right text-xs text-gray-400 mx-1" aria-hidden="true"></i>
                                        <strong>{{ money(sample.after) }}</strong>
                                    </span>
                                </li>
                            </ul>
                        </div>
                    </template>
                    <p class="mt-3 text-xs text-gray-500">{{ $t('price_sheet.never_touched') }}</p>
                </div>

                <p v-if="error" id="priceChangeError" class="text-sm text-red-600" role="alert">{{ error }}</p>

                <div class="flex gap-3">
                    <button type="button" @click="close"
                        class="flex-1 py-2.5 px-4 rounded-lg border border-gray-300 text-gray-700 font-semibold transition hover:bg-gray-50">
                        {{ $t('button.cancel') }}
                    </button>
                    <button type="submit" id="priceChangeApply" :disabled="!canApply"
                        class="flex-1 py-2.5 px-4 rounded-lg text-white font-semibold transition disabled:opacity-50 disabled:cursor-not-allowed"
                        :class="form.direction === 'increase' ? 'bg-emerald-600 hover:bg-emerald-700' : 'bg-rose-600 hover:bg-rose-700'">
                        <span v-if="!saving">{{ applyLabel }}</span>
                        <span v-else>{{ $t('price_sheet.saving') }}</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</template>

<script>
import appService from "../../../services/appService";
import rules from "../../../services/priceSheetRules";

// "Increase / decrease all prices" (2026-11-16). One click moves every price
// in the shop, so the click is the last step, not the first: the dialog shows
// how many prices will change, with examples, and its button only works once
// that preview is for the figures in the form. What it does can be undone
// from the history under the sheet.
export default {
    name: "PriceChangeModalComponent",
    props: {
        direction: {
            type: String,
            required: true,
        },
        options: {
            type: Object,
            default: () => ({ categories: [], brands: [] }),
        },
    },
    emits: ["close", "changed", "failed"],
    data() {
        return {
            form: {
                direction: this.direction,
                mode: "percent",
                amount: "",
                round_to: 1,
                scope: "all",
                scope_id: null,
                move_special: false,
            },
            // The last preview, and the form (as a string) it was asked for.
            preview: null,
            previewFor: "",
            previewing: false,
            saving: false,
            error: "",
            timer: null,
            // The last try came back as failed. It may have been made all
            // the same (a timeout on the way back), so the button stays off
            // until a new preview has been looked at.
            mustLookAgain: false,
        };
    },
    computed: {
        setting: function () {
            return this.$store.getters["frontendSetting/lists"];
        },
        amount: function () {
            const typed = rules.cleanPrice(this.form.amount);

            return typed === "" || typed === null ? 0 : Number(typed);
        },
        // Slips of the finger, the same limits the server holds: nobody
        // means to cut every price by 95%.
        limit: function () {
            if (this.form.mode === "fixed") {
                return 1000000;
            }

            return this.form.direction === "decrease" ? 90 : 500;
        },
        valid: function () {
            return this.amount > 0 && this.amount <= this.limit && (this.form.scope === "all" || !!this.form.scope_id);
        },
        signature: function () {
            return JSON.stringify(this.payload());
        },
        // The preview on screen is for the figures now in the form.
        fresh: function () {
            return this.preview !== null && this.previewFor === this.signature;
        },
        canApply: function () {
            return this.valid && this.fresh && this.preview.changed > 0 && !this.previewing && !this.saving && !this.mustLookAgain;
        },
        applyLabel: function () {
            return this.$t(
                this.form.direction === "increase" ? "price_sheet.apply_increase" : "price_sheet.apply_decrease",
                { count: this.fresh ? this.preview.changed : 0 }
            );
        },
    },
    watch: {
        // Any figure that changes makes the preview on screen stale; a new
        // one is asked for once the typing pauses.
        form: {
            deep: true,
            handler: function () {
                this.refresh();
            },
        },
    },
    mounted() {
        if (this.$refs.amount) {
            this.$refs.amount.focus();
        }
    },
    methods: {
        money: function (amount) {
            return appService.currencyFormat(
                amount,
                this.setting.site_digit_after_decimal_point,
                this.setting.site_default_currency_symbol,
                this.setting.site_currency_position
            );
        },
        close: function () {
            clearTimeout(this.timer);
            this.$emit("close");
        },
        setScope: function (scope) {
            this.form.scope = scope;
            this.form.scope_id = null;
        },
        payload: function () {
            const payload = {
                direction: this.form.direction,
                mode: this.form.mode,
                amount: this.amount,
                round_to: Number(this.form.round_to),
                scope: this.form.scope,
            };

            if (this.form.scope !== "all") {
                payload.scope_id = this.form.scope_id;
            }

            payload.move_special = this.form.move_special ? 1 : 0;

            return payload;
        },
        refresh: function () {
            clearTimeout(this.timer);
            this.error = "";

            if (this.valid) {
                this.timer = setTimeout(() => this.loadPreview(), 350);
            }
        },
        loadPreview: function () {
            if (!this.valid) {
                return Promise.resolve();
            }

            const asked = this.signature;
            this.previewing = true;

            return this.$store
                .dispatch("priceSheet/preview", this.payload())
                .then((res) => {
                    this.previewing = false;

                    // An answer for figures that have since been changed is
                    // not shown: the newer request will bring its own.
                    if (asked === this.signature) {
                        this.preview = res.data.data;
                        this.previewFor = asked;
                        this.mustLookAgain = false;
                        // What went wrong before is not what the screen
                        // shows now: left there, it reads as this look
                        // having failed too.
                        this.error = "";
                    }
                })
                .catch((err) => {
                    this.previewing = false;
                    this.error = this.said(err);
                });
        },
        apply: function () {
            if (!this.canApply) {
                return;
            }

            this.saving = true;
            this.error = "";

            this.$store
                .dispatch("priceSheet/change", this.payload())
                .then((res) => {
                    this.saving = false;
                    this.$emit("changed", res.data.data);
                })
                .catch((err) => {
                    this.saving = false;
                    this.error = this.said(err);
                    // A change of every price can time out on its way back
                    // and still have been made. The preview on screen is for
                    // prices that may no longer be there: it is dropped, the
                    // button with it, and the page is told to read the
                    // prices and the history again.
                    this.preview = null;
                    this.previewFor = "";
                    this.mustLookAgain = true;
                    this.$emit("failed");
                });
        },
        // What the server said, or that it could not be reached at all.
        said: function (err) {
            const data = err && err.response && err.response.data;

            if (data && data.errors) {
                return Object.values(data.errors)[0][0];
            }

            return (data && data.message) || this.$t("price_sheet.error_failed");
        },
    },
};
</script>
