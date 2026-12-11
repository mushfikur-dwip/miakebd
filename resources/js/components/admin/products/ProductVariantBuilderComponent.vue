<template>
    <!-- id="variations": the form's error summary scrolls to a field by the
         first part of its server name, and variant errors are "variations.N.x". -->
    <div class="form-col-12" id="variations">
        <label class="db-field-title" for="variantsOff">{{ $t('product_variants.title') }}</label>
        <div class="db-field-radio-group flex-wrap !gap-y-1">
            <div class="db-field-radio">
                <div class="custom-radio">
                    <input type="radio" v-model="mode" id="variantsOff" value="off" class="custom-radio-field">
                    <span class="custom-radio-span"></span>
                </div>
                <label for="variantsOff" class="db-field-label">{{ $t('product_variants.none') }}</label>
            </div>
            <div class="db-field-radio">
                <div class="custom-radio">
                    <input type="radio" v-model="mode" id="variantsOn" value="on" class="custom-radio-field">
                    <span class="custom-radio-span"></span>
                </div>
                <label for="variantsOn" class="db-field-label">{{ $t('product_variants.has') }}</label>
            </div>
        </div>

        <div v-if="mode === 'on'" class="mt-3 rounded-lg border border-gray-200 bg-gray-50 p-3 sm:p-4">
            <p v-if="loading" class="text-sm text-gray-600">{{ $t('product_variants.loading') }}</p>

            <div v-else-if="loadFailed" class="text-sm text-red-700" role="alert">
                {{ $t('product_variants.loading_failed') }}
                <button type="button" class="underline font-semibold" @click="load">{{ $t('product_variants.retry') }}</button>
            </div>

            <template v-else>
                <p class="text-sm text-gray-600 mb-3">
                    {{ attributes.length || missingTypes.length ? $t('product_variants.hint') : $t('product_variants.no_types') }}
                </p>

                <fieldset v-for="attribute in attributes" :key="attribute.id" class="mb-4">
                    <legend class="db-field-title !mb-1.5">{{ attribute.name }}</legend>
                    <div class="flex flex-wrap gap-2">
                        <button v-for="option in attribute.options" :key="option.id" type="button"
                            :aria-pressed="isTicked(attribute.id, option.id) ? 'true' : 'false'"
                            @click="toggle(attribute.id, option.id)"
                            class="inline-flex items-center gap-1.5 min-h-[36px] px-3 rounded-full border text-sm font-medium transition"
                            :class="isTicked(attribute.id, option.id)
                                ? 'border-primary bg-primary text-white'
                                : 'border-gray-300 bg-white text-gray-700 hover:border-primary hover:text-primary'">
                            <i v-if="isTicked(attribute.id, option.id)" class="fa-solid fa-check !text-xs"></i>
                            <span>{{ option.name }}</span>
                        </button>
                        <!-- Recommended values the type does not have yet
                             (50 ml, 100 ml, 200 ml): they look and work like
                             the other chips, the first tick saves them. -->
                        <template v-for="entry in recommendedFor(attribute.id)" :key="'suggested-' + entry.type">
                            <button v-for="name in entry.values" :key="entry.type + '-' + name" type="button"
                                aria-pressed="false" data-variant-suggested :disabled="pending.includes(name)"
                                @click="addSuggested(entry.type, name)"
                                class="inline-flex items-center gap-1.5 min-h-[36px] px-3 rounded-full border border-gray-300 bg-white text-sm font-medium text-gray-700 transition hover:border-primary hover:text-primary disabled:opacity-60">
                                <span>{{ name }}</span>
                            </button>
                        </template>
                        <button type="button" @click="openValue(attribute.id)"
                            class="inline-flex items-center gap-1.5 min-h-[36px] px-3 rounded-full border border-dashed border-gray-400 bg-white text-sm font-medium text-gray-600 transition hover:border-primary hover:text-primary">
                            <i class="fa-solid fa-plus !text-xs"></i>
                            <span>{{ $t('product_variants.new_value') }}</span>
                        </button>
                    </div>

                    <!-- Saved straight into Settings > Product Attributes and
                         ticked, so a missing size does not cost a half-filled
                         product form (the brand quick-add's idea). -->
                    <div v-if="adding.attributeId === attribute.id" class="mt-2 flex items-start gap-2 max-w-sm">
                        <div class="w-full">
                            <input v-model="adding.name" type="text" class="db-field-control" data-variant-new-value
                                :placeholder="$t('product_variants.new_value_placeholder', { type: attribute.name })"
                                :aria-label="$t('product_variants.new_value_placeholder', { type: attribute.name })"
                                @keydown.enter.prevent="saveValue(attribute)" />
                            <small class="db-field-alert" v-if="adding.error">{{ adding.error }}</small>
                        </div>
                        <button type="button" @click="saveValue(attribute)" :disabled="adding.saving"
                            class="db-btn py-2 text-white bg-primary whitespace-nowrap disabled:opacity-60">
                            {{ $t('product_variants.add') }}
                        </button>
                        <button type="button" @click="openValue(attribute.id)"
                            class="py-2 px-1 text-sm text-gray-600 hover:underline whitespace-nowrap">
                            {{ $t('button.close') }}
                        </button>
                    </div>
                </fieldset>

                <!-- A recommended type Settings does not have at all: the
                     first tick makes the type, then the value. -->
                <fieldset v-for="entry in missingTypes" :key="'suggested-type-' + entry.type" class="mb-4">
                    <legend class="db-field-title !mb-1.5">{{ entry.type }}</legend>
                    <div class="flex flex-wrap gap-2">
                        <button v-for="name in entry.values" :key="name" type="button"
                            aria-pressed="false" data-variant-suggested :disabled="pending.includes(name)"
                            @click="addSuggested(entry.type, name)"
                            class="inline-flex items-center gap-1.5 min-h-[36px] px-3 rounded-full border border-gray-300 bg-white text-sm font-medium text-gray-700 transition hover:border-primary hover:text-primary disabled:opacity-60">
                            <span>{{ name }}</span>
                        </button>
                    </div>
                </fieldset>

                <p v-if="suggestError" class="mb-3 text-sm text-red-600" role="alert">{{ suggestError }}</p>

                <div class="mb-1">
                    <button v-if="!typing.open" type="button" @click="openType"
                        class="text-xs font-semibold text-primary hover:underline">
                        + {{ $t('product_variants.new_type') }}
                    </button>
                    <div v-else class="flex items-start gap-2 max-w-sm">
                        <div class="w-full">
                            <input v-model="typing.name" type="text" class="db-field-control" data-variant-new-type
                                :placeholder="$t('product_variants.new_type_placeholder')"
                                :aria-label="$t('product_variants.new_type')"
                                @keydown.enter.prevent="saveType" />
                            <small class="db-field-alert" v-if="typing.error">{{ typing.error }}</small>
                        </div>
                        <button type="button" @click="saveType" :disabled="typing.saving"
                            class="db-btn py-2 text-white bg-primary whitespace-nowrap disabled:opacity-60">
                            {{ $t('product_variants.add') }}
                        </button>
                        <button type="button" @click="typing.open = false"
                            class="py-2 px-1 text-sm text-gray-600 hover:underline whitespace-nowrap">
                            {{ $t('button.cancel') }}
                        </button>
                    </div>
                </div>

                <div v-if="rows.length" class="mt-4 pt-4 border-t border-gray-200">
                    <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
                        <p class="text-sm font-semibold text-gray-800" aria-live="polite">{{ summary }}</p>
                        <div class="flex items-center gap-2">
                            <input v-model="samePrice" type="text" inputmode="decimal" class="db-field-control !h-9 !w-36"
                                :placeholder="$t('product_variants.same_price')"
                                :aria-label="$t('product_variants.same_price')"
                                @keypress="floatNumber($event)" @keydown.enter.prevent="applySamePrice" />
                            <button type="button" class="db-btn-outline primary !h-9" @click="applySamePrice">
                                {{ $t('product_variants.apply') }}
                            </button>
                        </div>
                    </div>

                    <p v-for="(message, index) in sorted.general" :key="'general-' + index"
                        class="mb-2 text-sm text-red-600" role="alert">{{ message }}</p>

                    <div class="hidden sm:flex items-center gap-2 px-2.5 pb-1 text-xs uppercase font-medium text-[#566a7f]" aria-hidden="true">
                        <span class="flex-1">{{ $t('product_variants.variant') }}</span>
                        <span class="w-24">{{ $t('product_variants.price') }}</span>
                        <span class="w-44">{{ $t('product_variants.sku') }}</span>
                        <span class="w-9"></span>
                    </div>
                    <ul class="rounded-lg border border-gray-200 bg-white divide-y divide-gray-200">
                        <li v-for="row in shown" :key="row.key" class="p-2.5" :data-variant-row="row.key">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="w-full sm:w-auto sm:flex-1 min-w-0 text-sm font-medium text-gray-800 break-words">{{ row.label }}</span>
                                <input type="text" inputmode="decimal" class="db-field-control !w-24"
                                    :class="{ invalid: isMarked(row.key, 'price') }" :value="row.price"
                                    :aria-label="$t('product_variants.price_of', { name: row.label })"
                                    @keypress="floatNumber($event)" @input="setPrice(row.key, $event.target.value)" />
                                <input type="text" inputmode="numeric" maxlength="20"
                                    class="db-field-control !w-auto flex-1 min-w-0 sm:flex-none sm:!w-44"
                                    :class="{ invalid: isMarked(row.key, 'sku') }" :value="row.sku"
                                    :placeholder="$t('product_variants.sku_auto')"
                                    :aria-label="$t('product_variants.sku_of', { name: row.label })"
                                    @keypress="onlyNumber($event)" @input="setSku(row.key, $event.target.value)" />
                                <button type="button" @click="remove(row.key)"
                                    class="w-9 h-9 shrink-0 inline-flex items-center justify-center rounded-md text-gray-500 transition hover:text-red-600 hover:bg-red-50"
                                    :aria-label="$t('product_variants.remove', { name: row.label })"
                                    :title="$t('product_variants.remove', { name: row.label })">
                                    <i class="fa-solid fa-xmark"></i>
                                </button>
                            </div>
                            <small v-for="(message, index) in messagesFor(row.key)" :key="index"
                                class="db-field-alert block mt-1 !ml-0">{{ message }}</small>
                        </li>
                    </ul>

                    <div v-if="removed.length" class="mt-3 flex flex-wrap items-center gap-2 text-sm text-gray-600">
                        <span>{{ $t('product_variants.removed') }}</span>
                        <button v-for="row in removed" :key="row.key" type="button" class="db-btn-outline sm !normal-case"
                            :aria-label="$t('product_variants.restore', { name: row.label })"
                            :title="$t('product_variants.restore', { name: row.label })" @click="restore(row.key)">
                            <i class="fa-solid fa-rotate-left"></i>
                            <span>{{ row.label }}</span>
                        </button>
                    </div>

                    <p class="mt-3 text-xs text-gray-500">{{ $t('product_variants.rows_hint') }}</p>
                </div>
                <p v-else-if="attributes.length || missingTypes.length" class="mt-3 text-sm font-medium"
                    :class="problem ? 'text-red-600' : 'text-gray-600'">
                    {{ $t('product_variants.pick_first') }}
                </p>
            </template>
        </div>
    </div>
</template>

<script>
import axios from "axios";
import appService from "../../../services/appService";
import {
    MAX_VARIANTS, chosenGroups, combinations, variantRows, activeRows,
    variantPayload, lowestPrice, variantProblem, variantErrors, suggestions,
} from "../../../services/productVariants.js";

/**
 * The variants of a product being added (owner, 2026-12-11).
 *
 * "No variants" is today's form. With variants on, each variant type from
 * Settings is a line of chips; ticking values in one type gives single
 * variants (only sizes), ticking values in two gives every combination, and
 * each row below takes its own price and SKU. The shop's usual sizes (50 ml,
 * 100 ml, 200 ml) are always among the chips, in Settings or not. The rules
 * live in services/productVariants.js; this component only shows and collects.
 *
 * The form drives it through three methods: check() before sending (a
 * message, or null), payload() for the "variations" list, reset() afterwards.
 */
export default {
    name: "ProductVariantBuilderComponent",
    props: {
        // The form's Selling price: a row shows it until its own is typed.
        basePrice: { type: [String, Number], default: "" },
        // The product's own SKU: a variant may not reuse it.
        productSku: { type: [String, Number], default: "" },
        // The form's server errors, "variations.N.field" among them.
        errors: { type: Object, default: () => ({}) },
    },
    data() {
        return {
            mode: "off",
            loading: false,
            loaded: false,
            loadFailed: false,
            attributes: [],
            ticked: {},
            state: {},
            // The rows as they were sent: a server error names a row by its
            // place in that list, whatever is ticked or taken out since.
            sent: [],
            problem: null,
            samePrice: "",
            adding: { attributeId: null, name: "", saving: false, error: "" },
            typing: { open: false, name: "", saving: false, error: "" },
            // The recommended values being saved, and why the last one could
            // not be.
            pending: [],
            suggestError: "",
        };
    },
    created() {
        // Recommended values are saved one after another, so three quick
        // taps (50 ml, 100 ml, 200 ml) all land, and a type Settings lacks
        // is made once, by the first of them.
        this.suggestChain = Promise.resolve();
    },
    computed: {
        rows: function () {
            return variantRows(combinations(chosenGroups(this.attributes, this.ticked)), this.state, this.basePrice);
        },
        shown: function () {
            return activeRows(this.rows);
        },
        removed: function () {
            return this.rows.filter(row => row.removed);
        },
        sorted: function () {
            return variantErrors(this.errors, this.sent);
        },
        recommended: function () {
            return suggestions(this.attributes);
        },
        missingTypes: function () {
            return this.recommended.filter(entry => entry.attributeId === null);
        },
        summary: function () {
            const count = this.shown.length;
            const text = count === 1
                ? this.$t("product_variants.count_one")
                : this.$t("product_variants.count_many", { count: count });
            const lowest = lowestPrice(this.rows);

            return lowest === null ? text : text + " · " + this.$t("product_variants.from_price", { price: this.money(lowest) });
        },
    },
    watch: {
        mode: function (mode) {
            this.problem = null;
            if (mode === "on" && !this.loaded && !this.loading) {
                this.load();
            }
        },
    },
    methods: {
        floatNumber(e) {
            return appService.floatNumber(e);
        },
        onlyNumber(e) {
            return appService.onlyNumber(e);
        },
        money: function (amount) {
            const setting = this.$store?.getters?.["frontendSetting/lists"] || {};
            if (setting.site_default_currency_symbol === undefined) {
                return String(amount);
            }
            return appService.currencyFormat(amount, setting.site_digit_after_decimal_point,
                setting.site_default_currency_symbol, setting.site_currency_position);
        },
        load: function () {
            this.loading = true;
            this.loadFailed = false;
            axios.get("admin/setting/product-attribute", { params: { order_column: "id", order_type: "asc" } }).then((res) => {
                this.attributes = (res.data.data || []).map(attribute => ({
                    id: attribute.id,
                    name: attribute.name,
                    options: (attribute.options || []).map(option => ({ id: option.id, name: option.name })),
                }));
                this.loaded = true;
                this.loading = false;
            }).catch(() => {
                this.loading = false;
                this.loadFailed = true;
            });
        },
        isTicked: function (attributeId, optionId) {
            return (this.ticked[attributeId] || []).includes(optionId);
        },
        toggle: function (attributeId, optionId) {
            const now = this.ticked[attributeId] || [];
            this.ticked[attributeId] = now.includes(optionId) ? now.filter(id => id !== optionId) : [...now, optionId];
            this.problem = null;
        },
        entry: function (key) {
            if (!this.state[key]) {
                this.state[key] = { price: null, sku: "", removed: false };
            }
            return this.state[key];
        },
        setPrice: function (key, value) {
            this.entry(key).price = value;
            this.problem = null;
        },
        setSku: function (key, value) {
            this.entry(key).sku = value;
            this.problem = null;
        },
        remove: function (key) {
            this.entry(key).removed = true;
            this.problem = null;
        },
        restore: function (key) {
            this.entry(key).removed = false;
            this.problem = null;
        },
        applySamePrice: function () {
            const price = String(this.samePrice).trim();
            if (price === "") {
                return;
            }
            // Rows that were taken out too: put back, they match the rest.
            this.rows.forEach(row => { this.entry(row.key).price = price; });
            this.samePrice = "";
            this.problem = null;
        },
        /** Whether a row's price or SKU box is the one to fix. */
        isMarked: function (key, field) {
            const local = this.problem !== null && this.problem.keys.includes(key)
                && (this.problem.code === "price_needed" ? field === "price" : field === "sku");

            return local || (this.sorted.fields[key] || []).includes(field);
        },
        messagesFor: function (key) {
            return this.sorted.byKey[key] || [];
        },
        focusFirst: function (selector) {
            this.$nextTick(() => {
                const input = this.$el?.querySelector?.(selector);
                if (input) {
                    input.focus();
                }
            });
        },
        failure: function (err) {
            const data = err?.response?.data || {};
            return (data.errors && data.errors.name && data.errors.name[0]) || data.message || this.$t("message.something_went_wrong");
        },
        /** Saves a value into Settings and ticks it: added because this product comes in it. */
        createOption: function (attributeId, name) {
            return axios.post("admin/setting/product-attribute-option/" + attributeId, { name: name }).then((res) => {
                const option = { id: res.data.data.id, name: res.data.data.name };
                const attribute = this.attributes.find(row => row.id === attributeId);
                if (attribute && !attribute.options.some(row => row.id === option.id)) {
                    attribute.options.push(option);
                }
                if (!this.isTicked(attributeId, option.id)) {
                    this.toggle(attributeId, option.id);
                }
            });
        },
        recommendedFor: function (attributeId) {
            return this.recommended.filter(entry => entry.attributeId === attributeId);
        },
        /** Ticks a recommended value: saved into Settings first, its type too when Settings has none. */
        addSuggested: function (typeName, name) {
            if (this.pending.includes(name)) {
                return;
            }
            this.pending = [...this.pending, name];
            this.suggestError = "";

            this.suggestChain = this.suggestChain.then(() => {
                const entry = this.recommended.find(row => row.type === typeName);
                if (!entry || !entry.values.includes(name)) {
                    return null;
                }
                const home = entry.attributeId !== null
                    ? Promise.resolve(entry.attributeId)
                    : axios.post("admin/setting/product-attribute", { name: typeName }).then((res) => {
                        this.attributes.push({ id: res.data.data.id, name: res.data.data.name, options: [] });
                        return res.data.data.id;
                    });

                return home.then(attributeId => this.createOption(attributeId, name));
            }).catch((err) => {
                this.suggestError = this.failure(err);
            }).then(() => {
                this.pending = this.pending.filter(row => row !== name);
            });
        },
        openValue: function (attributeId) {
            const closing = this.adding.attributeId === attributeId;
            this.adding = { attributeId: closing ? null : attributeId, name: "", saving: false, error: "" };
            if (!closing) {
                this.focusFirst("[data-variant-new-value]");
            }
        },
        saveValue: function (attribute) {
            const name = this.adding.name.trim();
            if (!name || this.adding.saving) {
                return;
            }
            this.adding.saving = true;
            this.adding.error = "";

            this.createOption(attribute.id, name).then(() => {
                this.adding = { attributeId: attribute.id, name: "", saving: false, error: "" };
                this.focusFirst("[data-variant-new-value]");
            }).catch((err) => {
                this.adding.saving = false;
                this.adding.error = this.failure(err);
            });
        },
        openType: function () {
            this.typing = { open: true, name: "", saving: false, error: "" };
            this.focusFirst("[data-variant-new-type]");
        },
        saveType: function () {
            const name = this.typing.name.trim();
            if (!name || this.typing.saving) {
                return;
            }
            this.typing.saving = true;
            this.typing.error = "";

            axios.post("admin/setting/product-attribute", { name: name }).then((res) => {
                const attribute = { id: res.data.data.id, name: res.data.data.name, options: [] };
                this.attributes.push(attribute);
                this.typing = { open: false, name: "", saving: false, error: "" };
                // A new type has no values yet: ask for the first one.
                this.adding = { attributeId: null, name: "", saving: false, error: "" };
                this.openValue(attribute.id);
            }).catch((err) => {
                this.typing.saving = false;
                this.typing.error = this.failure(err);
            });
        },
        /** What stops the save, as a sentence for the form's error summary, or null. */
        check: function () {
            this.problem = null;
            if (this.mode !== "on") {
                return null;
            }
            const problem = variantProblem(this.rows, this.productSku);
            if (!problem) {
                return null;
            }
            this.problem = problem;
            return this.$t("product_variants." + problem.code, { max: MAX_VARIANTS });
        },
        /** The form's "variations" list; empty with "No variants". */
        payload: function () {
            this.sent = this.mode === "on" ? activeRows(this.rows) : [];
            return this.mode === "on" ? variantPayload(this.rows) : [];
        },
        /** Back to "No variants" for the next product. The loaded types are kept. */
        reset: function () {
            this.mode = "off";
            this.ticked = {};
            this.state = {};
            this.sent = [];
            this.problem = null;
            this.samePrice = "";
            this.adding = { attributeId: null, name: "", saving: false, error: "" };
            this.typing = { open: false, name: "", saving: false, error: "" };
            this.pending = [];
            this.suggestError = "";
        },
    },
};
</script>
