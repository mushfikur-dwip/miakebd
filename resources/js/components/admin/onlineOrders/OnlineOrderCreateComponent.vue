<template>
    <LoadingComponent :props="loading" />

    <!-- Online Orders -> Add Order (2026-11-10): an order taken on Facebook,
         Messenger, WhatsApp... typed in by staff. The server prices it and
         takes the stock off the packing branch the moment it is placed. -->
    <div class="col-12">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2 class="text-xl font-semibold text-heading">{{ $t('manual_order.title') }}</h2>
                <p class="mt-1 text-sm text-gray-500">{{ $t('manual_order.subtitle') }}</p>
            </div>
            <router-link :to="{ name: 'admin.order.list' }" class="db-btn-outline h-[37px]">
                <i class="lab lab-line-long-arrow-left" aria-hidden="true"></i>
                <span>{{ $t('manual_order.back') }}</span>
            </router-link>
        </div>
    </div>

    <div class="col-12 lg:col-8">
        <!-- Where it came from, who packs it, how it reaches the customer -->
        <div class="db-card mb-6">
            <div class="db-card-header">
                <h3 class="db-card-title">{{ $t('manual_order.order_from') }}</h3>
            </div>
            <div class="db-card-body">
                <div class="flex flex-wrap gap-2" role="radiogroup" :aria-label="$t('manual_order.channel')">
                    <button v-for="channel in channels" :key="channel.value" type="button" role="radio"
                        :aria-checked="form.source === channel.value ? 'true' : 'false'"
                        class="mo-channel" :class="form.source === channel.value ? channel.on : 'mo-channel-off'"
                        @click="setChannel(channel.value)">
                        <i :class="channel.icon" aria-hidden="true"></i>
                        <span>{{ channel.label }}</span>
                    </button>
                </div>
                <small class="db-field-alert" v-if="errors.source">{{ errors.source[0] }}</small>

                <div class="form-row mt-4">
                    <div class="form-col-12 sm:form-col-6">
                        <label class="db-field-title required" for="manual-order-branch">{{ $t('manual_order.packing_branch') }}</label>
                        <div v-if="branchLocked" id="manual-order-branch"
                            class="flex items-center justify-between gap-2 h-10 px-3 rounded-lg border border-[#D9DBE9] bg-[#F7F7FC] text-sm text-heading">
                            <span class="flex items-center gap-2 min-w-0">
                                <i class="lab lab-line-location text-primary" aria-hidden="true"></i>
                                <span class="font-medium truncate">{{ branchName }}</span>
                            </span>
                            <i class="fa-solid fa-lock text-xs text-gray-400" aria-hidden="true"></i>
                        </div>
                        <vue-select v-else id="manual-order-branch" class="db-field-control f-b-custom-select"
                            :modelValue="form.outlet_id" :options="outlets" label-by="name" value-by="id"
                            :closeOnSelect="true" :searchable="true" :clearOnClose="true"
                            :placeholder="$t('label.select_branch')" :search-placeholder="$t('label.search_branch')"
                            @update:modelValue="setBranch($event)" />
                        <small class="db-field-alert" v-if="errors.outlet_id">{{ errors.outlet_id[0] }}</small>
                    </div>
                    <div class="form-col-12 sm:form-col-6">
                        <span class="db-field-title">{{ $t('manual_order.order_type') }}</span>
                        <div class="mo-segment" role="radiogroup" :aria-label="$t('manual_order.order_type')">
                            <button type="button" role="radio" :aria-checked="delivery ? 'true' : 'false'"
                                :class="delivery ? 'mo-segment-on' : ''" @click="setOrderType(orderTypes.DELIVERY)">
                                <i class="fa-solid fa-truck" aria-hidden="true"></i>
                                <span>{{ $t('manual_order.delivery') }}</span>
                            </button>
                            <button type="button" role="radio" :aria-checked="!delivery ? 'true' : 'false'"
                                :class="!delivery ? 'mo-segment-on' : ''" @click="setOrderType(orderTypes.PICK_UP)">
                                <i class="fa-solid fa-store" aria-hidden="true"></i>
                                <span>{{ $t('manual_order.pick_up') }}</span>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Who and where -->
        <div class="db-card mb-6">
            <div class="db-card-header">
                <h3 class="db-card-title">{{ $t('manual_order.customer') }}</h3>
            </div>
            <div class="db-card-body">
                <div class="form-row">
                    <div class="form-col-12 sm:form-col-6">
                        <label class="db-field-title required" for="manual-order-phone">{{ $t('manual_order.phone') }}</label>
                        <div class="flex items-center h-10 rounded-lg border bg-white overflow-hidden"
                            :class="errors.phone ? 'border-red-400' : 'border-[#D9DBE9]'">
                            <span class="px-3 h-full flex items-center text-sm text-gray-500 bg-[#F7F7FC] border-r border-[#D9DBE9]" dir="ltr">+880</span>
                            <input id="manual-order-phone" type="tel" inputmode="numeric" autocomplete="off" maxlength="16"
                                placeholder="01XXXXXXXXX" class="w-full h-full px-3 text-sm outline-none" dir="ltr"
                                :value="form.phone" @input="onPhone" />
                        </div>
                        <small class="db-field-alert" v-if="errors.phone">{{ errors.phone[0] }}</small>
                        <p v-else-if="customer" class="mt-1.5 flex flex-wrap items-center gap-1.5 text-xs text-[#1AB759]">
                            <i class="fa-solid fa-user-check" aria-hidden="true"></i>
                            <span>{{ $t('manual_order.existing_customer') }}: <b>{{ customer.name }}</b></span>
                            <span class="text-gray-500">· {{ $t('manual_order.orders', { n: customer.orders }) }}</span>
                        </p>
                        <p v-else-if="phoneValid && checkedPhone === form.phone" class="mt-1.5 flex items-center gap-1.5 text-xs text-gray-500">
                            <i class="fa-solid fa-user-plus" aria-hidden="true"></i>
                            <span>{{ $t('manual_order.new_customer') }}</span>
                        </p>
                    </div>
                    <div class="form-col-12 sm:form-col-6">
                        <label class="db-field-title required" for="manual-order-name">{{ $t('manual_order.name') }}</label>
                        <input id="manual-order-name" v-model="form.full_name" type="text" maxlength="190"
                            class="db-field-control" :class="errors.full_name ? 'invalid' : ''" autocomplete="off" />
                        <small class="db-field-alert" v-if="errors.full_name">{{ errors.full_name[0] }}</small>
                    </div>

                    <div class="form-col-12" v-if="delivery && addresses.length > 0">
                        <span class="db-field-title after:hidden">
                            <i class="fa-solid fa-clock-rotate-left mr-1 text-gray-400" aria-hidden="true"></i>
                            {{ $t('manual_order.previous_addresses') }}
                        </span>
                        <div class="flex flex-wrap gap-2">
                            <button v-for="(address, index) in addresses" :key="index" type="button"
                                class="max-w-full text-left text-xs px-3 py-1.5 rounded-full border border-[#D9DBE9] bg-white hover:border-primary hover:text-primary transition truncate"
                                @click="useAddress(address)">
                                {{ address.address }}<span v-if="address.thana">, {{ address.thana }}</span><span v-if="address.state">, {{ address.state }}</span>
                            </button>
                        </div>
                    </div>

                    <template v-if="delivery">
                        <div class="form-col-12 sm:form-col-6">
                            <label class="db-field-title required" for="manual-order-district">{{ $t('manual_order.district') }}</label>
                            <vue-select id="manual-order-district" class="db-field-control f-b-custom-select"
                                :class="errors.state ? 'invalid' : ''"
                                :modelValue="form.state" :options="districts" label-by="label" value-by="name"
                                :closeOnSelect="true" :searchable="true" :clearOnClose="true"
                                :placeholder="$t('manual_order.select_district')" search-placeholder="--"
                                @update:modelValue="setDistrict($event)" />
                            <small class="db-field-alert" v-if="errors.state">{{ errors.state[0] }}</small>
                        </div>
                        <div class="form-col-12 sm:form-col-6">
                            <label class="db-field-title required" for="manual-order-thana">{{ $t('manual_order.thana') }}</label>
                            <vue-select id="manual-order-thana" class="db-field-control f-b-custom-select"
                                :class="errors.thana ? 'invalid' : ''" :key="'thana-' + (form.state || '')"
                                :modelValue="form.thana" :options="thanaOptions" label-by="label" value-by="name" :disabled="!form.state"
                                :closeOnSelect="true" :searchable="true" :clearOnClose="true"
                                :placeholder="form.state ? $t('manual_order.select_thana') : $t('manual_order.select_district_first')" search-placeholder="--"
                                @update:modelValue="setThana($event)" />
                            <small class="db-field-alert" v-if="errors.thana">{{ errors.thana[0] }}</small>
                        </div>
                        <div class="form-col-12">
                            <label class="db-field-title required" for="manual-order-address">{{ $t('manual_order.address') }}</label>
                            <textarea id="manual-order-address" v-model="form.address" rows="2" maxlength="500"
                                class="db-field-control !h-auto !py-2" :class="errors.address ? 'invalid' : ''"
                                :placeholder="$t('manual_order.address_placeholder')"></textarea>
                            <small class="db-field-alert" v-if="errors.address">{{ errors.address[0] }}</small>
                        </div>
                    </template>
                </div>
            </div>
        </div>

        <!-- What -->
        <div class="db-card mb-6">
            <div class="db-card-header">
                <h3 class="db-card-title">
                    {{ $t('manual_order.products') }}
                    <span v-if="lines.length > 0" class="ml-1 text-sm font-normal text-gray-500">({{ itemCount }})</span>
                </h3>
            </div>
            <div class="db-card-body">
                <ManualOrderItemSearchComponent ref="search" :outletId="form.outlet_id" @pick="pickItem" />

                <div v-if="quoteError" class="mt-3 flex items-start gap-2 rounded-lg px-3 py-2 text-sm text-red-700 bg-red-50">
                    <i class="fa-solid fa-triangle-exclamation mt-0.5" aria-hidden="true"></i>
                    <span>{{ quoteError }}</span>
                </div>

                <ul v-if="lines.length > 0" class="mt-3 divide-y divide-[#EFF0F6]">
                    <li v-for="(line, index) in lines" :key="line.key" class="flex flex-wrap sm:flex-nowrap items-center gap-3 py-3">
                        <img :src="line.image" alt="" class="w-12 h-12 rounded-md object-cover flex-shrink-0 bg-gray-50">
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-medium text-heading truncate">{{ line.name }}</p>
                            <p class="text-xs text-gray-500 truncate">
                                <span v-if="line.variation_names">{{ line.variation_names }} · </span>{{ line.sku }}
                                · <del v-if="line.old_price > line.price" class="text-gray-400">{{ money(line.old_price) }}</del>
                                {{ money(line.price) }}
                            </p>
                            <p v-if="line.campaign" class="mt-0.5 text-xs font-medium text-primary truncate">
                                <i class="fa-solid fa-tag mr-0.5" aria-hidden="true"></i>{{ $t('manual_order.campaign_price', { name: line.campaign }) }}
                            </p>
                            <p v-if="blocks(line)" class="mt-0.5 text-xs font-medium text-red-600">
                                {{ $t('manual_order.short_blocked', { n: Math.max(0, line.stock) }) }}
                            </p>
                            <p v-else-if="shortfall(line) > 0" class="mt-0.5 text-xs font-medium text-amber-600">
                                {{ $t('manual_order.short_warning', { n: shortfall(line) }) }}
                            </p>
                            <p v-else-if="line.counted" class="mt-0.5 text-xs text-gray-400">
                                {{ $t('manual_order.in_stock', { n: line.stock }) }}
                            </p>
                        </div>
                        <div class="flex items-center gap-1 p-1 rounded-full bg-[#F7F7FC]">
                            <button type="button" class="mo-step" :disabled="line.quantity <= 1"
                                :aria-label="$t('manual_order.less')" @click="step(index, -1)">
                                <i class="fa-solid fa-minus" aria-hidden="true"></i>
                            </button>
                            <input type="number" min="1" inputmode="numeric" :value="line.quantity"
                                :aria-label="$t('label.quantity')" class="w-12 h-6 text-center text-sm font-medium bg-transparent"
                                @change="typeQuantity(index, $event)" />
                            <button type="button" class="mo-step" :aria-label="$t('manual_order.more')" @click="step(index, 1)">
                                <i class="fa-solid fa-plus" aria-hidden="true"></i>
                            </button>
                        </div>
                        <div class="w-24 text-right text-sm font-semibold text-heading">{{ money(line.price * line.quantity) }}</div>
                        <button type="button" class="w-8 h-8 flex items-center justify-center rounded-full text-[#E93C3C] hover:bg-[#FFF4F4]"
                            :aria-label="$t('button.remove')" @click="remove(index)">
                            <i class="lab lab-line-trash" aria-hidden="true"></i>
                        </button>
                    </li>
                </ul>
                <p v-else class="mt-4 py-6 text-center text-sm text-gray-500 rounded-lg border border-dashed border-[#D9DBE9]">
                    {{ $t('manual_order.empty_lines') }}
                </p>
                <small class="db-field-alert" v-if="errors.lines">{{ errors.lines[0] }}</small>
            </div>
        </div>
    </div>

    <!-- The money, how it is paid, and the button -->
    <div class="col-12 lg:col-4">
        <div class="db-card lg:sticky lg:top-24">
            <div class="db-card-header">
                <h3 class="db-card-title">{{ $t('manual_order.summary') }}</h3>
            </div>
            <div class="db-card-body">
                <dl class="flex flex-col gap-3 text-sm">
                    <div class="flex items-center justify-between">
                        <dt class="text-gray-600">{{ $t('manual_order.subtotal') }}</dt>
                        <dd class="font-medium text-heading">{{ money(subtotal) }}</dd>
                    </div>
                    <div class="flex items-center justify-between" v-if="quote.tax > 0">
                        <dt class="text-gray-600">{{ $t('manual_order.tax') }}</dt>
                        <dd class="font-medium text-heading">{{ money(quote.tax) }}</dd>
                    </div>
                    <!-- The coupon the server picked (the best one) or the one staff chose -->
                    <template v-if="lines.length > 0 && quote.coupons.length > 0">
                        <div class="flex items-center justify-between gap-3">
                            <dt><label for="manual-order-coupon" class="text-gray-600">{{ $t('manual_order.coupon') }}</label></dt>
                            <dd class="font-medium text-heading" v-if="couponAmount > 0">&minus;{{ money(couponAmount) }}</dd>
                        </div>
                        <select id="manual-order-coupon" :value="couponValue" @change="chooseCoupon($event.target.value)"
                            class="-mt-1 w-full h-9 px-2 text-sm rounded-md border border-[#D9DBE9] bg-white focus:border-primary outline-none">
                            <option value="0">{{ $t('manual_order.no_coupon') }}</option>
                            <option v-for="coupon in quote.coupons" :key="coupon.id" :value="coupon.id"
                                :disabled="!coupon.usable || coupon.amount <= 0">{{ couponLabel(coupon) }}</option>
                        </select>
                        <p v-if="couponChoice === null && quote.coupon" class="-mt-2 text-xs text-gray-500">{{ $t('manual_order.coupon_auto') }}</p>
                    </template>
                    <!-- Wraps under its label when the card is narrow, instead of spilling out. -->
                    <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1.5">
                        <dt><label for="manual-order-discount" class="text-gray-600">{{ $t('manual_order.discount') }}</label></dt>
                        <dd class="flex items-center gap-1.5 ml-auto">
                            <!-- % or taka, as at the till; the order stores the taka figure -->
                            <div class="mo-unit" role="radiogroup" :aria-label="$t('manual_order.discount_type')">
                                <button type="button" role="radio" :aria-checked="percentMode ? 'true' : 'false'"
                                    :class="percentMode ? 'mo-unit-on' : ''" @click="setDiscountType('percent')">%</button>
                                <button type="button" role="radio" :aria-checked="!percentMode ? 'true' : 'false'"
                                    :class="!percentMode ? 'mo-unit-on' : ''" @click="setDiscountType('fixed')">{{ currencySymbol }}</button>
                            </div>
                            <input id="manual-order-discount" v-model="form.discount" type="number" min="0" step="any"
                                :max="percentMode ? 100 : null" inputmode="decimal" placeholder="0"
                                class="w-20 h-9 px-2 text-right rounded-md border border-[#D9DBE9] focus:border-primary outline-none" />
                        </dd>
                    </div>
                    <p v-if="percentMode && discount > 0 && !percentTooBig" class="-mt-2 text-xs text-right text-gray-500">&minus;{{ money(discount) }}</p>
                    <p v-if="percentTooBig" class="-mt-2 text-xs text-red-600">{{ $t('manual_order.percent_too_big') }}</p>
                    <p v-else-if="discountTooBig" class="-mt-2 text-xs text-red-600">{{ $t('manual_order.discount_too_big') }}</p>
                    <template v-if="delivery">
                        <div class="flex items-center justify-between gap-3">
                            <dt>
                                <label for="manual-order-shipping" class="text-gray-600">{{ $t('manual_order.delivery_charge') }}</label>
                                <span v-if="shippingRuleLabel" class="block text-xs text-gray-400">{{ shippingRuleLabel }}</span>
                            </dt>
                            <dd>
                                <input id="manual-order-shipping" v-model="form.shipping_charge" type="number" min="0" step="any"
                                    inputmode="decimal" placeholder="0"
                                    class="w-28 h-9 px-2 text-right rounded-md border border-[#D9DBE9] focus:border-primary outline-none"
                                    @input="shippingTouched = true" />
                            </dd>
                        </div>
                        <p v-if="shippingTouched && suggestedShipping !== round2(form.shipping_charge)" class="-mt-2 text-xs text-right text-gray-500">
                            {{ $t('manual_order.suggested', { amount: money(suggestedShipping) }) }} ·
                            <button type="button" class="text-primary underline" @click="useSuggestedShipping">{{ $t('manual_order.use_suggested') }}</button>
                        </p>
                    </template>
                    <div class="flex items-center justify-between pt-3 border-t border-dashed border-[#D9DBE9]">
                        <dt class="font-semibold text-heading">{{ $t('manual_order.total') }}</dt>
                        <dd class="text-lg font-bold text-heading">
                            <i v-if="quoting" class="fa-solid fa-spinner fa-spin mr-1 text-xs text-gray-400" aria-hidden="true"></i>{{ money(total) }}
                        </dd>
                    </div>
                </dl>

                <span class="db-field-title mt-5">{{ $t('manual_order.payment') }}</span>
                <div class="mo-segment" role="radiogroup" :aria-label="$t('manual_order.payment')">
                    <button type="button" role="radio" :aria-checked="!form.paid ? 'true' : 'false'"
                        :class="!form.paid ? 'mo-segment-on' : ''" @click="form.paid = false">
                        <span>{{ $t('manual_order.cash_on_delivery') }}</span>
                    </button>
                    <button type="button" role="radio" :aria-checked="form.paid ? 'true' : 'false'"
                        :class="form.paid ? 'mo-segment-on' : ''" @click="form.paid = true">
                        <span>{{ $t('manual_order.paid_in_advance') }}</span>
                    </button>
                </div>

                <label class="db-field-title mt-5" for="manual-order-note">
                    {{ $t('manual_order.note') }} <span class="font-normal text-gray-400">({{ $t('label.optional') }})</span>
                </label>
                <textarea id="manual-order-note" v-model="form.note" rows="3" maxlength="1000" class="db-field-control !h-auto !py-2"
                    :placeholder="$t('manual_order.note_placeholder')"></textarea>
                <small class="db-field-alert" v-if="errors.note">{{ errors.note[0] }}</small>

                <p v-if="missing" class="mt-4 flex items-start gap-2 text-xs text-gray-500">
                    <i class="fa-solid fa-circle-info mt-0.5" aria-hidden="true"></i>
                    <span>{{ missing }}</span>
                </p>
                <button type="button" class="db-btn-full mt-3 h-11 text-white bg-primary disabled:opacity-50 disabled:cursor-not-allowed"
                    :disabled="!canPlace" @click="place">
                    <i v-if="submitting" class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i>
                    <span>{{ submitting ? $t('manual_order.placing') : $t('manual_order.place_order') }}</span>
                </button>
                <p v-if="form.outlet_id" class="mt-2 text-xs text-center text-gray-500">
                    {{ $t('manual_order.stock_leaves', { branch: branchName }) }}
                </p>
            </div>
        </div>
    </div>
