<template>
    <!-- Add Order's product box: type a name or SKU, or scan a barcode (the
         scanner types the SKU and presses Enter, which takes the exact match).
         Every result shows what the packing branch holds of it. -->
    <div class="relative" @focusout="closeSoon" @focusin="cancelClose">
        <div
            class="flex items-center gap-2 h-11 px-3 rounded-lg border bg-white transition"
            :class="open ? 'border-primary' : 'border-[#D9DBE9]'">
            <i class="fa-solid fa-magnifying-glass text-sm text-gray-400" aria-hidden="true"></i>
            <input
                id="manual-order-search"
                ref="input"
                v-model="query"
                type="search"
                autocomplete="off"
                role="combobox"
                aria-controls="manual-order-results"
                aria-autocomplete="list"
                :aria-expanded="open ? 'true' : 'false'"
                :aria-activedescendant="active >= 0 && open ? 'manual-order-item-' + active : null"
                :placeholder="$t('manual_order.search_placeholder')"
                class="w-full h-full text-sm bg-transparent outline-none"
                @input="onInput"
                @keydown="onKeydown"
                @focus="open = results.length > 0 && query.trim() !== ''"
            />
            <i v-if="searching" class="fa-solid fa-spinner fa-spin text-sm text-gray-400" aria-hidden="true"></i>
            <i v-else class="fa-solid fa-barcode text-gray-400" aria-hidden="true"></i>
        </div>

        <ul
            v-if="open"
            id="manual-order-results"
            role="listbox"
            class="absolute z-30 left-0 right-0 mt-1 max-h-80 overflow-y-auto rounded-lg border border-[#EFF0F6] bg-white shadow-lg">
            <li v-if="!searching && results.length === 0" class="px-4 py-3 text-sm text-gray-500">
                {{ $t('manual_order.no_results') }}
            </li>
            <li
                v-for="(item, index) in results"
                :id="'manual-order-item-' + index"
                :key="item.key"
                role="option"
                :aria-selected="index === active ? 'true' : 'false'"
                class="flex items-center gap-3 px-3 py-2 cursor-pointer"
                :class="index === active ? 'bg-primary/5' : 'hover:bg-gray-50'"
                @mousedown.prevent="pick(item)"
                @mouseenter="active = index">
                <img :src="item.image" alt="" class="w-10 h-10 rounded-md object-cover flex-shrink-0 bg-gray-50" loading="lazy">
                <div class="min-w-0 flex-1">
                    <p class="text-sm font-medium text-heading truncate">{{ item.name }}</p>
                    <p class="text-xs text-gray-500 truncate">
                        <span v-if="item.variation_names">{{ item.variation_names }} · </span>{{ item.sku }}
                    </p>
                    <!-- The price is a running campaign's special price. -->
                    <p v-if="item.campaign" class="text-xs font-medium text-primary truncate">
                        <i class="fa-solid fa-tag mr-0.5" aria-hidden="true"></i>{{ $t('manual_order.campaign_price', { name: item.campaign }) }}
                    </p>
                </div>
                <div class="text-right flex-shrink-0">
                    <p class="text-sm font-semibold text-heading">
                        {{ money(item.price) }}
                        <del v-if="item.old_price > item.price" class="ml-1 text-xs font-normal text-gray-400">{{ money(item.old_price) }}</del>
                    </p>
                    <p class="text-xs" :class="stockClass(item)">{{ stockText(item) }}</p>
                </div>
            </li>
        </ul>
    </div>
</template>

<script>
import axios from "axios";
import appService from "../../../services/appService";
import alertService from "../../../services/alertService";

