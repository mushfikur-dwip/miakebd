<template>
    <LoadingComponent :props="loading" />
    <div class="col-12">
        <div class="db-card p-4">
            <div class="flex flex-wrap gap-y-5 items-end justify-between">
                <div>
                    <div class="flex flex-wrap items-start gap-y-2 gap-x-6 mb-5">
                        <p class="text-2xl font-medium">{{ $t('label.order_id') }}:
                            <span class="text-heading">
                                #{{ order.order_serial_no }}
                            </span>
                        </p>
                        <div class="flex items-center gap-2 mt-1.5">
                            <span
                                :class="'text-sm capitalize h-5 leading-5 px-2 rounded-3xl text-[#FB4E4E] bg-[#FFDADA]' + statusClass(order.payment_status)">
                                {{ paymentStatusEnumArray[order.payment_status] }}
                            </span>
                            <span :class="'text-sm capitalize px-2 rounded-3xl ' + orderStatusClass(order.status)">
                                {{ orderStatusEnumArray[order.status] }}
                            </span>
                            <!-- Sold beyond stock: this many units went past what the shop held. -->
                            <span v-if="order.beyond_stock > 0"
                                class="text-xs h-5 leading-5 px-2 rounded-3xl whitespace-nowrap font-medium text-red-700 bg-red-50">
                                {{ $t('message.order_sold_beyond_stock', { n: order.beyond_stock }) }}
                            </span>
                        </div>
                    </div>
                    <ul class="flex flex-col gap-2">
                        <li class="flex items-center gap-2">
                            <i class="lab lab-line-calendar lab-font-size-16"></i>
                            <span class="text-xs">{{ order.order_datetime }}</span>
                        </li>
                        <li class="text-xs">
                            {{ $t('label.payment_type') }}:
                            <span class="text-heading">
                                {{ order.payment_method_name }}
                            </span>
                        </li>
                        <li class="text-xs">
                            {{ $t('label.order_type') }}:
                            <span class="text-heading">
                                {{ orderTypeEnumArray[order.order_type] }}
                            </span>
                        </li>
                        <!-- Typed in by staff from a chat or a call (Add Order). -->
                        <li class="text-xs" v-if="order.is_manual">
                            {{ $t('manual_order.channel') }}:
                            <span class="text-heading font-medium">{{ order.channel_name }}</span>
                        </li>
                        <!-- The branch the parcel comes from: chosen by staff, or the
                             branch a website order's stock came off. Admin only. -->
                        <li class="text-xs" v-if="order.packed_at_name">
                            {{ $t('manual_order.packed_at') }}:
                            <span class="text-heading">{{ order.packed_at_name }}</span>
                        </li>
                        <li class="text-xs" v-if="order.is_manual && order.created_by_name">
                            {{ $t('manual_order.entered_by') }}:
                            <span class="text-heading">{{ order.created_by_name }}</span>
                        </li>
                    </ul>
                </div>

                <!-- Customer risk: the phone number's Steadfast record, beside
                     Accept / Reject and Cancel. -->
                <div class="w-full flex flex-wrap items-start gap-2" v-if="courier && orderIsOpen" data-test="order-risk">
                    <span class="text-xs font-medium text-heading pt-1">{{ $t('courier.col_risk') }}:</span>
                    <SteadfastFraudBadgeComponent :courier="courier" :loading="fraudLoading" :error="fraudError"
                        @check="checkFraud($event)" />
                </div>

                <div class="flex flex-wrap gap-3" v-if="order.status === enums.orderStatusEnum.PENDING">
                    <OnlineOrderReasonComponent />
                    <button type="button" @click="changeStatus(enums.orderStatusEnum.CONFIRMED)"
                        class="flex items-center justify-center text-white gap-2 px-4 h-[38px] rounded shadow-db-card bg-[#2AC769]">
                        <i class="lab lab-fill-save"></i>
                        <span class="text-sm capitalize text-white">{{ $t('button.accept') }}</span>
                    </button>
                </div>

                <div class="flex flex-wrap gap-3"
                    v-else-if="order.status !== enums.orderStatusEnum.REJECTED && order.status !== enums.orderStatusEnum.CANCELED">
                    <div class="relative">
                        <select v-model="payment_status" @change="changePaymentStatus($event)"
                            class="text-sm capitalize appearance-none pl-4 pr-10 h-[38px] rounded border border-primary bg-white text-primary">
                            <option v-for="paymentStatus in paymentStatusObject" :value="paymentStatus.value">
                                {{ paymentStatus.name }}
                            </option>
                        </select>
                        <i
                            class="lab lab-line-chevron-down lab-font-size-16 absolute top-1/2 right-3.5 -translate-y-1/2 text-primary"></i>
                    </div>

                    <div class="relative" v-if="order.order_type === enums.orderTypeEnum.DELIVERY">
                        <select v-model="order_status" @change="orderStatus($event)"
                            class="text-sm capitalize appearance-none pl-4 pr-10 h-[38px] rounded border border-primary bg-white text-primary">
                            <option v-for="orderStatus in orderStatusObject" :value="orderStatus.value">
                                {{ orderStatus.name }}
                            </option>
                        </select>
                        <i
                            class="lab lab-line-chevron-down lab-font-size-16 absolute top-1/2 right-3.5 -translate-y-1/2 text-primary"></i>
                    </div>

                    <div class="relative" v-if="order.order_type === enums.orderTypeEnum.PICK_UP">
                        <select v-model="order_status" @change="orderStatus($event)"
                            class="text-sm capitalize appearance-none pl-4 pr-10 h-[38px] rounded border border-primary bg-white text-primary">
                            <option v-for="orderStatus in orderStatusPickupObject" :value="orderStatus.value">
                                {{ orderStatus.name }}
                            </option>
                        </select>
                        <i
                            class="lab lab-line-chevron-down lab-font-size-16 absolute top-1/2 right-3.5 -translate-y-1/2 text-primary"></i>
                    </div>

                    <OnlineOrderReceiptComponent :order="order" :orderProducts="orderProducts" :orderUser="orderUser"
                        :orderAddress="orderAddress" />

                    <!-- Accepted, not yet delivered: it can still be cancelled. -->
                    <button type="button" data-test="cancel" @click="openCancel"
                        v-if="order.status === enums.orderStatusEnum.CONFIRMED || order.status === enums.orderStatusEnum.ON_THE_WAY"
                        class="flex items-center justify-center gap-2 px-4 h-[38px] rounded border border-red-300 text-red-600 bg-white hover:bg-red-50">
                        <i class="fa-solid fa-ban" aria-hidden="true"></i>
                        <span class="text-sm">{{ $t('online_order_actions.cancel_order') }}</span>
                    </button>
                </div>
                <OnlineOrderStatusModalComponent ref="statusModal" modal-id="showStatusModal" @done="statusDone" />
            </div>
        </div>
    </div>

    <div class="col-12 sm:col-6">
        <div class="row">
            <div class="col-12">
                <div class="db-card">
                    <div class="db-card-header">
                        <h3 class="db-card-title">{{ $t('label.order_details') }}</h3>
                    </div>
                    <div class="db-card-body">
                        <div class="pl-3">
                            <div class="mb-3 pb-3 border-b last:mb-0 last:pb-0 last:border-b-0 border-gray-2"
                                v-if="orderProducts.length > 0" v-for="product in orderProducts" :key="product">
                                <div class="flex items-center gap-3 relative">
                                    <h3
                                        class="absolute top-5 ltr:-left-3 rtl:-right-3 text-sm w-[26px] h-[26px] leading-[26px] text-center rounded-full text-white bg-heading">
                                        {{ product.quantity }}</h3>
                                    <img class="w-16 h-16 rounded-lg flex-shrink-0" :src="product.product_image"
                                        alt="thumbnail">
                                    <div class="flex-auto overflow-hidden">
                                        <h4 :class="!product.variation_names ? 'mb-4' : ''"
                                            class="text-sm capitalize whitespace-nowrap overflow-hidden text-ellipsis">
                                            {{ product.product_name }}</h4>
                                        <p class="text-sm overflow-hidden">{{ product.variation_names }}</p>
                                        <!-- Sold beyond stock: how many of this line went past the shelf. -->
                                        <p v-if="product.beyond_stock > 0" class="text-xs font-medium text-red-600 mb-1">
                                            {{ $t('message.order_sold_beyond_stock', { n: product.beyond_stock }) }}
                                        </p>
                                        <div class="flex flex-wrap items-center justify-between gap-4">
                                            <div class="flex items-center gap-8">
                                                <span class="text-sm font-semibold">{{
                                                    product.subtotal_currency_price
                                                }}</span>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-12" v-if="(order.status === enums.orderStatusEnum.REJECTED || order.status === enums.orderStatusEnum.CANCELED) && order.reason">
                <div class="db-card">
                    <div class="db-card-header">
                        <h3 class="db-card-title">{{ $t('label.reason') }}</h3>
                    </div>
                    <div class="db-card-body">
                        <p>{{ order.reason }}</p>
                    </div>
                </div>
            </div>
            <!-- The parcel at Steadfast Courier: booked when the order was
                 accepted, or the reason it was not, with a way to send it. -->
            <div class="col-12" v-if="order.steadfast" id="steadfast-card">
                <div class="db-card">
                    <div class="db-card-header">
                        <h3 class="db-card-title">{{ $t('steadfast.card_title') }}</h3>
                    </div>
                    <div class="db-card-body">
                        <p class="text-sm font-medium mb-3" :class="steadfastBooked ? 'text-green-700' : (order.steadfast.status === 'failed' ? 'text-red-600' : 'text-heading')">
                            {{ $t('steadfast.' + steadfastState) }}
                        </p>
                        <ul class="flex flex-col gap-2 text-xs" v-if="order.steadfast.status === 'booked' || order.steadfast.status === 'exists'">
                            <!-- Where the parcel is now, as Steadfast last said. -->
                            <li class="flex items-center gap-2" v-if="order.steadfast.delivery_status || order.steadfast.can_refresh">
                                {{ $t('steadfast.parcel_status') }}:
                                <SteadfastParcelCellComponent :parcel="{ ...order.steadfast, consignment_id: '', can_send: false, cancel_notice: false }"
                                    :refreshing="parcelRefreshing" @refresh="refreshParcel" />
                            </li>
                            <li v-if="order.steadfast.consignment_id">
                                {{ $t('steadfast.consignment') }}:
                                <span class="text-heading font-medium" dir="ltr">{{ order.steadfast.consignment_id }}</span>
                            </li>
                            <li v-if="order.steadfast.tracking_code">
                                {{ $t('steadfast.tracking') }}:
                                <span class="text-heading font-medium" dir="ltr">{{ order.steadfast.tracking_code }}</span>
                                <a v-if="order.steadfast.tracking_url" :href="order.steadfast.tracking_url" target="_blank"
                                    rel="noopener noreferrer" class="text-primary underline ltr:ml-2 rtl:mr-2">
                                    {{ $t('steadfast.track') }}
                                </a>
                            </li>
                            <li v-if="order.steadfast.cod_amount !== null">
                                {{ $t('steadfast.collect') }}:
                                <span class="text-heading font-medium">{{ order.steadfast.cod_amount }} Tk</span>
                            </li>
                            <li v-if="order.steadfast.sent_at">
                                {{ $t('steadfast.sent_at') }}:
                                <span class="text-heading">{{ order.steadfast.sent_at }}</span>
                            </li>
                        </ul>
                        <p class="text-sm break-words" v-if="order.steadfast.error">{{ order.steadfast.error }}</p>
                        <p class="text-sm font-medium text-red-600 mt-3" v-if="order.steadfast.cancel_notice">
                            {{ $t('steadfast.cancel_notice') }}
                        </p>
                        <button type="button" v-if="order.steadfast.can_send" @click="sendToSteadfast"
                            class="db-btn text-white bg-primary mt-4">
                            <span>
                                {{ order.steadfast.status === 'none' ? $t('steadfast.send') : $t('steadfast.send_again') }}
                            </span>
                        </button>
                    </div>
                </div>
            </div>
            <div class="col-12" v-if="order.is_manual && order.staff_note">
                <div class="db-card">
                    <div class="db-card-header">
                        <h3 class="db-card-title">{{ $t('manual_order.staff_note') }}</h3>
                    </div>
                    <div class="db-card-body">
                        <p class="text-sm whitespace-pre-line break-words">{{ order.staff_note }}</p>
                    </div>
                </div>
            </div>
        </div>

    </div>

    <div class="col-12 sm:col-6">
        <div class="row">
            <div class="col-12">
                <div class="db-card p-1">
                    <ul class="flex flex-col gap-2 p-3 border-b border-dashed border-[#EFF0F6]">
                        <li class="flex items-center justify-between text-heading">
                            <span class="text-sm leading-6 capitalize">{{ $t('label.subtotal') }}</span>
                            <span class="text-sm leading-6 capitalize">{{ order.subtotal_currency_price }}</span>
                        </li>
                        <li class="flex items-center justify-between text-heading">
                            <span class="text-sm leading-6 capitalize">{{ $t('label.tax_fee') }}</span>
                            <span class="text-sm leading-6 capitalize">{{ order.tax_currency_price }}</span>
                        </li>
                        <li class="flex items-center justify-between text-heading">
                            <span class="text-sm leading-6 capitalize">{{ $t('label.discount') }}</span>
                            <span class="text-sm leading-6 capitalize">{{ order.discount_currency_price }}</span>
                        </li>
                        <li class="flex items-center justify-between text-heading" v-if="order.wallet_discount > 0">
                            <span class="text-sm leading-6 capitalize flex items-center gap-1">
                                <i class="lab-fill-wallet text-shopperz-blue"></i>
                                {{ $t('label.wallet_discount') }}
                            </span>
                            <span class="text-sm leading-6 capitalize font-semibold text-shopperz-blue">
                                -{{ order.wallet_discount_currency_price }}
                            </span>
                        </li>
                        <li class="flex items-center justify-between text-heading">
                            <span class="text-sm leading-6 capitalize">{{ $t('label.shipping_charge') }}</span>
                            <span class="text-sm leading-6 capitalize font-semibold text-[#1AB759]">
                                {{ order.shipping_charge_currency_price }}
                            </span>
                        </li>
                    </ul>
                    <div class="flex items-center justify-between p-3">
                        <h4 class="text-sm leading-6 font-bold capitalize">{{ $t('label.total') }}</h4>
                        <h5 class="text-sm leading-6 font-bold capitalize">
                            {{ order.total_currency_price }}
                        </h5>
                    </div>
                </div>
            </div>
            <div class="col-12" v-if="order.order_type === enums.orderTypeEnum.DELIVERY && orderAddress.length > 0"
                v-for="address in orderAddress">
                <div class="db-card">
                    <div class="db-card-header">
                        <h3 class="db-card-title" v-if="address.address_type === enums.addressTypeEnum.SHIPPING">
                            {{ $t('label.shipping_address') }}
                        </h3>
                        <h3 class="db-card-title" v-if="address.address_type === enums.addressTypeEnum.BILLING">
                            {{ $t('label.billing_address') }}
                        </h3>
                    </div>
                    <div class="db-card-body">
                        <div class="flex items-center gap-3 mb-4">
                            <img class="w-8 rounded-full" alt="avatar" :src="orderUser.image">
                            <h4 class="font-semibold text-sm capitalize text-[#374151]">
                                {{ textShortener(address.full_name, 20) }}
                            </h4>
                        </div>
                        <ul class="flex flex-col gap-3 py-4 border-t border-[#EFF0F6]">
                            <li v-if="address.email" class="flex items-center gap-2.5">
                                <i class="lab lab-line-mail lab-font-size-14"></i>
                                <span class="text-xs">{{ address.email }}</span>
                            </li>
                            <li class="flex items-center gap-2.5" v-if="address.phone">
                                <i class="lab lab-line-call-calling lab-font-size-14"></i>
                                <span class="text-xs" dir="ltr">{{ address.country_code + '' + address.phone }}</span>
                            </li>

                            <li class="flex items-center gap-2.5">
                                <i class="lab lab-line-location lab-font-size-14"></i>
                                <span class="text-xs">
                                    <span v-if="address.address">{{ address.address }},</span>
                                    <span v-if="address.city">{{ address.city }},</span>
                                    <span v-if="address.state">{{ address.state }},</span>
                                    <span v-if="address.country">{{ address.country }},</span>
                                    <span v-if="address.zip_code">{{ address.zip_code }}</span>
                                </span>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>

            <div class="col-12" v-else-if="order.order_type === enums.orderTypeEnum.PICK_UP">
                <div class="db-card">
                    <div class="db-card-header">
                        <h3 class="db-card-title">
                            {{ $t('label.pick_up_address') }}
                        </h3>
                    </div>

                    <div class="db-card-body">
                        <div class="flex items-center gap-3 mb-4">
                            <img class="w-8 rounded-full" alt="avatar" :src="orderUser.image">
                            <h4 class="font-semibold text-sm capitalize text-[#374151]">
                                {{ textShortener(orderUser.name, 20) }}
                            </h4>
                        </div>
                        <ul class="flex flex-col gap-3 py-4 border-t border-[#EFF0F6]">
                            <li v-if="orderUser.email" class="flex items-center gap-2.5">
                                <i class="lab lab-line-mail lab-font-size-14"></i>
                                <span class="text-xs">{{ orderUser.email }}</span>
                            </li>
                            <li v-if="orderUser.phone" class="flex items-center gap-2.5">
                                <i class="lab lab-line-call-calling lab-font-size-14"></i>
                                <span class="text-xs" dir="ltr">{{ orderUser.country_code + '' + orderUser.phone
                                    }}</span>
                            </li>
                            <li class="flex items-center gap-2.5">
                                <i class="lab lab-line-location lab-font-size-14"></i>
                                <span class="text-xs">
                                    <span v-if="outletAddress.address">{{ outletAddress.address }},</span>
                                    <span v-if="outletAddress.city">{{ outletAddress.city }},</span>
                                    <span v-if="outletAddress.state">{{ outletAddress.state }},</span>
                                    <span v-if="outletAddress.country">{{ outletAddress.country }},</span>
                                    <span v-if="outletAddress.zip_code">{{ outletAddress.zip_code }}</span>
                                </span>
                            </li>
                        </ul>
                    </div>
                </div>

            </div>
        </div>
    </div>