</template>

<script>
import axios from "axios";
import LoadingComponent from "../components/LoadingComponent";
import ManualOrderItemSearchComponent from "./ManualOrderItemSearchComponent";
import alertService from "../../../services/alertService";
import appService from "../../../services/appService";
import phoneService from "../../../services/phoneService";
import bdDistricts from "../../../data/bdDistricts";
import { thanasOf, thanaOptions } from "../../../data/bdThanas";
import orderTypeEnum from "../../../enums/modules/orderTypeEnum";
import sourceEnum from "../../../enums/modules/sourceEnum";
import statusEnum from "../../../enums/modules/statusEnum";
import { save } from "../cashCalculation/cashHttp";
import {
    addItem, applyQuote, blocks, orderTotal, payload, removeLine, requestLines, round2, setQuantity, shortfall,
    staffDiscount, subtotalOf, toQuantity,
} from "../../../services/manualOrderRules";

// The packing branch is remembered per device, like the till's: the person
// answering the page's chats usually packs from the same shop all day.
const BRANCH_KEY = "manual_order_branch";
// % or taka for the discount, remembered on the device the same way.
const DISCOUNT_TYPE_KEY = "manual_order_discount_type";

export default {
    name: "OnlineOrderCreateComponent",
    components: { LoadingComponent, ManualOrderItemSearchComponent },
    data() {
        return {
            loading: { isActive: false },
            orderTypes: orderTypeEnum,
            form: {
                source: null,
                outlet_id: null,
                order_type: orderTypeEnum.DELIVERY,
                phone: "",
                full_name: "",
                state: null,
                thana: null,
                address: "",
                discount: "",
                // "fixed" (taka) or "percent" of the items subtotal.
                discount_type: "fixed",
                shipping_charge: 0,
                paid: false,
                note: "",
            },
            lines: [],
            quote: { subtotal: 0, tax: 0, shipping_charge: 0, shipping_rule: null, coupon: null, coupons: [] },
            // null = let the server pick the best coupon, 0 = none, else that coupon.
            couponChoice: null,
            quoting: false,
            quoteError: "",
            quoteSeq: 0,
            quoteTimer: null,
            shippingTouched: false,
            customer: null,
            addresses: [],
            checkedPhone: "",
            lookupTimer: null,
            lookupSeq: 0,
            errors: {},
            submitting: false,
            // One idempotency key per payload (see cashHttp.save): a Place
            // order resent after a lost answer is not booked twice.
            saveMemo: {},
            districts: bdDistricts.map((district) => ({ name: district.name, label: district.name + " (" + district.bn_name + ")" })),
        };
    },
    computed: {
        // The thanas of the chosen district, for the Thana box.
        thanas: function () {
            return thanasOf(this.form.state);
        },
        // The same thanas with their Bangla names, as the District box shows.
        thanaOptions: function () {
            return thanaOptions(this.form.state);
        },
        setting: function () {
            return this.$store.getters["frontendSetting/lists"] || {};
        },
        outlets: function () {
            return this.$store.getters["outlet/lists"] || [];
        },
        // The list the API answers with is already limited to the branches
        // this staff member works in; one branch means nothing to choose.
        branchLocked: function () {
            return this.outlets.length === 1 && !!this.form.outlet_id;
        },
        branchName: function () {
            const outlet = this.outlets.find((candidate) => candidate.id === this.form.outlet_id);
            return outlet ? outlet.name : "";
        },
        channels: function () {
            return [
                { value: sourceEnum.FACEBOOK, label: this.$t("manual_order.facebook"), icon: "fa-brands fa-facebook", on: "mo-channel-facebook" },
                { value: sourceEnum.MESSENGER, label: this.$t("manual_order.messenger"), icon: "fa-brands fa-facebook-messenger", on: "mo-channel-messenger" },
                { value: sourceEnum.WHATSAPP, label: this.$t("manual_order.whatsapp"), icon: "fa-brands fa-whatsapp", on: "mo-channel-whatsapp" },
                { value: sourceEnum.INSTAGRAM, label: this.$t("manual_order.instagram"), icon: "fa-brands fa-instagram", on: "mo-channel-instagram" },
                { value: sourceEnum.PHONE, label: this.$t("manual_order.phone_call"), icon: "fa-solid fa-phone", on: "mo-channel-phone" },
                { value: sourceEnum.OTHER, label: this.$t("manual_order.other"), icon: "fa-solid fa-ellipsis", on: "mo-channel-other" },
            ];
        },
        delivery: function () {
            return this.form.order_type === orderTypeEnum.DELIVERY;
        },
        phoneValid: function () {
            return phoneService.isValid(this.form.phone);
        },
        itemCount: function () {
            return this.lines.reduce((sum, line) => sum + toQuantity(line.quantity), 0);
        },
        subtotal: function () {
            return subtotalOf(this.lines);
        },
        percentMode: function () {
            return this.form.discount_type === "percent";
        },
        currencySymbol: function () {
            return this.setting.site_default_currency_symbol || "৳";
        },
        // Staff's own discount, in taka.
        discount: function () {
            return staffDiscount(this.subtotal, this.form.discount_type, this.form.discount);
        },
        percentTooBig: function () {
            return this.percentMode && Number(this.form.discount) > 100;
        },
        couponAmount: function () {
            return this.quote.coupon ? round2(this.quote.coupon.amount) : 0;
        },
        // What the coupon box shows: the coupon the quote applied, or none.
        couponValue: function () {
            return this.quote.coupon ? this.quote.coupon.id : 0;
        },
        discountTooBig: function () {
            return round2(this.discount + this.couponAmount) > this.subtotal;
        },
        // Which delivery rule the charge follows, under its label.
        shippingRuleLabel: function () {
            if (!this.delivery) return "";
            if (!this.form.state || !this.form.thana) return this.$t("manual_order.choose_area");
            const rule = this.quote.shipping_rule;
            if (!rule) return "";
            if ((rule.kind === "thana" || rule.kind === "district") && rule.area) return rule.area;
            if (rule.kind === "default") return this.$t("manual_order.other_areas");
            return "";
        },
        suggestedShipping: function () {
            return round2(this.quote.shipping_charge);
        },
        shipping: function () {
            return this.delivery ? round2(this.form.shipping_charge) : 0;
        },
        total: function () {
            return orderTotal({
                subtotal: this.subtotal, tax: this.quote.tax, discount: this.discount, coupon: this.couponAmount, shipping: this.shipping,
            });
        },
        // Why Place order is not available yet - the first thing missing.
        missing: function () {
            if (!this.form.source) return this.$t("manual_order.need_channel");
            if (!this.form.outlet_id) return this.$t("manual_order.need_branch");
            if (!this.phoneValid) return this.$t("manual_order.need_phone");
            if (!String(this.form.full_name || "").trim()) return this.$t("manual_order.need_name");
            if (this.delivery && (!this.form.state || !this.form.thana || !String(this.form.address || "").trim())) return this.$t("manual_order.need_address");
            if (this.lines.length === 0) return this.$t("manual_order.need_products");
            if (this.lines.some((line) => blocks(line))) return this.$t("manual_order.need_stock");
            if (this.percentTooBig) return this.$t("manual_order.percent_too_big");
            if (this.discountTooBig) return this.$t("manual_order.discount_too_big");
            if (round2(this.form.discount) < 0 || round2(this.form.shipping_charge) < 0) return this.$t("manual_order.discount_too_big");
            return "";
        },
        canPlace: function () {
            return !this.missing && !this.quoting && !this.quoteError && !this.submitting;
        },
    },
    mounted() {
        try {
            if (localStorage.getItem(DISCOUNT_TYPE_KEY) === "percent") {
                this.form.discount_type = "percent";
            }
        } catch (err) {
            // Storage blocked: taka, as before.
        }
        this.loadOutlets();
    },
    beforeUnmount() {
        clearTimeout(this.quoteTimer);
        clearTimeout(this.lookupTimer);
    },
    methods: {
        round2: round2,
        blocks: blocks,
        shortfall: shortfall,
        money: function (amount) {
            return appService.currencyFormat(amount || 0, this.setting.site_digit_after_decimal_point ?? 2,
                this.setting.site_default_currency_symbol ?? "", this.setting.site_currency_position);
        },
        loadOutlets: function () {
            this.loading.isActive = true;
            this.$store.dispatch("outlet/lists", {
                paginate: 0,
                order_column: "id",
                order_type: "asc",
                status: statusEnum.ACTIVE,
            }).then((res) => {
                this.loading.isActive = false;
                this.applyOutlets((res && res.data && res.data.data) || []);
            }).catch(() => {
                this.loading.isActive = false;
            });
        },
        /** The branch remembered on this device, if it is still offered; else the first. */
        applyOutlets: function (outlets) {
            let remembered = null;
            try {
                remembered = Number(localStorage.getItem(BRANCH_KEY)) || null;
            } catch (err) {
                remembered = null;
            }
            const offered = outlets.some((outlet) => outlet.id === remembered);
            if (outlets.length > 0) {
                this.setBranch(offered ? remembered : outlets[0].id);
            }
        },
        setBranch: function (id) {
            this.form.outlet_id = id || null;
            try {
                if (id) {
                    localStorage.setItem(BRANCH_KEY, id);
                }
            } catch (err) {
                // Storage blocked: the choice still holds for this order.
            }
            this.requote();
        },
        setChannel: function (value) {
            this.form.source = value;
            this.clearError("source");
        },
        setOrderType: function (value) {
            this.form.order_type = value;
            this.requote();
        },
        setDistrict: function (value) {
            // A new address: the charge follows it again, even after a typed one.
            if ((value || null) !== this.form.state) {
                this.shippingTouched = false;
            }
            this.form.state = value || null;
            // Another district has other thanas: the one picked before goes.
            if (!thanasOf(this.form.state).includes(this.form.thana)) {
                this.form.thana = null;
            }
            this.clearError("state");
            this.requote();
        },
        setThana: function (value) {
            if ((value || null) !== this.form.thana) {
                this.shippingTouched = false;
            }
            this.form.thana = value || null;
            this.clearError("thana");
            this.requote();
        },
        onPhone: function (event) {
            const cleaned = phoneService.clean(event.target.value);
            if (event.target.value !== cleaned) {
                event.target.value = cleaned;
            }
            this.form.phone = cleaned;
            this.clearError("phone");
            this.customer = null;
            this.addresses = [];
            clearTimeout(this.lookupTimer);
            if (phoneService.isValid(cleaned)) {
                this.lookupTimer = setTimeout(() => this.lookupCustomer(cleaned), 300);
                // A coupon's per-customer limit is counted on the number.
                this.requote();
            }
        },
        /** Who the number belongs to: their name, how often they ordered, where to. */
        lookupCustomer: function (phone) {
            const seq = ++this.lookupSeq;
            return axios.get("admin/online-order/customer", { params: { phone: phone } }).then((res) => {
                if (seq !== this.lookupSeq || phone !== this.form.phone) {
                    return;
                }
                const data = (res && res.data && res.data.data) || {};
                this.checkedPhone = phone;
                this.customer = data.customer || null;
                this.addresses = data.addresses || [];
                if (this.customer && !String(this.form.full_name || "").trim()) {
                    this.form.full_name = this.customer.name;
                }
            }).catch(() => {
                if (seq === this.lookupSeq) {
                    this.checkedPhone = "";
                }
            });
        },
        useAddress: function (address) {
            if (address.full_name) {
                this.form.full_name = address.full_name;
            }
            this.form.address = address.address;
            this.setDistrict(address.state || null);
            // Blank on an address from before the thana was asked for.
            this.setThana(thanasOf(address.state).includes(address.thana) ? address.thana : null);
            this.clearError("address");
        },
        pickItem: function (item) {
            this.lines = addItem(this.lines, item);
            this.clearError("lines");
            this.requote();
        },
        step: function (index, by) {
            this.lines = setQuantity(this.lines, index, toQuantity(this.lines[index].quantity) + by);
            this.requote();
        },
        typeQuantity: function (index, event) {
            this.lines = setQuantity(this.lines, index, event.target.value);
            event.target.value = this.lines[index].quantity;
            this.requote();
        },
        remove: function (index) {
            this.lines = removeLine(this.lines, index);
            this.requote();
        },
        setDiscountType: function (type) {
            this.form.discount_type = type === "percent" ? "percent" : "fixed";
            try {
                localStorage.setItem(DISCOUNT_TYPE_KEY, this.form.discount_type);
            } catch (err) {
                // Storage blocked: the choice still holds for this order.
            }
        },
        chooseCoupon: function (value) {
            this.couponChoice = Number(value) || 0;
            this.requote();
        },
        couponLabel: function (coupon) {
            if (coupon.reason === "minimum_order") {
                return coupon.code + " - " + this.$t("manual_order.coupon_needs", { amount: this.money(coupon.minimum_order) });
            }
            if (coupon.reason === "limit") {
                return coupon.code + " - " + this.$t("manual_order.coupon_used_up");
            }
            return coupon.code + " (-" + this.money(coupon.amount) + ")";
        },
        useSuggestedShipping: function () {
            this.shippingTouched = false;
            this.form.shipping_charge = this.suggestedShipping;
        },
        clearError: function (field) {
            if (this.errors[field]) {
                const errors = { ...this.errors };
                delete errors[field];
                this.errors = errors;
            }
        },
        /** Prices, tax, the branch's stock and the suggested delivery charge - from the server, after a short pause. */
        requote: function () {
            clearTimeout(this.quoteTimer);
            // A reply already on its way is for the old form: ignore it, or it
            // would bring back its coupon and free Place Order during the pause.
            this.quoteSeq++;
            this.quoting = true;
            this.quoteTimer = setTimeout(() => this.runQuote(), 250);
        },
        runQuote: function () {
            const seq = ++this.quoteSeq;
            this.quoting = true;
            return axios.post("admin/online-order/quote", {
                order_type: this.form.order_type,
                outlet_id: this.form.outlet_id || undefined,
                state: this.form.state || null,
                thana: this.form.thana || null,
                phone: this.form.phone || null,
                coupon_id: this.couponChoice,
                lines: requestLines(this.lines),
            }).then((res) => {
                if (seq !== this.quoteSeq) {
                    return;
                }
                const quote = (res && res.data && res.data.data) || {};
                this.quote = {
                    subtotal: round2(quote.subtotal),
                    tax: round2(quote.tax),
                    shipping_charge: round2(quote.shipping_charge),
                    shipping_rule: quote.shipping_rule || null,
                    coupon: quote.coupon || null,
                    coupons: Array.isArray(quote.coupons) ? quote.coupons : [],
                };
                this.lines = applyQuote(this.lines, quote.lines || []);
                if (!this.shippingTouched) {
                    this.form.shipping_charge = this.quote.shipping_charge;
                }
                this.quoteError = "";
                this.quoting = false;
            }).catch((err) => {
                if (seq !== this.quoteSeq) {
                    return;
                }
                const body = (err && err.response && err.response.data) || {};
                this.quoteError = body.message || this.$t("message.something_wrong");
                this.quoting = false;
            });
        },
        place: function () {
            if (!this.canPlace) {
                return;
            }
            this.submitting = true;
            this.errors = {};
            const body = payload(this.form, this.lines, this.total, {
                discount: this.discount,
                couponId: this.quote.coupon ? this.quote.coupon.id : 0,
            });
            save("admin/online-order", body, this.saveMemo).then((res) => {
                alertService.success(this.$t("manual_order.placed"));
                this.$router.push({ name: "admin.order.show", params: { id: res.data.data.id } });
            }).catch((err) => {
                this.submitting = false;
                const body = (err && err.response && err.response.data) || {};
                if (body.errors && typeof body.errors === "object") {
                    this.errors = body.errors;
                    const first = Object.values(body.errors)[0];
                    alertService.error(Array.isArray(first) ? first[0] : String(first));
                } else {
                    alertService.error(body.message || this.$t("message.something_wrong"));
                    // A price or the shelf may have moved: show the fresh figures.
                    this.runQuote();
                }
            });
        },
    },
};
</script>

