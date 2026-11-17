<template>
    <LoadingComponent :props="loading" />
    <div class="col-12">
        <div class="db-card">
            <div class="db-card-header border-none">
                <h3 class="db-card-title">{{ $t('menu.price_sheet') }}</h3>
                <div class="db-card-filter">
                    <!-- Every price in the shop, up or down. Both open the same
                         dialog, which shows what will change before it changes. -->
                    <button type="button" id="priceIncreaseAll" class="db-btn py-2 text-white bg-emerald-600"
                        @click="openChange('increase')">
                        <i class="fa-solid fa-arrow-up" aria-hidden="true"></i>
                        <span>{{ $t('price_sheet.increase_all') }}</span>
                    </button>
                    <button type="button" id="priceDecreaseAll" class="db-btn py-2 text-white bg-rose-600"
                        @click="openChange('decrease')">
                        <i class="fa-solid fa-arrow-down" aria-hidden="true"></i>
                        <span>{{ $t('price_sheet.decrease_all') }}</span>
                    </button>
                    <TableLimitComponent :method="list" :search="search" :page="paginationPage" />
                </div>
            </div>

            <!-- Whose special price the boxes hold: the whole shop's, or one
                 campaign's (the owner's choice, 2026-11-16: "both, with a switch"). -->
            <div id="price-sheet-target"
                class="mx-4 sm:mx-5 mb-4 flex flex-wrap items-center gap-x-3 gap-y-2 rounded-lg border border-[#EFF0F6] bg-[#F7F7FC] px-4 py-2.5">
                <i class="fa-solid fa-tags text-gray-500" aria-hidden="true"></i>
                <label for="priceSheetTarget" class="text-sm font-medium text-heading">{{ $t('price_sheet.special_for') }}</label>
                <!-- max-w-full on both: a long campaign name must not push
                     the select out of the bar on a phone. -->
                <div class="db-field-down-arrow max-w-full">
                    <select id="priceSheetTarget" v-model="search.campaign_id" @change="switchTarget"
                        class="db-card-filter-select min-w-[12rem] max-w-full">
                        <option :value="null">{{ $t('price_sheet.whole_shop') }}</option>
                        <option v-for="campaign in options.campaigns" :key="campaign.id" :value="campaign.id">
                            {{ $t('price_sheet.campaign_option', { name: campaign.name }) }}{{ campaign.running ? '' : ' (' + $t('price_sheet.not_running') + ')' }}
                        </option>
                    </select>
                </div>
                <span class="text-xs text-gray-500 basis-full lg:basis-auto lg:flex-1">
                    {{ forCampaign ? $t('price_sheet.hint_campaign', { name: campaignName }) : $t('price_sheet.hint_shop') }}
                </span>
            </div>

            <div class="px-4 sm:px-5 pb-3 flex flex-wrap items-center gap-3">
                <div class="flex items-center h-10 px-3 rounded-md border border-[#EFF0F6] bg-white flex-1 min-w-[14rem] max-w-md">
                    <i class="lab lab-line-search ltr:mr-2 rtl:ml-2"></i>
                    <input id="priceSheetSearch" v-model="search.search" type="search" autocomplete="off"
                        :placeholder="$t('price_sheet.search_placeholder')" class="w-full px-1 text-sm"
                        @input="searchSoon" @keyup.enter="list()" />
                </div>
                <div class="db-field-down-arrow">
                    <select id="priceSheetCategory" v-model="search.product_category_id" @change="list()"
                        :aria-label="$t('price_sheet.all_categories')" class="db-card-filter-select max-w-[14rem]">
                        <option :value="null">{{ $t('price_sheet.all_categories') }}</option>
                        <option v-for="category in options.categories" :key="category.id" :value="category.id">{{ category.label }}</option>
                    </select>
                </div>
                <div class="db-field-down-arrow">
                    <select id="priceSheetBrand" v-model="search.product_brand_id" @change="list()"
                        :aria-label="$t('price_sheet.all_brands')" class="db-card-filter-select max-w-[14rem]">
                        <option :value="null">{{ $t('price_sheet.all_brands') }}</option>
                        <option v-for="brand in options.brands" :key="brand.id" :value="brand.id">{{ brand.name }}</option>
                    </select>
                </div>
                <label class="flex items-center gap-2 text-sm cursor-pointer">
                    <input id="priceSheetOnlySpecial" type="checkbox" :checked="search.only_special === 1" @change="onlySpecial($event)" />
                    <span>{{ $t('price_sheet.only_special') }}</span>
                </label>
            </div>

            <p class="px-4 sm:px-5 pb-4 text-xs text-gray-500">{{ $t('price_sheet.how_to') }}</p>

            <div class="db-table-responsive">
                <table class="db-table stripe" id="priceSheetTable">
                    <thead class="db-table-head">
                        <tr class="db-table-head-tr">
                            <th class="db-table-head-th">{{ $t('price_sheet.product') }}</th>
                            <th class="db-table-head-th">{{ $t('price_sheet.regular_price') }}</th>
                            <th class="db-table-head-th">{{ $t('price_sheet.special_price') }}</th>
                            <th class="db-table-head-th">{{ $t('price_sheet.saving_column') }}</th>
                        </tr>
                    </thead>
                    <tbody class="db-table-body" v-if="rows.length > 0">
                        <tr class="db-table-body-tr" v-for="(row, index) in rows" :key="row.id">
                            <td class="db-table-body-td">
                                <div class="flex items-center gap-3">
                                    <!-- No picture on a phone: the width goes to
                                         keeping the price box on the screen. -->
                                    <img v-if="row.cover" :src="row.cover" alt="" loading="lazy" width="40" height="40"
                                        class="hidden sm:block w-10 h-10 rounded-md object-cover flex-shrink-0 bg-gray-50" />
                                    <!-- A long name wraps too, for the same reason
                                         as the note under the box. -->
                                    <div class="min-w-[8rem] sm:min-w-[12rem] max-w-[28rem] whitespace-normal">
                                        <p class="font-medium text-heading">{{ row.name }}</p>
                                        <p class="text-xs text-gray-400">
                                            {{ row.sku }}<span v-if="row.category_name"> · {{ row.category_name }}</span>
                                        </p>
                                    </div>
                                </div>
                            </td>
                            <td class="db-table-body-td whitespace-nowrap font-medium">{{ money(row.price) }}</td>
                            <td class="db-table-body-td">
                                <template v-if="boxes[row.id]">
                                    <div class="flex items-center gap-2">
                                        <!-- A text box with the number pad, not type="number": that one
                                             swallows a pasted "৳1,250" whole and turns the price under
                                             the mouse wheel. Saved on Enter and on leaving the box. -->
                                        <input :id="'price-box-' + index" v-model="boxes[row.id].text" type="text"
                                            inputmode="decimal" autocomplete="off"
                                            :aria-label="$t('price_sheet.special_price') + ': ' + row.name"
                                            :disabled="readOnly(row)"
                                            class="price-box w-28 h-10 px-3 rounded-md border text-sm font-semibold outline-none transition"
                                            :class="boxClass(row)"
                                            @input="typing(row)"
                                            @keydown.enter.prevent="commit(index, 1)"
                                            @keydown.down.prevent="move(index, 1)"
                                            @keydown.up.prevent="move(index, -1)"
                                            @blur="commit(index)"
                                            @paste="paste($event, index)" />
                                        <span v-if="boxes[row.id].state === 'saving'" class="price-box-state text-xs text-gray-500 whitespace-nowrap">
                                            <i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i>
                                            {{ $t('price_sheet.saving') }}
                                        </span>
                                        <span v-else-if="boxes[row.id].state === 'saved'" class="price-box-state text-xs font-medium text-emerald-600 whitespace-nowrap">
                                            <i class="fa-solid fa-check" aria-hidden="true"></i>
                                            {{ $t('price_sheet.saved') }}
                                        </span>
                                    </div>
                                    <!-- One line about the box, the most pressing thing first.
                                         It wraps: the table itself is white-space: nowrap, and a
                                         sentence in a cell pushed the Saving column off the card. -->
                                    <small v-if="note(row)" class="price-box-note block mt-1 text-xs whitespace-normal max-w-[15rem]"
                                        :class="note(row).tone" :role="note(row).alert ? 'alert' : null">
                                        <i v-if="note(row).tone !== 'text-gray-500'" class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                                        {{ note(row).text }}
                                        <!-- Emptying a percent offer's box ends that
                                             offer for good, so it is asked first. -->
                                        <span v-if="note(row).confirm" class="mt-1 flex flex-wrap gap-2">
                                            <button type="button" class="price-clear-yes db-btn-outline danger sm" @click="endOffer(row)">
                                                {{ $t('price_sheet.clear_offer_yes') }}
                                            </button>
                                            <button type="button" class="price-clear-no db-btn-outline sm" @click="keepOffer(row)">
                                                {{ $t('price_sheet.clear_offer_no') }}
                                            </button>
                                        </span>
                                    </small>
                                </template>
                            </td>
                            <td class="db-table-body-td">
                                <span v-if="percentOff(row) !== null && percentOff(row) > 0" class="db-table-badge"
                                    :class="warning(row) === 'steep' ? 'bg-amber-100 text-amber-700' : 'bg-green-100 text-green-600'">
                                    -{{ percentOff(row) }}%
                                </span>
                            </td>
                        </tr>
                    </tbody>
                    <tbody class="db-table-body" v-else>
                        <tr class="db-table-body-tr">
                            <td class="db-table-body-td text-center" colspan="4">
                                <div class="p-4 text-lg">{{ $t('price_sheet.no_products') }}</div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="flex items-center justify-between border-t border-gray-200 bg-white px-4 py-6" v-if="rows.length > 0">
                <PaginationSMBox :pagination="pagination" :method="list" />
                <div class="hidden sm:flex sm:flex-1 sm:items-center sm:justify-between">
                    <PaginationTextComponent :props="{ page: paginationPage }" />
                    <PaginationBox :pagination="pagination" :method="list" />
                </div>
            </div>
        </div>

        <PriceChangeHistoryComponent :reload="historyKey" @undone="undone" />
    </div>

    <PriceChangeModalComponent v-if="changeDirection" :direction="changeDirection" :options="options"
        @close="closeChange" @changed="changed" @failed="changeFailed" />
