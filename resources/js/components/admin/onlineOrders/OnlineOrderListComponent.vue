<template>
    <LoadingComponent :props="loading" />
    <div class="col-12">
        <div class="db-card">
            <div class="db-card-header border-none">
                <h3 class="db-card-title">{{ $t('menu.online_orders') }}</h3>
                <div class="db-card-filter">
                    <MonthFilterComponent :search="props.search" :method="list" :allMonths="searchingById"
                        @change="modelValue = $event" />
                    <TableLimitComponent :method="list" :search="props.search" :page="paginationPage" />
                    <FilterComponent @click.prevent="handleSlide('onlineorder-filter')" />
                    <div class="dropdown-group">
                        <ExportComponent />
                        <div class="dropdown-list db-card-filter-dropdown-list">
                            <PrintComponent :props="printObj" />
                            <ExcelComponent :method="xls" />
                        </div>
                    </div>
                    <!-- An order taken on Facebook, Messenger, WhatsApp... typed in by staff. -->
                    <router-link v-if="permissionChecker('online-orders')" :to="{ name: 'admin.order.create' }"
                        class="db-btn h-[37px] text-white bg-primary">
                        <i class="lab lab-line-add-circle" aria-hidden="true"></i>
                        <span>{{ $t('manual_order.add_order') }}</span>
                    </router-link>
                </div>
            </div>

            <div class="table-filter-div" id="onlineorder-filter">
                <form class="p-4 sm:p-5 mb-5 w-full d-block" @submit.prevent="search">
                    <div class="row">
                        <div class="col-12 sm:col-6 md:col-4 xl:col-3">
                            <label for="order_id" class="db-field-title after:hidden">{{ $t('label.order_id') }}</label>
                            <input id="order_id" v-model="props.search.order_serial_no" type="text"
                                class="db-field-control">
                        </div>

                        <div class="col-12 sm:col-6 md:col-4 xl:col-3">
                            <label for="searchStatus" class="db-field-title after:hidden">
                                {{ $t('label.status') }}
                            </label>
                            <vue-select class="db-field-control f-b-custom-select" id="searchStatus"
                                v-model="props.search.status" :options="[
                                    { id: enums.orderStatusEnum.PENDING, name: $t('label.pending') },
                                    { id: enums.orderStatusEnum.CONFIRMED, name: $t('label.confirmed') },
                                    { id: enums.orderStatusEnum.ON_THE_WAY, name: $t('label.on_the_way') },
                                    { id: enums.orderStatusEnum.DELIVERED, name: $t('label.delivered') },
                                    { id: enums.orderStatusEnum.CANCELED, name: $t('label.canceled') },
                                    { id: enums.orderStatusEnum.REJECTED, name: $t('label.rejected') }
                                ]" label-by="name" value-by="id" :closeOnSelect="true" :searchable="true"
                                :clearOnClose="true" placeholder="--" search-placeholder="--" />
                        </div>

                        <div class="col-12 sm:col-6 md:col-4 xl:col-3">
                            <label for="user_id" class="db-field-title">
                                {{ $t("label.customer") }}
                            </label>
                            <vue-select class="db-field-control f-b-custom-select" id="user_id"
                                v-model="props.search.user_id" :options="customers" label-by="name" value-by="id"
                                :closeOnSelect="true" :searchable="true" :clearOnClose="true" placeholder="--"
                                search-placeholder="--" />
                        </div>

                        <div class="col-12 sm:col-6 md:col-4 xl:col-3">
                            <label for="searchChannel" class="db-field-title after:hidden">
                                {{ $t('manual_order.channel') }}
                            </label>
                            <vue-select class="db-field-control f-b-custom-select" id="searchChannel"
                                v-model="props.search.source" :options="channelOptions" label-by="name" value-by="id"
                                :closeOnSelect="true" :searchable="true" :clearOnClose="true" placeholder="--"
                                search-placeholder="--" />
                        </div>

                        <div class="col-12 sm:col-6 md:col-4 xl:col-3">
                            <label for="searchStartDate" class="db-field-title after:hidden">
                                {{ $t('label.date') }}
                            </label>
                            <Datepicker hideInputIcon autoApply :enableTimePicker="false" utc="false" 
                                @update:modelValue="handleDate" v-model="modelValue" :range="true" >
                            </Datepicker>
                        </div>

                        <div class="col-12">
                            <div class="flex flex-wrap gap-3 mt-4">
                                <button class="db-btn py-2 text-white bg-primary">
                                    <i class="lab lab-line-search lab-font-size-16"></i>
                                    <span>{{ $t('button.search') }}</span>
                                </button>
                                <button class="db-btn py-2 text-white bg-gray-600" @click="clear">
                                    <i class="lab lab-line-cross lab-font-size-22"></i>
                                    <span>{{ $t('button.clear') }}</span>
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
                            <th class="db-table-head-th">{{ $t('label.order_id') }}</th>
                            <th class="db-table-head-th">{{ $t('label.order_type') }}</th>
                            <th class="db-table-head-th">{{ $t('label.customer') }}</th>
                            <th class="db-table-head-th">{{ $t('label.amount') }}</th>
                            <th class="db-table-head-th">{{ $t('label.date') }}</th>
                            <th class="db-table-head-th">{{ $t('label.status') }}</th>
                            <th class="db-table-head-th hidden-print" v-if="permissionChecker('online-orders')">
                                {{ $t('label.action') }}
                            </th>
                        </tr>
                    </thead>
                    <tbody class="db-table-body" v-if="orders.length > 0">
                        <tr class="db-table-body-tr" v-for="order in orders" :key="order">
                            <td class="db-table-body-td">
                                {{ order.order_serial_no }}
                                <!-- Sold beyond stock: a line went past what the shop held. -->
                                <span v-if="order.beyond_stock > 0"
                                    class="ml-1 inline-block whitespace-nowrap rounded px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-red-600 bg-red-50">
                                    {{ $t('label.beyond_stock') }}
                                </span>

                            </td>
                            <td class="db-table-body-td">
                                <span :class="statusClass(order.order_type)">
                                    {{ enums.orderTypeEnumArray[order.order_type] }}
                                </span>
                                <!-- Typed in by staff: where the order came from. -->
                                <span v-if="order.is_manual"
                                    class="ml-1 inline-flex items-center gap-1 whitespace-nowrap rounded px-1.5 py-0.5 text-[11px] font-medium"
                                    :class="channelClass(order.source)">
                                    <i :class="channelIcon(order.source)" aria-hidden="true"></i>
                                    {{ order.channel_name }}
                                </span>
                            </td>

                            <td class="db-table-body-td">
                                {{ textShortener(order.user.name, 20) }}
                            </td>
                            <td class="db-table-body-td">{{ order.total_amount_price }}</td>
                            <td class="db-table-body-td">
                                {{ order.order_datetime }}
                            </td>
                            <td class="db-table-body-td">
                                <span class="db-table-badge" :class="orderStatusClass(order.status)">
                                    {{ enums.orderStatusEnumArray[order.status] }}
                                </span>
                            </td>
                            <td class="db-table-body-td hidden-print" v-if="permissionChecker('online-orders')">
                                <div class="flex justify-start items-center sm:items-start sm:justify-start gap-1.5">
                                    <SmIconViewComponent :link="'admin.order.show'" :id="order.id"
                                        v-if="permissionChecker('online-orders')" />
                                </div>
                            </td>
                        </tr>
                    </tbody>
                    <tbody class="db-table-body" v-else>
                        <tr class="db-table-body-tr">
                            <td class="db-table-body-td text-center" colspan="7">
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

            <div class="flex items-center justify-between border-t border-gray-200 bg-white px-4 py-6" v-if="orders.length > 0">
                <PaginationSMBox :pagination="pagination" :method="list" />
                <div class="hidden sm:flex sm:flex-1 sm:items-center sm:justify-between">
                    <PaginationTextComponent :props="{ page: paginationPage }" />
                    <PaginationBox :pagination="pagination" :method="list" />
                </div>
            </div>
        </div>
    </div>