<style scoped>
.mo-channel {
    display: inline-flex;
    align-items: center;
    gap: 0.5rem;
    height: 2.5rem;
    padding: 0 1rem;
    border-radius: 9999px;
    border: 1px solid transparent;
    font-size: 0.875rem;
    font-weight: 500;
    transition: background-color 0.15s, border-color 0.15s, color 0.15s;
}

.mo-channel-off {
    border-color: #d9dbe9;
    background: #fff;
    color: #374151;
}

.mo-channel-off:hover {
    border-color: #9ca3af;
}

.mo-channel-facebook { background: #1877f2; color: #fff; }
.mo-channel-messenger { background: #0a7cff; color: #fff; }
.mo-channel-whatsapp { background: #1fa855; color: #fff; }
.mo-channel-instagram { background: #d62976; color: #fff; }
.mo-channel-phone { background: #374151; color: #fff; }
.mo-channel-other { background: #6b7280; color: #fff; }

.mo-segment {
    display: flex;
    padding: 0.25rem;
    gap: 0.25rem;
    border-radius: 0.5rem;
    background: #f7f7fc;
    border: 1px solid #eff0f6;
}

.mo-segment > button {
    flex: 1 1 0;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 0.5rem;
    min-height: 2.25rem;
    padding: 0 0.75rem;
    border-radius: 0.375rem;
    font-size: 0.8125rem;
    color: #4b5563;
    transition: background-color 0.15s, color 0.15s, box-shadow 0.15s;
}

.mo-segment > button.mo-segment-on {
    background: #fff;
    color: rgb(var(--heading));
    font-weight: 600;
    box-shadow: 0 1px 3px rgb(0 0 0 / 0.08);
}

/* The % / taka switch beside the Discount box: the segment look, smaller. */
.mo-unit {
    display: inline-flex;
    padding: 0.125rem;
    gap: 0.125rem;
    border-radius: 0.375rem;
    background: #f7f7fc;
    border: 1px solid #eff0f6;
}

.mo-unit > button {
    min-width: 1.75rem;
    height: 1.875rem;
    padding: 0 0.375rem;
    border-radius: 0.25rem;
    font-size: 0.8125rem;
    color: #4b5563;
}

.mo-unit > button.mo-unit-on {
    background: #fff;
    color: rgb(var(--heading));
    font-weight: 600;
    box-shadow: 0 1px 3px rgb(0 0 0 / 0.08);
}

.mo-step {
    width: 1.5rem;
    height: 1.5rem;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border-radius: 9999px;
    font-size: 0.7rem;
    color: #4b5563;
}

.mo-step:hover:not(:disabled) {
    color: rgb(var(--primary));
    background: #fff;
}

.mo-step:disabled {
    opacity: 0.35;
    cursor: not-allowed;
}

/* The number box keeps its arrows out of the stepper. */
input[type="number"]::-webkit-inner-spin-button,
input[type="number"]::-webkit-outer-spin-button {
    -webkit-appearance: none;
    margin: 0;
}

input[type="number"] {
    -moz-appearance: textfield;
    appearance: textfield;
}
</style>
