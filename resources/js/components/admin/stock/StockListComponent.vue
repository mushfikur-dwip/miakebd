<template>
    <LoadingComponent :props="loading" />
    <div class="col-12">
        <div class="db-card">
            <div class="db-card-header border-none">
                <h3 class="db-card-title">{{ $t('menu.stock') }}</h3>
                <div class="db-card-filter">
                    <!-- Kept out in the open rather than behind the Filter
                         toggle: a scanner fires the code then Enter, so the
                         field has to already have focus available. -->
                    <div class="flex items-center h-10 px-3 rounded-md border border-[#EFF0F6] bg-white">
                        <i class="lab lab-line-qrcode ltr:mr-2 rtl:ml-2"></i>
                        <input id="scanSku" ref="skuField" v-model="scanText" type="search"
                            :placeholder="$t('label.scan_or_type_barcode')" class="w-40 sm:w-52 px-1 text-sm"
                            @keyup.enter.prevent="scan" />
                    </div>
                    <!-- The rule itself, where the stock it governs is read.
                         Behind the branch PIN, so only someone trusted with
                         the drawer can let the shop sell what it has not got. -->
                    <button type="button" @click.prevent="askSwitch"
                        class="stock-zero-switch db-btn py-2 border"
                        :class="cannotBeZero ? 'border-emerald-500 text-emerald-700 bg-emerald-50'
                            : 'border-amber-500 text-amber-700 bg-amber-50'">
                        <!-- Font Awesome's pair, as on the POS branch lock: Iconly has no
                             closed lock, and lab-fill-lock rendered nothing. -->
                        <i class="fa-solid" :class="cannotBeZero ? 'fa-lock' : 'fa-lock-open'" aria-hidden="true"></i>
                        <span>{{ $t('message.stock_zero_switch_title') }}:
                            {{ cannotBeZero ? $t('label.on') : $t('label.off') }}</span>
                    </button>
                    <router-link :to="{ name: 'admin.stock.adjustment.list' }"
                        class="db-btn py-2 text-white bg-primary">
                        <i class="lab lab-line-stock"></i>
                        <span>{{ $t('label.stock_adjustment') }}</span>
                    </router-link>
                    <!-- Sales that went past recorded stock (2026-10-31). -->
                    <router-link :to="{ name: 'admin.stock.soldBeyondStock' }"
                        class="db-btn py-2 border border-red-200 text-red-700 bg-red-50">
                        <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                        <span>{{ $t('label.sold_beyond_stock') }}</span>
                    </router-link>
                    <!-- The server orders every row before it cuts the page,
                         so "low to high" opens on the lowest counts in the
                         shop, not the lowest of one page. -->
                    <div class="flex items-center gap-1.5">
                        <label for="stockSort" class="text-sm text-gray-500 whitespace-nowrap">{{ $t('label.sort_by') }}</label>
                        <div class="db-field-down-arrow">
                            <select id="stockSort" v-model="sortBy" @change="sort" class="db-card-filter-select">
                                <option value="newest">{{ $t('label.sort_stock_newest') }}</option>
                                <option value="stock_low">{{ $t('label.sort_stock_low') }}</option>
                                <option value="stock_high">{{ $t('label.sort_stock_high') }}</option>
                                <option value="name">{{ $t('label.sort_stock_name') }}</option>
                            </select>
                        </div>
                    </div>
                    <TableLimitComponent :method="list" :search="props.search" :page="paginationPage" />
                    <FilterComponent @click.prevent="handleSlide('stock-filter')" />
                    <div class="dropdown-group">
                        <ExportComponent />
                        <div class="dropdown-list db-card-filter-dropdown-list">
                            <PrintComponent :props="printObj" />
                            <ExcelComponent :method="xls" />
                        </div>
                    </div>
                </div>
            </div>

            <!-- Which branch the website's delivery orders take their stock
                 from (2026-11-10). Back office only: customers never see it. -->
            <div id="online-packing"
                class="mx-4 sm:mx-5 mb-4 flex flex-wrap items-center gap-x-3 gap-y-2 rounded-lg border border-[#EFF0F6] bg-[#F7F7FC] px-4 py-2.5">
                <i class="fa-solid fa-truck text-gray-500" aria-hidden="true"></i>
                <label for="onlinePackingBranch" class="text-sm font-medium text-heading">{{ $t('online_packing.label') }}</label>
                <div class="db-field-down-arrow">
                    <select id="onlinePackingBranch" :value="packingBranch" @change="setPacking($event)"
                        class="db-card-filter-select min-w-[11rem]">
                        <option value="">{{ $t('online_packing.whole_shop') }}</option>
                        <option v-for="outlet in outlets" :key="outlet.id" :value="outlet.id">{{ outlet.name }}</option>
                    </select>
                </div>
                <span class="text-xs text-gray-500 basis-full lg:basis-auto lg:flex-1">
                    {{ packingBranch ? $t('online_packing.hint_branch', { branch: packingBranchName }) : $t('online_packing.hint_none') }}
                </span>
            </div>

            <div class="table-filter-div" id="stock-filter">
                <form class="p-4 sm:p-5 mb-5 w-full d-block" @submit.prevent="search">
                    <div class="row">
                        <div class="col-12 sm:col-6 md:col-4 xl:col-3">
                            <label for="searchName" class="db-field-title after:hidden">
                                {{ $t("label.name") }}
                            </label>
                            <input id="searchName" v-model="props.search.product_name" type="text"
                                class="db-field-control" />
                        </div>

                        <div class="col-12 sm:col-6 md:col-4 xl:col-3">
                            <label for="searchBranch" class="db-field-title after:hidden">
                                {{ $t("label.branch") }}
                            </label>
                            <!-- 0 is the unassigned pool: everything recorded
                                 before branch-wise stock, plus delivery orders. -->
                            <vue-select class="db-field-control f-b-custom-select" id="searchBranch"
                                v-model="props.search.outlet_id" :options="branchOptions" label-by="name" value-by="id"
                                :closeOnSelect="true" :searchable="true" :clearOnClose="true"
                                :placeholder="$t('label.all_branch')" :search-placeholder="$t('label.search_branch')" />
                        </div>

                        <div class="col-12 sm:col-6 md:col-4 xl:col-3">
                            <label for="searchStatus" class="db-field-title after:hidden">
                                {{ $t("label.status") }}
                            </label>
                            <vue-select class="db-field-control f-b-custom-select" id="searchStatus"
                                v-model="props.search.status"
                                :options="[{ id: enums.statusEnum.ACTIVE, name: $t('label.active') }, { id: enums.statusEnum.INACTIVE, name: $t('label.inactive') }]"
                                label-by="name" value-by="id" :closeOnSelect="true" :searchable="true" :clearOnClose="true"
                                placeholder="--" search-placeholder="--" />
                        </div>

                        <div class="col-12">
                            <div class="flex flex-wrap gap-3 mt-4">
                                <button class="db-btn py-2 text-white bg-primary">
                                    <i class="lab lab-line-search lab-font-size-16"></i>
                                    <span>{{ $t("button.search") }}</span>
                                </button>
                                <button class="db-btn py-2 text-white bg-gray-600" @click="clear">
                                    <i class="lab lab-line-cross lab-font-size-22"></i>
                                    <span>{{ $t("button.clear") }}</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </form>
            </div>

            <div class="db-table-responsive">
                <table class="db-table stripe" id="print">
                    <thead class="db-table-head">
                        <tr class="db-table-head-tr">
                            <th class="db-table-head-th">
                                {{ $t('label.name') }}
                            </th>
                            <th class="db-table-head-th">
                                {{ $t('label.sku') }}
                            </th>
                            <th class="db-table-head-th">
                                {{ $t('label.quantity') }}
                            </th>
                            <th class="db-table-head-th">
                                {{ $t('label.branch_stock') }}
                            </th>
                            <th class="db-table-head-th">
                                {{ $t('label.status') }}
                            </th>
                            <th class="db-table-head-th">
                                {{ $t('label.actions') }}
                            </th>
                        </tr>
                    </thead>
                    <tbody class="db-table-body" v-if="stocks.length > 0">
                        <tr class="db-table-body-tr" v-for="stock in stocks" :key="stock">
                            <td class="db-table-body-td">
                                {{ textShortener(stock.product_name, 40) }}
                                <span v-if="stock.variation_names"> ( {{ $t('label.variation') }} : {{ stock.variation_names
                                }} )</span>
                            </td>
                            <td class="db-table-body-td">{{ stock.sku || '-' }}</td>
                            <td class="db-table-body-td">
                                {{ stock.stock }}
                                <!-- Can Purchasable = No: the storefront ignores
                                     this count and treats the product as always
                                     available. The real figure still shows here
                                     so it can be corrected. -->
                                <span v-if="!stock.stock_tracked"
                                    class="ml-1 text-[10px] px-1.5 py-0.5 rounded bg-amber-100 text-amber-700">
                                    {{ $t('label.not_stock_controlled') }}
                                </span>
                                <!-- Switch off: the count stops at 0 and the
                                     units sold past it are said here, in the
                                     column the owner reads first - the branch
                                     chips alone were easy to miss. -->
                                <span v-if="stock.billed_beyond > 0" class="block mt-1 text-[11px] text-amber-700">
                                    {{ $t('message.stock_billed_beyond', { n: stock.billed_beyond }) }}
                                </span>
                            </td>
                            <td class="db-table-body-td">
                                <div class="flex flex-wrap gap-1.5">
                                    <!-- Amber where the branch owes units it
                                         already billed; grey where it simply
                                         holds nothing. The two are different. -->
                                    <span v-for="outletStock in stock.outlet_stocks" :key="outletStock.outlet_name"
                                        class="whitespace-nowrap text-xs px-2 py-1 rounded"
                                        :class="outletStock.billed_beyond > 0 ? 'bg-amber-100 text-amber-800'
                                            : (outletStock.quantity > 0 ? 'bg-gray-100' : 'bg-gray-50 text-gray-400')">
                                        {{ outletStock.outlet_name }}: <b>{{ outletStock.quantity }}</b>
                                        <template v-if="outletStock.billed_beyond > 0"> (−{{ outletStock.billed_beyond }})</template>
                                    </span>
                                </div>
                            </td>
                            <td class="db-table-body-td">
                                <span :class="statusClass(stock.status)">
                                    {{ enums.statusEnumArray[stock.status] }}
                                </span>
                            </td>
                            <td class="db-table-body-td hidden-print">
                                <!-- A plain button, not SmIconEditComponent -
                                     that one is a router-link to an edit page,
                                     and this edit happens in a dialog. -->
                                <button class="db-table-action edit" @click.prevent="edit(stock)">
                                    <i class="lab lab-line-edit"></i>
                                    <span class="db-tooltip">{{ $t('button.edit') }}</span>
                                </button>
                            </td>
                        </tr>
                    </tbody>
                    <!-- A failed request and an empty catalogue are different
                         things and now look different. Every 401, 403 and 500
                         used to render as the same "No Data Found" picture. -->
                    <tbody class="db-table-body" v-else-if="loadError">
                        <tr class="db-table-body-tr">
                            <td class="db-table-body-td text-center" colspan="6">
                                <div class="p-6">
                                    <p class="text-lg font-medium text-[#E93C3C]">{{ loadError }}</p>
                                    <p class="text-sm text-gray-500 mt-1">{{ $t('message.stock_load_failed') }}</p>
                                    <button @click.prevent="list()" type="button"
                                        class="db-btn py-2 mt-4 mx-auto text-white bg-primary">
                                        <i class="lab lab-line-reset"></i>
                                        <span>{{ $t('button.reset') }}</span>
                                    </button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                    <tbody class="db-table-body" v-else>
                        <tr class="db-table-body-tr">
                            <td class="db-table-body-td text-center" colspan="6">
                                <div class="p-4">
                                    <div class="max-w-[300px] mx-auto mt-2">
                                        <img class="w-full h-full" :src="ENV.API_URL+'/images/default/not-found/not_found.png'" alt="Not Found">
                                    </div>
                                    <span class="d-block mt-3 text-lg">{{ $t('message.no_data_found') }}</span>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="flex items-center justify-between border-t border-gray-200 bg-white px-4 py-6" v-if="stocks.length > 0">
                <PaginationSMBox :pagination="pagination" :method="list" />
                <div class="hidden sm:flex sm:flex-1 sm:items-center sm:justify-between">
                    <PaginationTextComponent :props="{ page: paginationPage }" />
                    <PaginationBox :pagination="pagination" :method="list" />
                </div>
            </div>
        </div>
    </div>

    <!-- Keyed on the row so reopening on a different product rebuilds the
         branch lines instead of showing the previous product's numbers. -->
    <StockEditModalComponent v-if="editModal.isShowModal" :key="editKey" :item="editItem" :modal="editModal"
        :outlets="outlets" v-on:saved="list(props.search.page)" />

    <!-- Turning the rule on or off: which way it is going, what that means,
         and the branch PIN. -->
    <div v-if="switchModal" class="fixed inset-0 z-50 p-3 w-screen h-dvh overflow-y-auto bg-black/50">
        <div class="w-full rounded-xl mx-auto bg-white max-w-lg mt-16">
            <div class="flex items-center justify-between gap-2 py-4 px-4 border-b border-slate-100">
                <h3 class="text-lg font-bold">{{ $t('message.stock_zero_switch_title') }}</h3>
                <button @click="closeSwitch" type="button" class="lab-line-circle-cross text-lg text-danger"></button>
            </div>
            <form class="d-block w-full p-4" @submit.prevent="saveSwitch">
                <p class="text-sm mb-3" :class="switchTo ? 'text-emerald-700' : 'text-amber-700'">
                    {{ switchTo ? $t('message.stock_zero_switch_on') : $t('message.stock_zero_switch_off') }}
                </p>

                <div class="form-col-12">
                    <label for="switchBranch" class="db-field-title required">{{ $t('label.branch') }}</label>
                    <select id="switchBranch" v-model="switchOutlet" class="db-field-control">
                        <option v-for="outlet in outlets" :key="outlet.id" :value="outlet.id">{{ outlet.name }}</option>
                    </select>
                </div>

                <div class="form-col-12 mt-3">
                    <label for="switchPin" class="db-field-title required">{{ $t('message.stock_zero_switch_pin') }}</label>
                    <input id="switchPin" v-model="switchPin" type="password" inputmode="numeric" autocomplete="off"
                        class="db-field-control" />
                </div>

                <small class="db-field-alert d-block mt-2" v-if="switchError">{{ switchError }}</small>

                <div class="modal-btns mt-6">
                    <button type="submit" class="modal-btn-fill" :disabled="!switchPin">
                        <i class="fa-solid fa-circle-check"></i>
                        <span>{{ $t('button.save') }}</span>
                    </button>
                    <button type="button" class="modal-btn-outline" @click="closeSwitch">
                        <i class="fa-solid fa-circle-xmark"></i>
                        <span>{{ $t('button.close') }}</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</template>