</template>

<script>
import LoadingComponent from "../components/LoadingComponent";
import TableLimitComponent from "../components/TableLimitComponent";
import PaginationTextComponent from "../components/pagination/PaginationTextComponent";
import PaginationBox from "../components/pagination/PaginationBox";
import PaginationSMBox from "../components/pagination/PaginationSMBox";
import PriceChangeModalComponent from "./PriceChangeModalComponent";
import PriceChangeHistoryComponent from "./PriceChangeHistoryComponent";
import appService from "../../../services/appService";
import alertService from "../../../services/alertService";
import rules from "../../../services/priceSheetRules";

// The Price Sheet (2026-11-16). The owner asked for "a box with product name,
// put the price there and it works": every product in one list with one
// special price box, saved the moment the box is left - no Save button to
// forget, no file to import. A switch at the top says whose price the boxes
// hold: the whole shop's (the product's own offer) or one campaign's.
export default {
    name: "PriceSheetComponent",
    components: {
        LoadingComponent,
        TableLimitComponent,
        PaginationTextComponent,
        PaginationBox,
        PaginationSMBox,
        PriceChangeModalComponent,
        PriceChangeHistoryComponent,
    },
    data() {
        return {
            loading: {
                isActive: false,
            },
            search: {
                paginate: 1,
                page: 1,
                // A sheet is worked down a screenful at a time; ten rows a
                // page would be a click every few boxes.
                per_page: 50,
                search: "",
                product_category_id: null,
                product_brand_id: null,
                only_special: 0,
                // Null is the whole shop; a campaign id fills the boxes with
                // that campaign's prices and saves them to it.
                campaign_id: null,
            },
            // Product id -> { text, saved, state, reason, pending, refused }.
            // `text` is what is in the box, `saved` what the shop holds.
            boxes: {},
            // 'increase' or 'decrease' while the change dialog is open.
            changeDirection: null,
            // Bumped to make the history below read itself again.
            historyKey: 0,
            searchTimer: null,
            // How many saves have been sent; each box remembers its latest.
            sends: 0,
        };
    },
    computed: {
        rows: function () {
            return this.$store.getters["priceSheet/lists"];
        },
        options: function () {
            return this.$store.getters["priceSheet/options"];
        },
        pagination: function () {
            return this.$store.getters["priceSheet/pagination"];
        },
        paginationPage: function () {
            return this.$store.getters["priceSheet/page"];
        },
        setting: function () {
            return this.$store.getters["frontendSetting/lists"];
        },
        forCampaign: function () {
            return !!this.search.campaign_id;
        },
        campaignName: function () {
            const campaign = (this.options.campaigns || []).find((item) => item.id === this.search.campaign_id);

            return campaign ? campaign.name : "";
        },
    },
    watch: {
        // A new page of products: every box starts from what the shop holds.
        rows: {
            handler: function () {
                this.fillBoxes();
            },
            immediate: true,
        },
    },
    mounted() {
        // The campaign's own page links here with ?campaign=<id>.
        const campaign = parseInt(this.$route.query.campaign, 10);

        if (campaign > 0) {
            this.search.campaign_id = campaign;
        }

        this.$store.dispatch("priceSheet/options").then().catch(() => {});
        this.list();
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
        list: function (page = 1) {
            this.loading.isActive = true;
            this.search.page = page;

            return this.$store
                .dispatch("priceSheet/lists", this.search)
                .then(() => {
                    this.loading.isActive = false;
                })
                .catch((err) => {
                    this.loading.isActive = false;
                    // Said out loud: a silent failure leaves an empty sheet
                    // that reads as "the shop has no products".
                    alertService.downloadError(err);
                });
        },
        fillBoxes: function () {
            const boxes = {};

            (this.rows || []).forEach((row) => {
                boxes[row.id] = {
                    text: rules.boxText(row.special_price),
                    saved: row.special_price || "",
                    // "" | saving | saved | error | confirm
                    state: "",
                    reason: "",
                    // What is on its way to the shop, and whether the box
                    // was changed again meanwhile (see commitBox).
                    pending: undefined,
                    again: false,
                    refused: undefined,
                    stamp: undefined,
                };
            });

            this.boxes = boxes;
        },
        // One price cannot be right for every size or shade, so a product
        // with variations takes no shop-wide typed price. A campaign prices
        // the whole product, so there the box is open.
        readOnly: function (row) {
            return !this.forCampaign && !!row.has_variations;
        },
        percentOff: function (row) {
            return rules.percentOff(row.price, this.boxes[row.id] ? this.boxes[row.id].text : row.special_price);
        },
        warning: function (row) {
            return this.boxes[row.id] ? rules.boxWarning(row.price, this.boxes[row.id].text, this.forCampaign) : "";
        },
        errorLabel: function (reason) {
            const labels = {
                not_a_price: "price_sheet.error_not_a_price",
                not_lower: "price_sheet.error_not_lower",
                variations: "price_sheet.error_variations",
                not_found: "price_sheet.error_not_found",
            };

            return labels[reason] || "price_sheet.error_failed";
        },
        /**
         * The one line under a box: what the shop said about the last save,
         * else what is wrong with what is typed, else what kind of box it is.
         * Null when there is nothing to say.
         */
        note: function (row) {
            const box = this.boxes[row.id];

            if (!box) {
                return null;
            }

            if (box.state === "error") {
                return { text: this.$t(this.errorLabel(box.reason)), tone: "text-red-600", alert: true };
            }

            // The box of a percent offer was emptied: that would end the
            // offer, so it waits for a yes (see commitBox).
            if (box.state === "confirm") {
                return {
                    text: this.$t("price_sheet.clear_offer_confirm", { percent: row.offer ? row.offer.percent : "" }),
                    tone: "text-amber-700",
                    alert: true,
                    confirm: true,
                };
            }

            const warning = this.warning(row);

            if (warning === "not_lower") {
                return { text: this.$t("price_sheet.error_not_lower"), tone: "text-red-600", alert: false };
            }
            if (warning === "steep") {
                return { text: this.$t("price_sheet.warn_steep"), tone: "text-amber-700", alert: false };
            }
            if (this.readOnly(row)) {
                return { text: this.$t("price_sheet.has_variations"), tone: "text-gray-500", alert: false };
            }

            // A percent offer from the product's own page, while the box
            // still holds the price it comes to.
            if (row.offer && !row.offer.typed && rules.sameBox(rules.cleanPrice(box.text), box.saved)) {
                return {
                    text: row.offer.running
                        ? this.$t("price_sheet.percent_offer", { percent: row.offer.percent, date: row.offer.ends })
                        : this.$t("price_sheet.percent_offer_waiting", { percent: row.offer.percent, date: row.offer.starts }),
                    tone: "text-gray-500",
                    alert: false,
                };
            }

            return null;
        },
        boxClass: function (row) {
            const box = this.boxes[row.id];

            if (this.readOnly(row)) {
                return "border-gray-200 bg-gray-100 text-gray-400 cursor-not-allowed";
            }
            if (box.state === "error") {
                return "border-red-400 bg-red-50 text-red-700";
            }
            if (box.state === "saved") {
                return "border-emerald-500 bg-emerald-50 text-heading";
            }

            return "border-[#D9DBE9] bg-white text-heading focus:border-primary";
        },
        // Typing again clears the last verdict: it was about the old text.
        typing: function (row) {
            const box = this.boxes[row.id];

            if (box.state === "error" || box.state === "saved" || box.state === "confirm") {
                box.state = "";
                box.reason = "";
            }
        },
        // The box is being left (blur), or Enter was pressed (step 1): save
        // it if it needs saving, then move on.
        commit: function (index, step = 0) {
            const row = this.rows[index];

            if (row) {
                this.commitBox(row);
            }

            if (step) {
                this.move(index, step);
            }
        },
        /**
         * Saves a box whose price differs from what the shop holds.
         *
         * One save of a box at a time. Enter saves and moves on, and the blur
         * that the move causes arrives a moment later for the same box; and a
         * box can be corrected and left again before its first save has come
         * back. Two saves of one box on the way at once could reach the shop
         * in either order, so while `pending` is on its way a different price
         * only marks the box `again`: it is sent when the answer arrives.
         */
        commitBox: function (row) {
            const box = this.boxes[row.id];

            if (!box || this.readOnly(row)) {
                return;
            }

            const price = rules.cleanPrice(box.text);

            if (price === null) {
                box.state = "error";
                box.reason = "not_a_price";

                return;
            }

            if (box.pending !== undefined) {
                box.again = !rules.sameBox(price, box.pending);

                return;
            }

            // The price the shop has just refused: asking again would only
            // be refused again.
            if (box.state === "error" && box.refused !== undefined && rules.sameBox(price, box.refused)) {
                return;
            }

            if (rules.sameBox(price, box.saved)) {
                // Nothing to save; "499.00" is tidied back to "499".
                if (box.state !== "error") {
                    box.text = rules.boxText(box.saved);
                    box.state = box.state === "confirm" ? "" : box.state;
                }

                return;
            }

            // Emptying the box of a percent offer set on the product page
            // would end that offer - its dates and its flash sale flag with
            // it - and nothing here can bring it back. Moving down the sheet
            // selects each box's text, so one stray Backspace would do it:
            // it waits for a yes. A price typed in the sheet is the owner's
            // own, and typing a new price is a decision; neither is asked.
            if (price === "" && row.offer && !row.offer.typed && !this.forCampaign) {
                box.state = "confirm";

                return;
            }

            this.send([{ row: row, price: price }]);
        },
        endOffer: function (row) {
            return this.send([{ row: row, price: "" }]);
        },
        keepOffer: function (row) {
            const box = this.boxes[row.id];

            box.text = rules.boxText(box.saved);
            box.state = "";
        },
        // To the next box that can be typed in, as Enter and the arrow keys
        // do in a sheet. Stops at the first and the last row.
        move: function (index, step) {
            let next = index + step;

            while (next >= 0 && next < this.rows.length && this.readOnly(this.rows[next])) {
                next += step;
            }

            if (next >= 0 && next < this.rows.length) {
                this.focusBox(next);
            }
        },
        focusBox: function (index) {
            const box = document.getElementById("price-box-" + index);

            if (box) {
                box.focus();
                box.select();
            }
        },
        /**
         * A column copied from a sheet and pasted into a box fills this row
         * and the rows below it, and is saved in one request. A blank cell
         * skips its row. A single value is an ordinary paste.
         */
        paste: function (event, index) {
            const prices = rules.parsePaste(event.clipboardData ? event.clipboardData.getData("text") : "");

            if (prices.length === 0) {
                return;
            }

            event.preventDefault();

            const entries = [];

            prices.forEach((price, offset) => {
                const row = this.rows[index + offset];

                if (!row || price === undefined || this.readOnly(row)) {
                    return;
                }

                const box = this.boxes[row.id];

                if (price === null) {
                    box.state = "error";
                    box.reason = "not_a_price";

                    return;
                }

                box.text = rules.boxText(price);

                if (box.pending !== undefined) {
                    // A save of this box is on its way: the pasted price
                    // follows it (see commitBox).
                    box.again = !rules.sameBox(price, box.pending);
                } else if (!rules.sameBox(price, box.saved)) {
                    entries.push({ row: row, price: price });
                }
            });

            if (entries.length > 0) {
                this.send(entries);
            }
        },
        send: function (entries) {
            const payload = {
                rows: entries.map((entry) => ({ product_id: entry.row.id, special_price: entry.price })),
            };

            if (this.search.campaign_id) {
                payload.campaign_id = this.search.campaign_id;
            }

            // Each save is numbered, and each box remembers the number of its
            // own: an answer that comes back after the page of products has
            // changed finds a box that never asked for it, and is dropped.
            const stamp = ++this.sends;

            entries.forEach((entry) => {
                const box = this.boxes[entry.row.id];

                box.state = "saving";
                box.reason = "";
                box.pending = entry.price;
                box.refused = undefined;
                box.again = false;
                box.stamp = stamp;
            });

            return this.$store
                .dispatch("priceSheet/saveBoxes", payload)
                .then((res) => {
                    (res.data.data.rows || []).forEach((answer) => this.answered(answer, stamp));
                })
                .catch(() => {
                    // The request never came back with an answer (no
                    // connection, signed out, refused outright). The typed
                    // text stays in the box to be tried again.
                    entries.forEach((entry) => {
                        const box = this.boxes[entry.row.id];

                        if (box && box.stamp === stamp) {
                            box.state = "error";
                            box.reason = "failed";
                            box.pending = undefined;
                            box.again = false;
                        }
                    });
                });
        },
        // The shop's answer for one row: what is in force now, and whether
        // the typed price was taken.
        answered: function (answer, stamp) {
            const box = this.boxes[answer.product_id];

            // An answer for a page of products that has since been left.
            if (!box || box.stamp !== stamp) {
                return;
            }

            this.$store.commit("priceSheet/answer", {
                product_id: answer.product_id,
                special_price: answer.special_price,
                offer: answer.offer,
            });

            const sent = box.pending;

            box.pending = undefined;
            box.saved = answer.special_price || "";

            if (answer.status === "error") {
                // The typed text stays, with the reason beside it, so it can
                // be corrected rather than typed again from nothing.
                box.state = "error";
                box.reason = answer.reason || "failed";
                box.refused = sent;
            } else {
                // Left alone if the owner has already typed in the box again.
                if (rules.sameBox(rules.cleanPrice(box.text), sent)) {
                    box.text = rules.boxText(box.saved);
                }

                box.reason = "";
                box.state = answer.status === "unchanged" ? "" : "saved";

                if (box.state === "saved") {
                    setTimeout(() => {
                        if (box.state === "saved") {
                            box.state = "";
                        }
                    }, 2500);
                }
            }

            // The box was corrected while this save was on its way: now that
            // the shop has answered, what is in the box is sent.
            if (box.again) {
                box.again = false;

                const row = (this.rows || []).find((item) => item.id === answer.product_id);

                if (row) {
                    this.commitBox(row);
                }
            }
        },
        switchTarget: function () {
            this.list();
        },
        // The list follows the typing, once it pauses.
        searchSoon: function () {
            clearTimeout(this.searchTimer);
            this.searchTimer = setTimeout(() => this.list(), 400);
        },
        onlySpecial: function (event) {
            this.search.only_special = event.target.checked ? 1 : 0;
            this.list();
        },
        openChange: function (direction) {
            this.changeDirection = direction;
        },
        closeChange: function () {
            this.changeDirection = null;
        },
        // Every price on the sheet may be different now.
        changed: function (change) {
            this.changeDirection = null;
            alertService.success(this.$t("price_sheet.changed_done", { count: change.changed }));
            this.historyKey++;
            this.list(this.search.page);
        },
        // A change that came back as failed may still have been made (a
        // timeout on the way back). The dialog stays open on its message;
        // behind it the prices and the history are read again, so what
        // really happened is on the page before anybody tries a second time.
        changeFailed: function () {
            this.historyKey++;
            this.list(this.search.page);
        },
        undone: function () {
            this.list(this.search.page);
        },
    },
};
</script>
