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

            <!-- What the two Steadfast columns mean, for someone new. -->
            <div v-if="steadfastOn" data-test="courier-help"
                class="hidden-print mx-4 mb-3 flex items-start gap-2 rounded-lg px-3 py-2 text-xs leading-5 text-blue-900 bg-blue-50">
                <i class="fa-solid fa-circle-info mt-1" aria-hidden="true"></i>
                <span>
                    <b>{{ $t('courier.col_risk') }}:</b> {{ $t('courier.help_risk') }}
                    <br>
                    <b>{{ $t('courier.col_delivery') }}:</b> {{ $t('courier.help_delivery') }}
                </span>
            </div>

            <div class="db-table-responsive">
                <table class="db-table stripe" id="print">
                    <thead class="db-table-head">
                        <tr class="db-table-head-tr">
                            <th class="db-table-head-th">{{ $t('label.order_id') }}</th>
                            <th class="db-table-head-th">{{ $t('label.order_type') }}</th>
                            <th class="db-table-head-th">{{ $t('label.customer') }}</th>
                            <th class="db-table-head-th hidden-print" v-if="steadfastOn">{{ $t('courier.col_risk') }}</th>
                            <th class="db-table-head-th">{{ $t('label.amount') }}</th>
                            <th class="db-table-head-th">{{ $t('label.date') }}</th>
                            <th class="db-table-head-th">{{ $t('label.status') }}</th>
                            <th class="db-table-head-th" v-if="steadfastOn">{{ $t('courier.col_delivery') }}</th>
                            <th class="db-table-head-th hidden-print" v-if="permissionChecker('online-orders')">
                                {{ $t('label.action') }}
                            </th>
                        </tr>
                    </thead>
                    <tbody class="db-table-body" v-if="orders.length > 0">
                        <tr class="db-table-body-tr" v-for="order in orders" :key="order.id">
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
                            <!-- Customer risk: the phone number's Steadfast record. -->
                            <td class="db-table-body-td hidden-print" v-if="steadfastOn">
                                <SteadfastFraudBadgeComponent :courier="order.courier" :now="now"
                                    :loading="!!fraudLoading[order.id]" :error="fraudErrors[order.id] || ''"
                                    @check="checkFraud(order, $event)" />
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
                            <!-- Steadfast delivery: where the parcel is now. -->
                            <td class="db-table-body-td" v-if="steadfastOn">
                                <SteadfastParcelCellComponent :parcel="order.courier ? order.courier.parcel : null"
                                    :order-status="order.status" :now="now"
                                    :refreshing="parcelBusy[order.id] === 'refresh'" :sending="parcelBusy[order.id] === 'send'"
                                    @refresh="refreshParcel(order)" @send="sendParcel(order)" />
                            </td>
                            <td class="db-table-body-td hidden-print" v-if="permissionChecker('online-orders')">
                                <div class="flex justify-start items-center gap-1.5">
                                    <SmIconViewComponent :link="'admin.order.show'" :id="order.id"
                                        v-if="permissionChecker('online-orders')" />
                                    <!-- Pending: accept (books the parcel with Steadfast) or reject. -->
                                    <template v-if="order.status === enums.orderStatusEnum.PENDING">
                                        <button type="button" @click="accept(order)" data-test="accept"
                                            class="inline-flex items-center gap-1 h-7 px-2.5 rounded text-xs font-medium text-white bg-[#2AC769] hover:bg-[#22b05c]">
                                            <i class="fa-solid fa-check" aria-hidden="true"></i>
                                            {{ $t('button.accept') }}
                                        </button>
                                        <button type="button" @click="openStatus(order, enums.orderStatusEnum.REJECTED)" data-test="reject"
                                            class="inline-flex items-center gap-1 h-7 px-2.5 rounded text-xs font-medium text-white bg-[#FB4E4E] hover:bg-[#e94545]">
                                            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                                            {{ $t('button.reject') }}
                                        </button>
                                    </template>
                                    <!-- Accepted, not yet delivered: it can still be cancelled. -->
                                    <button type="button" v-else-if="canCancel(order)" data-test="cancel"
                                        @click="openStatus(order, enums.orderStatusEnum.CANCELED)"
                                        class="inline-flex items-center gap-1 h-7 px-2.5 rounded text-xs font-medium border border-red-300 text-red-600 bg-white hover:bg-red-50">
                                        <i class="fa-solid fa-ban" aria-hidden="true"></i>
                                        {{ $t('online_order_actions.cancel') }}
                                    </button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                    <tbody class="db-table-body" v-else>
                        <tr class="db-table-body-tr">
                            <td class="db-table-body-td text-center" colspan="9">
                                <div class="p-4">
                                    <div class="max-w-[300px] mx-auto mt-2">
                                        <img class="w-full h-full" :src="ENV.API_URL+'/images/default/not-found/not_found.png'" alt="Not Found">
                                    </div>
                                    <span class="block mt-3 text-lg">{{ $t('message.no_data_found') }}</span>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <OnlineOrderStatusModalComponent ref="statusModal" modal-id="listStatusModal" @done="statusDone" />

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
import { movingRowIds } from "../../../services/steadfastCourier";
import SteadfastFraudBadgeComponent from "./SteadfastFraudBadgeComponent";
import SteadfastParcelCellComponent from "./SteadfastParcelCellComponent";
import OnlineOrderStatusModalComponent from "./OnlineOrderStatusModalComponent";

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
        Datepicker,
        SteadfastFraudBadgeComponent,
        SteadfastParcelCellComponent,
        OnlineOrderStatusModalComponent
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
            ENV: ENV,
            // The page on screen, so an action reloads the same page.
            currentPage: 1,
            // Steadfast per row (order id =>): a courier check under way, its
            // failure, a parcel being refreshed or sent ('refresh' / 'send').
            fraudLoading: {},
            fraudErrors: {},
            parcelBusy: {},
            // Orders already checked by themselves on this visit.
            autoChecked: {},
            // Ticks every minute: "updated 5 min ago" stays true, and every
            // third tick the rows' parcel statuses are read again.
            now: Date.now(),
            ticks: 0,
            timer: null,
            syncing: false,
        }
    },
    beforeUnmount() {
        clearInterval(this.timer);
        document.removeEventListener('visibilitychange', this.onVisible);
    },
    mounted() {
        // While the list stays open it keeps itself up to date: the parcel
        // statuses every 3 minutes, and at once when the tab is looked at
        // again (Steadfast's webhook, when set up, is quicker still).
        this.timer = setInterval(() => {
            this.now = Date.now();
            this.ticks++;
            if (this.ticks % 3 === 0 && document.visibilityState === 'visible') {
                this.syncCourier();
            }
        }, 60000);
        document.addEventListener('visibilitychange', this.onVisible);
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
        },
        // Steadfast is on (or was used): the two Steadfast columns show.
        steadfastOn: function () {
            return this.orders.some(order => order.courier);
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
            this.currentPage = page;
            return this.$store.dispatch('onlineOrder/lists', search).then(res => {
                this.loading.isActive = false;
                this.now = Date.now();
                this.syncCourier().then(() => this.autoCheck());
            }).catch((err) => {
                this.loading.isActive = false;
            });
        },
        canCancel: function (order) {
            return [this.enums.orderStatusEnum.CONFIRMED, this.enums.orderStatusEnum.ON_THE_WAY].includes(order.status);
        },
        // Accept from the list: confirmed at once and, for a delivery order,
        // booked with Steadfast - the same as the order page's Accept.
        accept: function (order) {
            return appService.acceptOnlineOrder(
                this.$t('online_order_actions.accept_text', { id: order.order_serial_no }),
                this.$t('online_order_actions.accept_title'),
                this.$t('online_order_actions.accept_yes'),
                this.$t('button.close')
            ).then(() => {
                this.loading.isActive = true;
                return this.$store.dispatch("onlineOrder/changeStatus", {
                    id: order.id,
                    status: this.enums.orderStatusEnum.CONFIRMED,
                    // Refused if another screen changed the order meanwhile.
                    expected_status: order.status,
                }).then((res) => {
                    this.loading.isActive = false;
                    const parcel = res.data.data.steadfast;
                    if (parcel && parcel.status === 'failed') {
                        alertService.error(this.$t('online_order_actions.accepted_not_booked', { reason: parcel.error || this.$t('steadfast.failed') }));
                    } else if (parcel && ['booked', 'exists'].includes(parcel.status)) {
                        alertService.success(this.$t('online_order_actions.accepted_booked'));
                    } else {
                        alertService.success(this.$t('online_order_actions.accepted'));
                    }
                    return this.list(this.currentPage);
                }).catch((err) => {
                    this.loading.isActive = false;
                    alertService.error(err?.response?.data?.message ?? this.$t('online_order_actions.failed'));
                    return this.list(this.currentPage);
                });
            }).catch(() => {
                // Closed without accepting.
            });
        },
        // Reject (pending) or Cancel (accepted): the reason box.
        openStatus: function (order, status) {
            this.$refs.statusModal.show(order, status, order.courier ? order.courier.parcel : null);
        },
        statusDone: function (event) {
            alertService.success(event.status === this.enums.orderStatusEnum.CANCELED
                ? this.$t('online_order_actions.cancelled')
                : this.$t('online_order_actions.rejected'));
            return this.list(this.currentPage);
        },
        // The customer's Steadfast record; fresh asks Steadfast again today.
        checkFraud: function (order, fresh = false) {
            if (this.fraudLoading[order.id]) {
                return Promise.resolve(false);
            }
            this.fraudLoading[order.id] = true;
            this.fraudErrors[order.id] = "";
            return this.$store.dispatch("onlineOrder/fraudCheck", { id: order.id, fresh: !!fresh }).then(() => {
                this.fraudLoading[order.id] = false;
                return true;
            }).catch((err) => {
                this.fraudLoading[order.id] = false;
                this.fraudErrors[order.id] = err?.response?.data?.message ?? this.$t('steadfast.fraud_failed');
                return false;
            });
        },
        // Pending orders wait for a yes or no: their customers' records are
        // read by themselves, one at a time, stopping at the first failure
        // (Steadfast down, or the day's checks used up).
        autoCheck: async function () {
            // Every open order (pending first: those wait for a yes or no),
            // ten at most per visit; Steadfast limits these checks.
            const open = [this.enums.orderStatusEnum.PENDING, this.enums.orderStatusEnum.CONFIRMED, this.enums.orderStatusEnum.ON_THE_WAY];
            const waiting = this.orders.filter(order => open.includes(order.status)
                && order.courier && order.courier.can_check && !order.courier.fraud && !this.autoChecked[order.id])
                .sort((a, b) => (a.status === this.enums.orderStatusEnum.PENDING ? 0 : 1) - (b.status === this.enums.orderStatusEnum.PENDING ? 0 : 1))
                .slice(0, 10);
            for (const order of waiting) {
                this.autoChecked[order.id] = true;
                const ok = await this.checkFraud(order, false);
                if (!ok) {
                    break;
                }
            }
        },
        onVisible: function () {
            if (document.visibilityState === 'visible') {
                this.now = Date.now();
                this.syncCourier();
            }
        },
        // The rows whose parcel can still move, read again from Steadfast
        // (the server asks only about those not read for 3 minutes).
        syncCourier: function () {
            const ids = movingRowIds(this.orders);
            if (this.syncing || ids.length === 0) {
                return Promise.resolve();
            }
            this.syncing = true;
            const before = Object.fromEntries(this.orders.map(order => [order.id, order.status]));
            return this.$store.dispatch("onlineOrder/steadfastStatuses", ids).then((res) => {
                this.syncing = false;
                this.now = Date.now();
                const delivered = (res.data.data || []).filter(row => row.status === this.enums.orderStatusEnum.DELIVERED
                    && before[row.id] !== this.enums.orderStatusEnum.DELIVERED).length;
                if (delivered > 0) {
                    alertService.success(this.$t('courier.delivered_by_steadfast_n', { n: delivered }));
                }
            }).catch(() => {
                // Quietly: the 10-minute check carries on on the server.
                this.syncing = false;
            });
        },
        refreshParcel: function (order) {
            if (this.parcelBusy[order.id]) {
                return Promise.resolve();
            }
            this.parcelBusy[order.id] = 'refresh';
            const before = order.status;
            return this.$store.dispatch("onlineOrder/steadfastStatus", order.id).then((res) => {
                this.parcelBusy[order.id] = null;
                if (res.data.order_status === this.enums.orderStatusEnum.DELIVERED && before !== this.enums.orderStatusEnum.DELIVERED) {
                    alertService.success(this.$t('online_order_actions.delivered_by_steadfast'));
                }
            }).catch((err) => {
                this.parcelBusy[order.id] = null;
                alertService.error(err?.response?.data?.message ?? this.$t('steadfast.failed'));
            });
        },
        // A confirmed order Steadfast refused, or one confirmed while it was off.
        sendParcel: function (order) {
            if (this.parcelBusy[order.id]) {
                return Promise.resolve();
            }
            this.parcelBusy[order.id] = 'send';
            return this.$store.dispatch("onlineOrder/steadfast", order.id).then((res) => {
                this.parcelBusy[order.id] = null;
                const parcel = res.data.data.steadfast;
                if (parcel && order.courier) {
                    this.$store.commit("onlineOrder/listCourier", { id: order.id, courier: { ...order.courier, parcel: parcel } });
                }
                if (parcel && ['booked', 'exists'].includes(parcel.status)) {
                    alertService.success(this.$t('steadfast.booked'));
                } else {
                    alertService.error(parcel?.error || this.$t('steadfast.failed'));
                }
            }).catch((err) => {
                this.parcelBusy[order.id] = null;
                alertService.error(err?.response?.data?.message ?? this.$t('steadfast.failed'));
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
