<template>
    <LoadingComponent :props="loading" />
    <div class="col-12">
        <div class="db-card">
            <div class="db-card-header border-none">
                <h3 class="db-card-title">{{ $t('label.stock_adjustments') }}</h3>
                <div class="db-card-filter">
                    <router-link :to="{ name: 'admin.stock.adjustment.create' }" class="db-btn py-2 text-white bg-primary">
                        <i class="lab lab-line-add-circle"></i>
                        <span>{{ $t('button.add') }}</span>
                    </router-link>
                    <TableLimitComponent :method="list" :search="props.search" :page="paginationPage" />
                    <FilterComponent @click.prevent="handleSlide('stock-adjustment-filter')" />
                </div>
            </div>

            <div class="table-filter-div" id="stock-adjustment-filter">
                <form class="p-4 sm:p-5 mb-5 w-full d-block" @submit.prevent="search">
                    <div class="row">
                        <div class="col-12 sm:col-6 md:col-4 xl:col-3">
                            <label for="adjustmentType" class="db-field-title after:hidden">{{ $t('label.adjustment_type') }}</label>
                            <vue-select class="db-field-control f-b-custom-select" id="adjustmentType"
                                v-model="props.search.type" :options="typeOptions" label-by="name" value-by="id"
                                :closeOnSelect="true" :searchable="false" :clearOnClose="true" placeholder="--"
                                search-placeholder="--" />
                        </div>
                        <!-- Either side of the movement: what went into the
                             branch, and what a transfer took out of it. -->
                        <div class="col-12 sm:col-6 md:col-4 xl:col-3">
                            <label for="adjustmentBranch" class="db-field-title after:hidden">{{ $t('label.branch') }}</label>
                            <vue-select class="db-field-control f-b-custom-select" id="adjustmentBranch"
                                v-model="props.search.outlet_id" :options="outlets" label-by="name" value-by="id"
                                :closeOnSelect="true" :searchable="true" :clearOnClose="true"
                                :placeholder="$t('label.all_branch')" :search-placeholder="$t('label.search_branch')" />
                        </div>
                        <div class="col-12 sm:col-6 md:col-4 xl:col-3">
                            <label for="adjustmentReference" class="db-field-title after:hidden">{{ $t('label.reference_no') }}</label>
                            <input id="adjustmentReference" v-model="props.search.reference_no" type="text" class="db-field-control" />
                        </div>
                        <div class="col-12">
                            <div class="flex flex-wrap gap-3 mt-4">
                                <button class="db-btn py-2 text-white bg-primary">
                                    <i class="lab lab-line-search lab-font-size-16"></i>
                                    <span>{{ $t('button.search') }}</span>
                                </button>
                                <button type="button" class="db-btn py-2 text-white bg-gray-600" @click="clear">
                                    <i class="lab lab-line-cross lab-font-size-22"></i>
                                    <span>{{ $t('button.clear') }}</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </form>
            </div>

            <div class="db-table-responsive">
                <table class="db-table stripe">
                    <thead class="db-table-head">
                        <tr class="db-table-head-tr">
                            <th class="db-table-head-th">{{ $t('label.date') }}</th>
                            <th class="db-table-head-th">{{ $t('label.reference_no') }}</th>
                            <th class="db-table-head-th">{{ $t('label.adjustment_type') }}</th>
                            <th class="db-table-head-th">{{ $t('label.from_branch') }}</th>
                            <th class="db-table-head-th">{{ $t('label.to_branch') }}</th>
                            <th class="db-table-head-th text-right">{{ $t('label.total_items') }}</th>
                            <th class="db-table-head-th">{{ $t('label.created_by') }}</th>
                            <th class="db-table-head-th">{{ $t('label.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="db-table-body" v-if="adjustments.length > 0">
                        <tr class="db-table-body-tr" v-for="adjustment in adjustments" :key="adjustment.id">
                            <td class="db-table-body-td">{{ adjustment.converted_date }}</td>
                            <td class="db-table-body-td">
                                <span v-if="adjustment.reference_no">{{ adjustment.reference_no }}</span>
                                <span v-else-if="!adjustment.note">-</span>
                                <!-- The note says why - "Force total correction: 12 → 9" is the whole story. -->
                                <span v-if="adjustment.note" class="block text-xs text-gray-500 whitespace-normal max-w-[18rem]">
                                    {{ textShortener(adjustment.note, 70) }}
                                </span>
                            </td>
                            <td class="db-table-body-td">
                                <span class="db-table-badge text-xs font-medium" :class="typeClass(adjustment.type)">{{ typeLabel(adjustment.type) }}</span>
                            </td>
                            <!-- A blank branch on either side is the unassigned
                                 pool, not missing data, so it gets a name. -->
                            <td class="db-table-body-td">
                                {{ hasSource(adjustment.type) ? (adjustment.from_outlet || $t('label.unassigned')) : '-' }}
                            </td>
                            <td class="db-table-body-td">
                                {{ adjustment.type === enums.typeEnum.REMOVE ? '-' : (adjustment.to_outlet || $t('label.unassigned')) }}
                            </td>
                            <td class="db-table-body-td text-right tabular-nums">{{ adjustment.total_items }}</td>
                            <td class="db-table-body-td">{{ adjustment.creator || '-' }}</td>
                            <td class="db-table-body-td">
                                <div class="flex justify-start items-center gap-1.5">
                                    <button type="button" class="db-table-action view" @click.prevent="show(adjustment)">
                                        <i class="lab lab-line-eye"></i>
                                        <span class="db-tooltip">{{ $t('button.view') }}</span>
                                    </button>
                                    <!-- Undoing an add would take stock away by hand: never offered. -->
                                    <SmIconDeleteComponent v-if="adjustment.type !== enums.typeEnum.ADD" @click="destroy(adjustment.id)" />
                                </div>
                            </td>
                        </tr>
                    </tbody>
                    <!-- A failed request and an empty history look different:
                         a 401, a 403 and a 500 used to render as "No Data Found". -->
                    <tbody class="db-table-body" v-else-if="loadError">
                        <tr class="db-table-body-tr">
                            <td class="db-table-body-td text-center" colspan="8">
                                <div class="p-6">
                                    <p class="text-lg font-medium text-[#E93C3C]">{{ loadError }}</p>
                                    <button @click.prevent="list()" type="button" class="db-btn py-2 mt-4 mx-auto text-white bg-primary">
                                        <i class="lab lab-line-reset"></i>
                                        <span>{{ $t('button.reset') }}</span>
                                    </button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                    <tbody class="db-table-body" v-else>
                        <tr class="db-table-body-tr">
                            <td class="db-table-body-td text-center" colspan="8">
                                <div class="p-4">
                                    <div class="max-w-[300px] mx-auto mt-2">
                                        <img class="w-full h-full"
                                            :src="ENV.API_URL + '/images/default/not-found/not_found.png'" alt="Not Found">
                                    </div>
                                    <span class="block mt-3 text-lg">{{ $t('message.no_data_found') }}</span>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="flex items-center justify-between border-t border-gray-200 bg-white px-4 py-6"
                v-if="adjustments.length > 0">
                <PaginationSMBox :pagination="pagination" :method="list" />
                <div class="hidden sm:flex sm:flex-1 sm:items-center sm:justify-between">
                    <PaginationTextComponent :props="{ page: paginationPage }" />
                    <PaginationBox :pagination="pagination" :method="list" />
                </div>
            </div>
        </div>
    </div>

    <!-- Keyed on the row so opening another adjustment loads its own products. -->
    <StockAdjustmentShowModalComponent v-if="showModal.isShowModal" :key="showKey" :adjustment="showItem" :modal="showModal" />
</template>

<script>
import LoadingComponent from "../components/LoadingComponent";
import alertService from "../../../services/alertService";
import statusEnum from "../../../enums/modules/statusEnum";
import stockAdjustmentTypeEnum from "../../../enums/modules/stockAdjustmentTypeEnum";
import PaginationTextComponent from "../components/pagination/PaginationTextComponent";
import PaginationBox from "../components/pagination/PaginationBox";
import PaginationSMBox from "../components/pagination/PaginationSMBox";
import TableLimitComponent from "../components/TableLimitComponent";
import SmIconDeleteComponent from "../components/buttons/SmIconDeleteComponent";
import FilterComponent from "../components/buttons/collapse/FilterComponent";
import StockAdjustmentShowModalComponent from "./StockAdjustmentShowModalComponent";
import appService from "../../../services/appService";
import ENV from "../../../config/env";

export default {
    name: "StockAdjustmentListComponent",
    components: {
        TableLimitComponent,
        PaginationSMBox,
        PaginationBox,
        PaginationTextComponent,
        LoadingComponent,
        SmIconDeleteComponent,
        FilterComponent,
        StockAdjustmentShowModalComponent,
    },
    data() {
        return {
            loading: {
                isActive: false
            },
            enums: {
                typeEnum: stockAdjustmentTypeEnum,
            },
            props: {
                search: {
                    paginate: 1,
                    page: 1,
                    per_page: 10,
                    order_column: 'id',
                    order_type: 'desc',
                    type: null,
                    outlet_id: null,
                    reference_no: "",
                }
            },
            loadError: "",
            showModal: { isShowModal: false },
            showItem: {},
            showKey: 0,
            ENV: ENV
        }
    },
    computed: {
        adjustments: function () {
            return this.$store.getters['stockAdjustment/lists'];
        },
        pagination: function () {
            return this.$store.getters['stockAdjustment/pagination'];
        },
        paginationPage: function () {
            return this.$store.getters['stockAdjustment/page'];
        },
        outlets: function () {
            return this.$store.getters['outlet/lists'];
        },
        // Every kind the history can hold, old records included: Remove and
        // Recalculate can no longer be made, but what was made stays readable.
        typeOptions: function () {
            return [
                { id: stockAdjustmentTypeEnum.TRANSFER, name: this.$t('label.transfer_stock') },
                { id: stockAdjustmentTypeEnum.ADD, name: this.$t('label.add_stock') },
                { id: stockAdjustmentTypeEnum.RECALCULATE, name: this.$t('label.force_total_correction') },
                { id: stockAdjustmentTypeEnum.REMOVE, name: this.$t('label.remove_stock') },
            ];
        },
    },
    mounted() {
        this.list();
        this.$store.dispatch('outlet/lists', {
            paginate: 0,
            order_column: 'id',
            order_type: 'asc',
            status: statusEnum.ACTIVE
        }).catch((err) => {
            alertService.error(this.requestFailed(err));
        });
    },
    methods: {
        handleSlide: function (id) {
            return appService.handleSlide(id);
        },
        textShortener: function (text, number = 30) {
            return appService.textShortener(text, number);
        },
        hasSource: function (type) {
            // Add creates stock and a forced total names a single branch, so
            // neither has a "from" side to show.
            return type !== stockAdjustmentTypeEnum.ADD && type !== stockAdjustmentTypeEnum.RECALCULATE;
        },
        typeLabel: function (type) {
            if (type === stockAdjustmentTypeEnum.ADD) {
                return this.$t('label.add_stock');
            }
            if (type === stockAdjustmentTypeEnum.REMOVE) {
                return this.$t('label.remove_stock');
            }
            // Setting a branch to a counted figure - today that is the stock
            // edit's "Force total correction", behind the branch PIN.
            if (type === stockAdjustmentTypeEnum.RECALCULATE) {
                return this.$t('label.force_total_correction');
            }
            return this.$t('label.transfer_stock');
        },
        // Goods in: green. Goods moved: blue. A count that may have lowered
        // stock: amber, so it stands out in the history. Removed: red.
        typeClass: function (type) {
            if (type === stockAdjustmentTypeEnum.ADD) {
                return 'bg-emerald-100 text-emerald-700';
            }
            if (type === stockAdjustmentTypeEnum.RECALCULATE) {
                return 'bg-amber-100 text-amber-800';
            }
            if (type === stockAdjustmentTypeEnum.REMOVE) {
                return 'bg-red-100 text-red-700';
            }
            return 'bg-sky-100 text-sky-700';
        },
        requestFailed: function (err) {
            const status = err?.response?.status;
            const message = err?.response?.data?.message;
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
        search: function () {
            this.list();
        },
        clear: function () {
            this.props.search.paginate = 1;
            this.props.search.page = 1;
            this.props.search.type = null;
            this.props.search.outlet_id = null;
            this.props.search.reference_no = "";
            this.list();
        },
        list: function (page = 1) {
            this.loading.isActive = true;
            this.props.search.page = page;
            return this.$store.dispatch('stockAdjustment/lists', this.props.search).then(() => {
                this.loading.isActive = false;
                this.loadError = "";
            }).catch((err) => {
                this.loading.isActive = false;
                this.loadError = this.requestFailed(err);
                alertService.error(this.loadError);
            });
        },
        show: function (adjustment) {
            this.showItem = adjustment;
            this.showKey += 1;
            this.showModal.isShowModal = true;
        },
        destroy: function (id) {
            // Deleting removes the stock rows the adjustment wrote, which puts
            // the branch counts back where they were. The server refuses when
            // that would take stock away by hand.
            appService.destroyConfirmation().then(() => {
                this.loading.isActive = true;
                this.$store.dispatch('stockAdjustment/destroy', { id: id, search: this.props.search }).then(() => {
                    this.loading.isActive = false;
                    alertService.successFlip(null, this.$t('label.stock_adjustment'));
                }).catch((err) => {
                    this.loading.isActive = false;
                    alertService.error(this.requestFailed(err));
                });
            }).catch(() => {
                // Cancelled: nothing to do.
            });
        },
    }
}
</script>