</template>
<script>
import LoadingComponent from "../components/LoadingComponent";
import alertService from "../../../services/alertService";
import PaginationTextComponent from "../components/pagination/PaginationTextComponent";
import PaginationBox from "../components/pagination/PaginationBox";
import PaginationSMBox from "../components/pagination/PaginationSMBox";
import appService from "../../../services/appService";
import orderStatusEnum from "../../../enums/modules/orderStatusEnum";
import orderTypeEnum from "../../../enums/modules/orderTypeEnum";
import sourceEnum from "../../../enums/modules/sourceEnum";
import TableLimitComponent from "../components/TableLimitComponent";
import MonthFilterComponent from "../components/MonthFilterComponent";
import monthService from "../../../services/monthService";
import SmIconDeleteComponent from "../components/buttons/SmIconDeleteComponent";
import SmIconViewComponent from "../components/buttons/SmIconViewComponent";
import FilterComponent from "../components/buttons/collapse/FilterComponent";
import ExportComponent from "../components/buttons/export/ExportComponent";
import PrintComponent from "../components/buttons/export/PrintComponent";
import ExcelComponent from "../components/buttons/export/ExcelComponent";
import statusEnum from "../../../enums/modules/statusEnum";
import Datepicker from "@vuepic/vue-datepicker";
import "@vuepic/vue-datepicker/dist/main.css";
import ENV from "../../../config/env";