</template>

<script>
import LoadingComponent from "../components/LoadingComponent";
import appService from "../../../services/appService";
import paymentStatusEnum from "../../../enums/modules/paymentStatusEnum";
import addressTypeEnum from "../../../enums/modules/addressTypeEnum";
import orderStatusEnum from "../../../enums/modules/orderStatusEnum";
import orderTypeEnum from "../../../enums/modules/orderTypeEnum";
import alertService from "../../../services/alertService";
import OnlineOrderReasonComponent from "./OnlineOrderReasonComponent";
import OnlineOrderReceiptComponent from "./OnlineOrderReceiptComponent";
import OnlineOrderStatusModalComponent from "./OnlineOrderStatusModalComponent";
import SteadfastFraudBadgeComponent from "./SteadfastFraudBadgeComponent";
import SteadfastParcelCellComponent from "./SteadfastParcelCellComponent";

export default {
    name: "OnlineOrderShowComponent",
    components: {
        OnlineOrderReceiptComponent,
        LoadingComponent,
        OnlineOrderReasonComponent,
        OnlineOrderStatusModalComponent,
        SteadfastFraudBadgeComponent,
        SteadfastParcelCellComponent
    },
    data() {
        return {
            loading: {
                isActive: false
            },
            payment_status: null,
            delivery_boy: null,
            order_status: null,
            // The customer's Steadfast record (fraud check): the list row's
            // courier block, or null while Steadfast is off.
            courier: null,
            fraudLoading: false,
            fraudError: "",
            parcelRefreshing: false,
            enums: {
                paymentStatusEnum: paymentStatusEnum,
                addressTypeEnum: addressTypeEnum,
                orderStatusEnum: orderStatusEnum,
                orderTypeEnum: orderTypeEnum,
            }
        }
    },
    computed: {
        order: function () {
            return this.$store.getters['onlineOrder/show'];
        },
        orderProducts: function () {
            return this.$store.getters['onlineOrder/orderProducts'];
        },
        orderUser: function () {
            return this.$store.getters['onlineOrder/orderUser'];
        },
        orderAddress: function () {
            return this.$store.getters['onlineOrder/orderAddress'];
        },
        outletAddress: function () {
            return this.$store.getters['onlineOrder/outletAddress'];
        },

        paymentStatusEnumArray: function() {
            return {
                    [paymentStatusEnum.PAID]: this.$t("label.paid"),
                    [paymentStatusEnum.UNPAID]: this.$t("label.unpaid")
            }
        },
        paymentStatusObject: function() {
            return [
                    {
                        name: this.$t("label.paid"),
                        value: paymentStatusEnum.PAID
                    },
                    {
                        name: this.$t("label.unpaid"),
                        value: paymentStatusEnum.UNPAID,
                    },
            ]
        },
        orderStatusEnumArray: function() {
            return  {
                    [orderStatusEnum.PENDING]: this.$t("label.pending"),
                    [orderStatusEnum.CONFIRMED]: this.$t("label.confirmed"),
                    [orderStatusEnum.ON_THE_WAY]: this.$t("label.on_the_way"),
                    [orderStatusEnum.DELIVERED]: this.$t("label.delivered"),
                    [orderStatusEnum.CANCELED]: this.$t("label.canceled"),
                    [orderStatusEnum.REJECTED]: this.$t("label.rejected"),
                }
        },
        orderStatusObject: function(){
          return   [
                    {
                        name: this.$t("label.confirmed"),
                        value: orderStatusEnum.CONFIRMED,
                    },
                    {
                        name: this.$t("label.on_the_way"),
                        value: orderStatusEnum.ON_THE_WAY,
                    },
                    {
                        name: this.$t("label.delivered"),
                        value: orderStatusEnum.DELIVERED,
                    },
                ]
        },
        orderStatusPickupObject: function(){
            return [
                    {
                        name: this.$t("label.confirmed"),
                        value: orderStatusEnum.CONFIRMED,
                    },
                    {
                        name: this.$t("label.delivered"),
                        value: orderStatusEnum.DELIVERED,
                    },
                ]
        },
        // Pending, Confirmed or On the way: still to be decided or delivered.
        orderIsOpen: function () {
            return [orderStatusEnum.PENDING, orderStatusEnum.CONFIRMED, orderStatusEnum.ON_THE_WAY].includes(this.order.status);
        },
        steadfastBooked: function () {
            return ['booked', 'exists'].includes(this.order.steadfast?.status);
        },
        // Which line the Steadfast card opens with.
        steadfastState: function () {
            const status = this.order.steadfast?.status;
            return status === 'none' ? 'not_sent' : status;
        },
        orderTypeEnumArray: function () {
            return {
                    [orderTypeEnum.DELIVERY]: this.$t("label.delivery"),
                    [orderTypeEnum.PICK_UP]: this.$t("label.pick_up")
                }
        }
    },
    mounted() {
        this.loading.isActive = true;
        this.$store.dispatch('onlineOrder/show', this.$route.params.id).then(res => {
            this.payment_status = res.data.data.payment_status;
            this.order_status = res.data.data.status;
            this.loading.isActive = false;
            // An order still open: read the customer's Steadfast record (the
            // stored one when it is from today).
            if (res.data.data.steadfast && this.orderIsOpen) {
                this.checkFraud(false);
            }
            // A parcel that can still move and was not read for 3 minutes:
            // read it now, so the page opens on where it really is.
            const parcel = res.data.data.steadfast;
            const checked = Date.parse(parcel?.status_checked_iso || '');
            if (parcel?.can_refresh && (Number.isNaN(checked) || Date.now() - checked > 180000)) {
                this.refreshParcel();
            }
        }).catch((error) => {
            this.loading.isActive = false;
        });
    },
    methods: {
        statusClass: function (status) {
            return appService.statusClass(status);
        },
        orderStatusClass: function (status) {
            return appService.orderStatusClass(status);
        },
        textShortener: function (text, number = 30) {
            return appService.textShortener(text, number);
        },
        changeStatus: function (status) {
            appService.acceptOnlineOrder(
                this.$t('online_order_actions.accept_text', { id: this.order.order_serial_no }),
                this.$t('online_order_actions.accept_title'),
                this.$t('online_order_actions.accept_yes'),
                this.$t('button.close')
            ).then((res) => {
                try {
                    this.loading.isActive = true;
                    this.$store.dispatch("onlineOrder/changeStatus", {
                        id: this.$route.params.id,
                        status: status,
                        // Refused if another screen changed the order meanwhile.
                        expected_status: this.order.status,
                    }).then((res) => {
                        this.order_status = res.data.data.status;
                        this.loading.isActive = false;
                        alertService.successFlip(
                            1,
                            this.$t("label.status")
                        );
                    }).catch((err) => {
                        this.loading.isActive = false;
                        alertService.error(err.response.data.message);
                    });
                } catch (err) {
                    this.loading.isActive = false;
                    alertService.error(err.response.data.message);
                }
            }).catch((err) => {
                this.loading.isActive = false;
            });
        },
        openCancel: function () {
            this.$refs.statusModal.show(this.order, orderStatusEnum.CANCELED, this.order.steadfast);
        },
        statusDone: function () {
            alertService.success(this.$t('online_order_actions.cancelled'));
            this.order_status = this.order.status;
        },
        checkFraud: function (fresh = false) {
            this.fraudLoading = true;
            this.fraudError = "";
            return this.$store.dispatch("onlineOrder/fraudCheck", { id: this.order.id, fresh: !!fresh }).then((res) => {
                this.fraudLoading = false;
                this.courier = res.data.data;
            }).catch((err) => {
                this.fraudLoading = false;
                // The reason, with a retry link.
                if (this.courier === null) {
                    this.courier = { parcel: null, fraud: null, can_check: true };
                }
                this.fraudError = err?.response?.data?.message ?? this.$t('steadfast.fraud_failed');
            });
        },
        refreshParcel: function () {
            this.parcelRefreshing = true;
            const before = this.order.status;
            return this.$store.dispatch("onlineOrder/steadfastStatus", this.order.id).then((res) => {
                this.parcelRefreshing = false;
                const status = res.data.order_status || this.order.status;
                if (res.data.data && res.data.data.parcel) {
                    this.$store.commit("onlineOrder/show", { ...this.order, steadfast: res.data.data.parcel, status: status });
                }
                // Delivered at Steadfast: the order is Delivered now.
                if (status === orderStatusEnum.DELIVERED && before !== orderStatusEnum.DELIVERED) {
                    this.order_status = status;
                    alertService.success(this.$t('online_order_actions.delivered_by_steadfast'));
                }
            }).catch((err) => {
                this.parcelRefreshing = false;
                alertService.error(err?.response?.data?.message ?? this.$t('steadfast.failed'));
            });
        },
        sendToSteadfast: function () {
            this.loading.isActive = true;
            this.$store.dispatch("onlineOrder/steadfast", this.$route.params.id).then((res) => {
                this.loading.isActive = false;
                // Booked, or Steadfast's reason: either way the card now says so.
                if (res.data.data.steadfast?.status === 'booked') {
                    alertService.success(this.$t('steadfast.booked'));
                } else {
                    alertService.error(res.data.data.steadfast?.error || this.$t('steadfast.failed'));
                }
            }).catch((err) => {
                this.loading.isActive = false;
                alertService.error(err.response?.data?.message ?? err);
            });
        },
        changePaymentStatus: function (e) {
            try {
                this.loading.isActive = true;
                this.$store.dispatch("onlineOrder/changePaymentStatus", {
                    id: this.$route.params.id,
                    payment_status: e.target.value,
                }).then((res) => {
                    this.loading.isActive = false;
                    alertService.successFlip(
                        1,
                        this.$t("label.status")
                    );
                }).catch((err) => {
                    this.loading.isActive = false;
                    alertService.error(err.response.data.message);
                });
            } catch (err) {
                this.loading.isActive = false;
                alertService.error(err.response.data.message);
            }
        },
        orderStatus: function (e) {
            try {
                this.loading.isActive = true;
                this.$store.dispatch("onlineOrder/changeStatus", {
                    id: this.$route.params.id,
                    status: e.target.value,
                }).then((res) => {
                    this.loading.isActive = false;
                    alertService.successFlip(
                        1,
                        this.$t("label.status")
                    );
                }).catch((err) => {
                    this.loading.isActive = false;
                    alertService.error(err.response.data.message);
                });
            } catch (err) {
                this.loading.isActive = false;
                alertService.error(err.response.data.message);
            }
        },
    }

}
</script>