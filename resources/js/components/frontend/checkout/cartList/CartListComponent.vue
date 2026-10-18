<template>
    <div class="row">
        <div class="col-12 lg:col-8">
            <ul v-if="carts.length > 0" class="p-4 mb-11 rounded-2xl shadow-card">
                <li v-for="(cart, index) in carts"
                    class="flex items-start gap-3 pb-4 mb-4 border-b last:mb-0 last:pb-0 last:border-none border-gray-100">
                    <img :src="cart.image" alt="products" class="w-28 rounded-lg flex-shrink-0" />

                    <div class="relative w-full overflow-hidden">
                        <h4 class="font-semibold capitalize whitespace-nowrap overflow-hidden text-ellipsis mb-1">
                            {{ cart.name }}
                        </h4>
                        <!-- The same product can legitimately appear twice at
                             two prices: once from a campaign page, once from
                             the normal listing. Without this the two rows look
                             identical and the price difference reads as a bug. -->
                        <span v-if="cart.campaign_id"
                            class="inline-block mb-1 px-2 py-0.5 rounded-full text-[10px] font-semibold bg-primary/10 text-primary">
                            {{ $t('label.campaign_price') }}
                        </span>
                        <div v-if="cart.variation_id > 0" class="flex flex-wrap mb-2">
                            <span class="text-xs capitalize inline-flex items-center">{{ cart.variation_names }}</span>
                        </div>
                        <div class="flex flex-wrap gap-3 mb-3">
                    <span class="font-semibold font-sans">
                        {{ currencyFormat(cart.price, setting.site_digit_after_decimal_point, setting.site_default_currency_symbol, setting.site_currency_position) }}
                    </span>
                            <del v-if="cart.discount > 0" class="font-semibold font-sans text-[#FF6262]">
                                {{ currencyFormat(cart.old_price, setting.site_digit_after_decimal_point, setting.site_default_currency_symbol, setting.site_currency_position) }}
                            </del>
                        </div>

                        <div class="flex items-start justify-between gap-3">
                            <div class="flex items-center gap-1 w-28 p-1 rounded-full bg-[#F7F7FC]">
                                <button @click.prevent="quantityDecrement(index, cart)" type="button"
                                        :class="cart.quantity === 1 ? 'cursor-not-allowed': ''"
                                        aria-label="-" class="lab-fill-circle-minus w-8 h-8 shrink-0 inline-flex items-center justify-center rounded-full text-lg leading-none transition-all duration-300 hover:text-primary"></button>
                                <input v-on:keypress="onlyNumber($event)" v-on:keyup="quantityUp(index, cart, $event)" v-on:blur="quantityUp(index, cart, $event)"
                                       type="number" min="1" step="1" :value="cart.quantity" :aria-label="$t('label.quantity')"
                                       class="text-center w-full min-w-0 h-8 text-sm font-medium bg-transparent">
                                <button :class="quantityAtLimit(cart) ? 'cursor-not-allowed': ''"
                                        @click.prevent="quantityIncrement(index, cart)" type="button"
                                        aria-label="+" class="lab-fill-circle-plus w-8 h-8 shrink-0 inline-flex items-center justify-center rounded-full text-lg leading-none transition-all duration-300 hover:text-primary"></button>
                            </div>
                            <button @click.prevent="removeProduct(index)"
                                    class="flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-[#FFF4F4] text-[#E93C3C] transition-all duration-300 hover:bg-[#E93C3C] hover:text-white">
                                <i class="lab-line-trash text-sm"></i>
                                <span class="text-xs font-medium capitalize hidden sm:block">{{ $t('button.remove') }}</span>
                            </button>
                        </div>
                    </div>
                </li>
            </ul>

            <div class="text-right">
                <router-link :to="{name : 'frontend.checkout.checkout'}" class="max-lg:hidden field-button w-fit font-semibold tracking-wide normal-case">{{ $t('button.process_to_checkout') }}</router-link>
            </div>
        </div>

        <div class="col-12 lg:col-4">
            <div class="co-sticky">
                <!-- Items are already listed beside this panel on the cart
                     step, so the summary shows totals only. -->
                <SummeryComponent :items="false">
                    <template #promo>
                        <ExtraComponent v-if="authStatus" />
                    </template>

                    <template #action>
                        <router-link :to="{ name : 'frontend.checkout.checkout' }"
                                     class="co-place max-lg:hidden mt-4">
                            {{ $t('button.process_to_checkout') }}
                        </router-link>
                    </template>
                </SummeryComponent>
            </div>
        </div>
    </div>

    <div class="co-bar">
        <div class="co-bar-total">
            <span>{{ $t('label.total') }}</span>
            <b>{{ money(total) }}</b>
        </div>
        <router-link :to="{ name : 'frontend.checkout.checkout' }" class="co-bar-cta">
            {{ $t('button.process_to_checkout') }}
        </router-link>
    </div>
</template>

<script>
import appService from "../../../../services/appService";
import alertService from "../../../../services/alertService";
import ExtraComponent from "../ExtraComponent.vue";
import SummeryComponent from "../SummeryComponent.vue";
import { normalizeQuantity, quantityAtLimit } from "../../components/quantityControl";

export default {
    name: "CartListComponent",
    components: {SummeryComponent, ExtraComponent},
    computed: {
        setting: function () {
            return this.$store.getters['frontendSetting/lists'];
        },
        authStatus: function () {
            return this.$store.getters.authStatus;
        },
        carts: function () {
            return this.$store.getters['frontendCart/lists'];
        },
        total: function () {
            return this.$store.getters['frontendCart/total'];
        }
    },
    methods: {
        quantityAtLimit,
        onlyNumber: function (e) {
            return appService.onlyNumber(e);
        },
        currencyFormat(amount, decimal, currency, position) {
            return appService.currencyFormat(amount, decimal, currency, position);
        },
        money(amount) {
            const setting = this.setting || {};

            return appService.currencyFormat(
                amount,
                setting.site_digit_after_decimal_point,
                setting.site_default_currency_symbol,
                setting.site_currency_position
            );
        },
        quantityUp: function (id, product, e) {
            const value = e.target.value;
            if (e.type === "keyup" && value === "") {
                return;
            }
            if (Number(product.maximum_purchase_quantity) > 0 && Number(value) > Number(product.maximum_purchase_quantity)) {
                alertService.error(this.$t('message.purchase_limit_exceeded'));
            }
            const quantity = normalizeQuantity(value, product);
            e.target.value = quantity;
            this.$store.dispatch('frontendCart/quantity', {id: id, status: quantity}).then().catch();
        },
        quantityIncrement: function (id, product) {
            if (Number(product.maximum_purchase_quantity) > 0 && Number(product.quantity) >= Number(product.maximum_purchase_quantity)) {
                alertService.error(this.$t('message.purchase_limit_exceeded'));
            }
            const quantity = normalizeQuantity(normalizeQuantity(product.quantity) + 1, product);
            this.$store.dispatch('frontendCart/quantity', {id: id, status: quantity}).then().catch();
        },
        quantityDecrement: function (id, product) {
            const quantity = normalizeQuantity(normalizeQuantity(product.quantity) - 1, product);
            this.$store.dispatch('frontendCart/quantity', {id: id, status: quantity}).then().catch();
        },
        removeProduct: function (id) {
            this.$store.dispatch('frontendCart/remove', {id: id}).then().catch();
        }
    }
}
</script>