export default {
    name: "OnlineOrderListComponent",
    components: {
        TableLimitComponent,
        MonthFilterComponent,
        PaginationSMBox,
        PaginationBox,
        PaginationTextComponent,
        LoadingComponent,
        SmIconDeleteComponent,
        SmIconViewComponent,
        FilterComponent,
        ExportComponent,
        PrintComponent,
        ExcelComponent,
        Datepicker
    },
    data() {
        const month = monthService.monthOf();
        return {
            loading: {
                isActive: false
            },
            enums: {
                orderStatusEnum: orderStatusEnum,
                orderTypeEnum: orderTypeEnum,
                orderStatusEnumArray: {
                    [orderStatusEnum.PENDING]: this.$t("label.pending"),
                    [orderStatusEnum.CONFIRMED]: this.$t("label.confirmed"),
                    [orderStatusEnum.ON_THE_WAY]: this.$t("label.on_the_way"),
                    [orderStatusEnum.DELIVERED]: this.$t("label.delivered"),
                    [orderStatusEnum.CANCELED]: this.$t("label.canceled"),
                    [orderStatusEnum.REJECTED]: this.$t("label.rejected"),
                },
                orderTypeEnumArray: {
                    [orderTypeEnum.DELIVERY]: this.$t("label.delivery"),
                    [orderTypeEnum.PICK_UP]: this.$t("label.pick_up")
                }
            },
            printLoading: true,
            printObj: {
                id: "print",
                popTitle: this.$t("menu.online_orders"),
            },
            props: {
                search: {
                    paginate: 1,
                    page: 1,
                    per_page: 10,
                    order_column: 'id',
                    order_by: "desc",
                    order_serial_no: "",
                    user_id: null,
                    excepts: orderTypeEnum.POS,
                    status: null,
                    // Where the order came from: the website, or a channel staff typed it in from.
                    source: null,
                    active: statusEnum.ACTIVE,
                    from_date: month.from_date,
                    to_date: month.to_date,
                }
            },
            modelValue: monthService.dates(month),
            searchingById: false,
            ENV: ENV
        }
    },
    mounted() {
        this.list();
        this.$store.dispatch('user/lists', {
            order_column: 'id',
            order_type: 'asc',
            status: statusEnum.ACTIVE
        });
    },
    computed: {
        orders: function () {
            return this.$store.getters['onlineOrder/lists'];
        },
        customers: function () {
            // "name - phone", so this filter can be found by number too.
            return appService.customerOptions(this.$store.getters['user/lists']);
        },
        pagination: function () {
            return this.$store.getters['onlineOrder/pagination'];
        },
        channelOptions: function () {
            return [
                { id: sourceEnum.WEB, name: this.$t('manual_order.website') },
                { id: sourceEnum.FACEBOOK, name: this.$t('manual_order.facebook') },
                { id: sourceEnum.MESSENGER, name: this.$t('manual_order.messenger') },
                { id: sourceEnum.WHATSAPP, name: this.$t('manual_order.whatsapp') },
                { id: sourceEnum.INSTAGRAM, name: this.$t('manual_order.instagram') },
                { id: sourceEnum.PHONE, name: this.$t('manual_order.phone_call') },
                { id: sourceEnum.OTHER, name: this.$t('manual_order.other') },
            ];
        },
        paginationPage: function () {
            return this.$store.getters['onlineOrder/page'];
        }
    },
    methods: {
        permissionChecker(e) {
            return appService.permissionChecker(e);
        },
        statusClass: function (status) {
            return appService.statusClass(status);
        },
        handleSlide: function (id) {
            return appService.handleSlide(id);
        },
        orderStatusClass: function (status) {
            return appService.orderStatusClass(status);
        },
        channelClass: function (source) {
            return {
                [sourceEnum.FACEBOOK]: 'text-[#1877F2] bg-[#E7F0FE]',
                [sourceEnum.MESSENGER]: 'text-[#0A7CFF] bg-[#E6F2FF]',
                [sourceEnum.WHATSAPP]: 'text-[#128C4B] bg-[#E3F7EA]',
                [sourceEnum.INSTAGRAM]: 'text-[#C1356F] bg-[#FCE8F1]',
            }[source] || 'text-gray-700 bg-gray-100';
        },
        channelIcon: function (source) {
            return {
                [sourceEnum.FACEBOOK]: 'fa-brands fa-facebook',
                [sourceEnum.MESSENGER]: 'fa-brands fa-facebook-messenger',
                [sourceEnum.WHATSAPP]: 'fa-brands fa-whatsapp',
                [sourceEnum.INSTAGRAM]: 'fa-brands fa-instagram',
                [sourceEnum.PHONE]: 'fa-solid fa-phone',
            }[source] || 'fa-solid fa-ellipsis';
        },
        textShortener: function (text, number = 30) {
            return appService.textShortener(text, number);
        },
        search: function () {
            this.list();
        },
        handleDate: function (e) {
            if (e) {
                this.props.search.from_date = e[0];
                this.props.search.to_date = e[1];
            } else {
                this.props.search.from_date = null;
                this.props.search.to_date = null;
            }
        },
        clear: function () {
            this.props.search.paginate = 1;
            this.props.search.page = 1;
            this.props.search.order_by = "desc";
            this.props.search.order_serial_no = "";
            this.props.search.status = null;
            this.props.search.source = null;
            this.props.search.excepts = orderTypeEnum.POS;
            const month = monthService.monthOf();
            this.props.search.from_date = month.from_date;
            this.props.search.to_date = month.to_date;
            this.props.search.user_id = null;
            this.modelValue = monthService.dates(month);
            this.list();
        },
        list: function (page = 1) {
            this.loading.isActive = true;
            this.props.search.page = page;
            // An order ID is looked up in every month, not just the one on screen.
            this.searchingById = !!this.props.search.order_serial_no;
            const search = this.searchingById ? { ...this.props.search, from_date: "", to_date: "" } : this.props.search;
            this.$store.dispatch('onlineOrder/lists', search).then(res => {
                this.loading.isActive = false;
            }).catch((err) => {
                this.loading.isActive = false;
            });
        },
        xls: function () {
            this.loading.isActive = true;
            this.$store.dispatch("onlineOrder/export", this.props.search).then((res) => {
                this.loading.isActive = false;
                const blob = new Blob([res.data], {
                    type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
                });
                const link = document.createElement("a");
                link.href = URL.createObjectURL(blob);
                link.download = this.$t("menu.online_orders") + ".xlsx";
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
.dp__main:has(.box) .dp__input {
    border-color: inherit;
}

@media print {
    .hidden-print {
        display: none !important;
    }

}
</style>