<script>
import LoadingComponent from "../components/LoadingComponent";
import alertService from "../../../services/alertService";
import statusEnum from "../../../enums/modules/statusEnum";
import PaginationTextComponent from "../components/pagination/PaginationTextComponent";
import PaginationBox from "../components/pagination/PaginationBox";
import PaginationSMBox from "../components/pagination/PaginationSMBox";
import appService from "../../../services/appService";
import TableLimitComponent from "../components/TableLimitComponent";
import SmIconSidebarModalEditComponent from "../components/buttons/SmIconSidebarModalEditComponent";
import SmIconDeleteComponent from "../components/buttons/SmIconDeleteComponent";
import SmIconViewComponent from "../components/buttons/SmIconViewComponent";
import FilterComponent from "../components/buttons/collapse/FilterComponent";
import ExportComponent from "../components/buttons/export/ExportComponent";
import PrintComponent from "../components/buttons/export/PrintComponent";
import ExcelComponent from "../components/buttons/export/ExcelComponent";
import forEach from "lodash/forEach";
import ENV from "../../../config/env";
import StockEditModalComponent from "./StockEditModalComponent";

// What each "Sort by" choice asks the server for. "Newest first" is the
// order the page always opened in.
const SORTS = {
    newest: { order_column: 'id', order_type: 'desc' },
    stock_low: { order_column: 'stock', order_type: 'asc' },
    stock_high: { order_column: 'stock', order_type: 'desc' },
    name: { order_column: 'name', order_type: 'asc' },
};