export default {
    name: "ManualOrderItemSearchComponent",
    props: {
        // The branch that packs the order: the stock every result shows.
        outletId: { type: Number, default: null },
    },
    emits: ["pick"],
    data() {
        return {
            query: "",
            results: [],
            // The query the results belong to, so Enter never takes a stale match.
            searchedFor: "",
            open: false,
            active: -1,
            searching: false,
            seq: 0,
            timer: null,
            closeTimer: null,
        };
    },
    computed: {
        setting: function () {
            return this.$store.getters["frontendSetting/lists"] || {};
        },
    },
    watch: {
        outletId: function () {
            // Other branch, other stock: never show the old figures.
            this.results = [];
            this.searchedFor = "";
            this.open = false;
        },
    },
    beforeUnmount() {
        clearTimeout(this.timer);
        clearTimeout(this.closeTimer);
    },
    methods: {
        focus: function () {
            if (this.$refs.input) {
                this.$refs.input.focus();
            }
        },
        money: function (amount) {
            return appService.currencyFormat(amount || 0, this.setting.site_digit_after_decimal_point ?? 2,
                this.setting.site_default_currency_symbol ?? "", this.setting.site_currency_position);
        },
        onInput: function () {
            clearTimeout(this.timer);
            if (this.query.trim() === "") {
                this.results = [];
                this.searchedFor = "";
                this.open = false;
                return;
            }
            this.timer = setTimeout(() => this.search(), 250);
        },
        search: function () {
            const query = this.query.trim();
            if (query === "") {
                return Promise.resolve([]);
            }

            const seq = ++this.seq;
            this.searching = true;

            return axios.get("admin/online-order/items", { params: { q: query, outlet_id: this.outletId || undefined } })
                .then((res) => {
                    if (seq !== this.seq) {
                        return null;
                    }
                    this.results = (res.data && res.data.data) || [];
                    this.searchedFor = query;
                    const exact = this.results.findIndex((item) => item.exact);
                    this.active = exact >= 0 ? exact : (this.results.length > 0 ? 0 : -1);
                    this.open = true;
                    return this.results;
                })
                .catch(() => {
                    if (seq === this.seq) {
                        this.results = [];
                        this.searchedFor = query;
                        this.open = true;
                    }
                    return null;
                })
                .finally(() => {
                    if (seq === this.seq) {
                        this.searching = false;
                    }
                });
        },
        onKeydown: function (event) {
            if (event.key === "ArrowDown" || event.key === "ArrowUp") {
                event.preventDefault();
                if (this.results.length > 0) {
                    const step = event.key === "ArrowDown" ? 1 : -1;
                    this.open = true;
                    this.active = (this.active + step + this.results.length) % this.results.length;
                }
            } else if (event.key === "Enter") {
                event.preventDefault();
                clearTimeout(this.timer);
                if (this.searchedFor === this.query.trim() && !this.searching) {
                    this.takeFrom(this.results, false);
                } else {
                    // Typed or scanned and Enter at once: search now, then take
                    // the exact SKU, or the only result there is.
                    this.search().then((results) => results && this.takeFrom(results, true));
                }
            } else if (event.key === "Escape") {
                this.open = false;
            }
        },
        takeFrom: function (results, onlySure) {
            const exact = results.find((item) => item.exact);
            const chosen = exact
                || (results.length === 1 ? results[0] : null)
                || (!onlySure && this.active >= 0 ? results[this.active] : null);
            if (chosen) {
                this.pick(chosen);
            }
        },
        pick: function (item) {
            // Refused by the server anyway while "stock cannot be zero" is on.
            if (item.stock_limited && item.stock <= 0) {
                alertService.error(this.$t("manual_order.out_of_stock_here", {
                    name: item.name + (item.variation_names ? " (" + item.variation_names + ")" : ""),
                }));
                return;
            }
            this.$emit("pick", item);
            this.query = "";
            this.results = [];
            this.searchedFor = "";
            this.open = false;
            this.active = -1;
            this.$nextTick(() => this.focus());
        },
        closeSoon: function () {
            this.closeTimer = setTimeout(() => {
                this.open = false;
            }, 120);
        },
        cancelClose: function () {
            clearTimeout(this.closeTimer);
        },
        stockText: function (item) {
            if (!item.counted) {
                return this.$t("manual_order.not_counted");
            }
            if (item.stock > 0) {
                return this.$t("manual_order.in_stock", { n: item.stock });
            }
            return item.stock_limited ? this.$t("manual_order.out_of_stock") : this.$t("manual_order.beyond_stock_ok");
        },
        stockClass: function (item) {
            if (!item.counted) {
                return "text-gray-400";
            }
            if (item.stock > 0) {
                return "text-[#1AB759]";
            }
            return item.stock_limited ? "text-red-500" : "text-amber-600";
        },
    },
};
</script>