export default {
    name: "StockListComponent",
    components: {
        StockEditModalComponent,
        TableLimitComponent,
        PaginationSMBox,
        PaginationBox,
        PaginationTextComponent,
        LoadingComponent,
        SmIconSidebarModalEditComponent,
        SmIconDeleteComponent,
        SmIconViewComponent,
        FilterComponent,
        ExportComponent,
        PrintComponent,
        ExcelComponent
    },
    data() {
        return {
            loading: {
                isActive: false
            },
            enums: {
                statusEnum: statusEnum,
                statusEnumArray: {
                    [statusEnum.ACTIVE]: this.$t("label.active"),
                    [statusEnum.INACTIVE]: this.$t("label.inactive")
                },
            },
            printLoading: true,
            printObj: {
                id: "print",
                popTitle: this.$t("menu.stock"),
            },
            props: {
                search: {
                    paginate: 1,
                    page: 1,
                    per_page: 10,
                    order_column: 'id',
                    order_type: 'desc',
                    product_name: "",
                    sku: "",
                    outlet_id: null,
                    status: null,
                }
            },
            editModal: { isShowModal: false },
            // The scan box's own text. The code the list is filtered by is
            // props.search.sku; a scan that finds its item empties this.
            scanText: "",
            sortBy: "newest",
            editItem: {},
            editKey: 0,
            loadError: "",
            // The "stock cannot be zero" switch's dialog: which way it is
            // being moved, against which branch, and the PIN.
            switchModal: false,
            switchTo: true,
            switchOutlet: null,
            switchPin: "",
            switchError: "",
            ENV: ENV
        }
    },
    computed: {
        stocks: function () {
            return this.$store.getters['stock/lists'];
        },
        outlets: function () {
            return this.$store.getters['outlet/lists'];
        },
        branchOptions: function () {
            // Id 0 stands for the unassigned pool, which has no outlet row of
            // its own but is still a thing you need to be able to filter on.
            return [{ id: 0, name: this.$t('label.unassigned') }].concat(this.outlets);
        },
        pagination: function () {
            return this.$store.getters['stock/pagination'];
        },
        paginationPage: function () {
            return this.$store.getters['stock/page'];
        },
        cannotBeZero: function () {
            return this.$store.getters['stock/setup'].stock_cannot_be_zero !== false;
        },
        // The branch website delivery orders take stock from; '' = the whole shop.
        packingBranch: function () {
            return this.$store.getters['stock/setup'].online_packing_outlet_id || '';
        },
        packingBranchName: function () {
            const outlet = (this.outlets || []).find((candidate) => candidate.id === this.packingBranch);
            return outlet ? outlet.name : '';
        },
    },
    mounted() {
        this.list();
        // Which position the switch is in. It governs what the numbers in the
        // table mean, so the page reads it alongside them.
        this.$store.dispatch('stock/setup').catch(() => {
            // Left at "on", the safe position - the table simply shows the
            // real figures, which is what it did before this switch existed.
        });
        this.$store.dispatch('outlet/lists', {
            paginate: 0,
            order_column: 'id',
            order_type: 'asc',
            status: statusEnum.ACTIVE
        }).catch((err) => {
            // Branches feed both the filter and the edit dialog. Failing
            // silently left both empty with nothing said about why.
            alertService.error(this.requestFailed(err));
        });
    },
    methods: {
        permissionChecker(e) {
            return appService.permissionChecker(e);
        },
        statusClass: function (status) {
            return appService.statusClass(status);
        },
        textShortener: function (text, number = 30) {
            return appService.textShortener(text, number);
        },
        handleSlide: function (id) {
            return appService.handleSlide(id);
        },
        search: function () {
            this.list();
        },
        /** Saves the branch website delivery orders take their stock from ('' = the whole shop). */
        setPacking: function (event) {
            const chosen = event.target.value ? Number(event.target.value) : null;
            this.loading.isActive = true;
            this.$store.dispatch('stock/onlinePacking', { outlet_id: chosen }).then(() => {
                this.loading.isActive = false;
                alertService.success(chosen
                    ? this.$t('online_packing.saved', { branch: this.packingBranchName })
                    : this.$t('online_packing.saved_none'));
            }).catch((err) => {
                this.loading.isActive = false;
                // Back to what is really saved.
                event.target.value = this.packingBranch;
                alertService.error(this.requestFailed(err));
            });
        },
        /** Opens the dialog on the opposite position to the current one. */
        askSwitch: function () {
            this.switchTo = !this.cannotBeZero;
            this.switchOutlet = this.outlets.length ? this.outlets[0].id : null;
            this.switchPin = "";
            this.switchError = "";
            this.switchModal = true;
        },
        closeSwitch: function () {
            this.switchModal = false;
            this.switchPin = "";
            this.switchError = "";
        },
        saveSwitch: function () {
            this.switchError = "";
            this.loading.isActive = true;

            this.$store.dispatch('stock/updateSetup', {
                outlet_id: this.switchOutlet,
                stock_cannot_be_zero: this.switchTo,
                pin: this.switchPin,
            }).then(() => {
                this.loading.isActive = false;
                this.closeSwitch();
                alertService.success(this.$t('message.stock_zero_switch_saved'));
                // The figures mean something different now: 0-with-a-remark
                // instead of a negative, or the other way round.
                this.list(this.props.search.page);
            }).catch((err) => {
                this.loading.isActive = false;
                // A wrong PIN and a lockout both come back with a message the
                // page shows as-is; anything else is a real failure.
                this.switchError = err.response?.data?.message
                    || err.response?.data?.errors?.pin?.[0]
                    || this.$t('message.something_wrong');
            });
        },
        edit: function (stock) {
            this.editItem = stock;
            this.editKey += 1;
            this.editModal.isShowModal = true;
        },
        /**
         * A scan, or a typed code and Enter: the list narrows to the code.
         * When it finds the item the box empties, ready for the next scan,
         * and the list shows that item until the next scan replaces it. When
         * it finds nothing, or the request fails, the code stays in the box to
         * be read and corrected. A next scan typed while this one loaded is
         * left alone. Enter on an empty box shows the whole list again.
         */
        scan: function () {
            const code = String(this.scanText ?? "").trim();
            if (code === "") {
                this.scanText = "";
                if (this.props.search.sku === "") {
                    return Promise.resolve();
                }
                this.props.search.sku = "";
                return this.list();
            }
            this.props.search.sku = code;
            return this.list().then((loaded) => {
                if (loaded && this.stocks.length > 0 && String(this.scanText ?? "").trim() === code) {
                    this.scanText = "";
                }
                this.$nextTick(() => this.$refs.skuField?.focus());
            });
        },
        sort: function () {
            const order = SORTS[this.sortBy] || SORTS.newest;
            this.props.search.order_column = order.order_column;
            this.props.search.order_type = order.order_type;
            return this.list();
        },
        clear: function () {
            this.props.search.paginate = 1;
            this.props.search.page = 1;
            this.props.search.product_name = "";
            this.props.search.sku = "";
            this.scanText = "";
            this.props.search.outlet_id = null;
            this.props.search.status = null;
            this.list();
        },
        /**
         * A swallowed error here is why "the stock page is empty" was so hard
         * to pin down: a 401, a 403 and a 500 all rendered as the same cheerful
         * "No Data Found!" illustration, so there was nothing to tell apart a
         * genuinely empty catalogue from a request that never succeeded.
         */
        requestFailed: function (err) {
            const status = err?.response?.status;
            const message = err?.response?.data?.message;

            // The server's own words come first. A 401 is not always "log in
            // again" - EnsureUserIsActive answers 401 with "This account is no
            // longer active", which is a different problem with a different
            // fix, and showing the generic line would hide it.
            if (message) {
                return message;
            }
            if (status === 401) {
                return this.$t('message.session_expired');
            }
            if (status === 403) {
                return this.$t('message.permission_denied');
            }
            return err?.message || this.$t('message.something_wrong');
        },
        list: function (page = 1) {
            this.loading.isActive = true;
            this.props.search.page = page;
            // Resolves true when the list arrived and false when it failed, so
            // a scan can tell "found" from rows left on screen from before.
            return this.$store.dispatch('stock/lists', this.props.search).then(res => {
                this.loading.isActive = false;
                this.loadError = "";
                return true;
            }).catch((err) => {
                this.loading.isActive = false;
                this.loadError = this.requestFailed(err);
                alertService.error(this.loadError);
                return false;
            });
        },
        xls: function () {
            this.loading.isActive = true;
            this.$store.dispatch("stock/export", this.props.search).then((res) => {
                this.loading.isActive = false;
                const blob = new Blob([res.data], {
                    type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
                });
                const link = document.createElement("a");
                link.href = URL.createObjectURL(blob);
                link.download = this.$t("menu.stock") + ".xlsx";
                link.click();
                URL.revokeObjectURL(link.href);
            }).catch((err) => {
                this.loading.isActive = false;
                alertService.downloadError(err);
            });
        },
    }
}
</script>

<style scoped>
@media print {
    .hidden-print {
        display: none !important;
    }
}</style>
