<template>
    <div class="row">
        <div class="col-12 lg:col-8">
            <ul v-if="carts.length > 0" class="p-4 mb-11 rounded-2xl shadow-card">
                <li v-for="(cart, index) in carts"
                    class="flex items-start gap-3 pb-4 mb-4 border-b last:mb-0 last:pb-0 last:border-none border-gray-100">
                    <!-- Back to the product to re-check a shade or the
                         ingredients. Lines persisted before the slug was kept
                         carry none and stay plain. -->
                    <router-link v-if="cart.slug" :to="{ name: 'frontend.product.details', params: { slug: cart.slug } }"
                                 class="flex-shrink-0">
                        <img :src="cart.image" alt="products" class="w-28 rounded-lg" />
                    </router-link>
                    <img v-else :src="cart.image" alt="products" class="w-28 rounded-lg flex-shrink-0" />

                    <div class="relative w-full overflow-hidden">
                        <h4 class="font-semibold capitalize whitespace-nowrap overflow-hidden text-ellipsis mb-1">
                            <router-link v-if="cart.slug" :to="{ name: 'frontend.product.details', params: { slug: cart.slug } }">
                                {{ cart.name }}
                            </router-link>
                            <template v-else>{{ cart.name }}</template>
                        </h4>
                        <!-- Re-read from the shop when this step opened
                             (frontendCart/sync): this line cannot be bought
                             now, and the order would be refused with it in. -->
                        <span v-if="cart.unavailable"
                              class="inline-block mb-1 px-2 py-0.5 rounded-full text-[10px] font-semibold bg-[#FFF4F4] text-[#E93C3C]">
                            {{ $t('label.stock_out') }}
                        </span>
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
                            <!-- The box pops once when the number really
                                 changes and the buttons press under the thumb:
                                 a hover colour was the only feedback here,
                                 which is none at all on a phone. -->
                            <div class="flex items-center gap-1 w-28 p-1 rounded-full bg-cream"
                                 :class="bumped === index ? 'qty-pop' : ''">
                                <button @click.prevent="quantityDecrement(index, cart)" type="button"
                                        :class="cart.quantity === 1 ? 'cursor-not-allowed': ''"
                                        aria-label="-" class="lab-fill-circle-minus w-8 h-8 shrink-0 inline-flex items-center justify-center rounded-full text-lg leading-none transition-transform duration-press ease-out-soft hover:text-primary active:scale-90"></button>
                                <input v-on:keypress="onlyNumber($event)" v-on:keyup="quantityUp(index, cart, $event)" v-on:blur="quantityUp(index, cart, $event)"
                                       type="number" min="1" step="1" :value="cart.quantity" :aria-label="$t('label.quantity')"
                                       class="text-center w-full min-w-0 h-8 text-sm font-medium bg-transparent">
                                <button :class="quantityAtLimit(cart) ? 'cursor-not-allowed': ''"
                                        @click.prevent="quantityIncrement(index, cart)" type="button"
                                        aria-label="+" class="lab-fill-circle-plus w-8 h-8 shrink-0 inline-flex items-center justify-center rounded-full text-lg leading-none transition-transform duration-press ease-out-soft hover:text-primary active:scale-90"></button>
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

            <!-- No way into checkout while the cart is empty: it used to mint a
                 guest account and an address and end at Confirm Order with an
                 untranslated developer message. -->
            <div v-if="carts.length > 0" class="text-right">
                <router-link :to="{name : 'frontend.checkout.checkout'}" class="max-lg:hidden field-button w-fit font-semibold tracking-wide normal-case">{{ $t('button.process_to_checkout') }}</router-link>
            </div>
        </div>

        <div class="col-12 lg:col-4">
            <div class="co-sticky">
                <!-- Items are already listed beside this panel on the cart
                     step, so the summary shows totals only. -->
                <SummeryComponent :items="false">
                    <template #promo>
                        <!-- Everyone, session or not: the ads promise a code
                             and there was nowhere to type it before payment.
                             The panel itself holds a visitor's code and says
                             it applies after the one-click account. -->
                        <ExtraComponent />
                    </template>

                    <template #action>
                        <router-link v-if="carts.length > 0" :to="{ name : 'frontend.checkout.checkout' }"
                                     class="co-place max-lg:hidden mt-4">
                            {{ $t('button.process_to_checkout') }}
                        </router-link>
                    </template>
                </SummeryComponent>
            </div>
        </div>
    </div>

    <div v-if="carts.length > 0" class="co-bar">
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
    data() {
        return {
            // Which row's stepper is popping, by index.
            bumped: null,
            bumpTimer: null,
        }
    },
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
    // The cart is kept in localStorage, so these lines can be days old. Read
    // them back from the shop before the shopper walks into checkout with a
    // price the server will refuse.
    mounted() {
        this.$store.dispatch('frontendCart/sync').then().catch();
    },
    beforeUnmount() {
        clearTimeout(this.bumpTimer);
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
            this.stepQuantity(id, product, normalizeQuantity(normalizeQuantity(product.quantity) + 1, product));
        },
        quantityDecrement: function (id, product) {
            this.stepQuantity(id, product, normalizeQuantity(normalizeQuantity(product.quantity) - 1, product));
        },
        /**
         * Saves the row's new quantity and pops its stepper once if the number
         * really moved - at the shelf's limit it stays put, so nothing pops.
         */
        stepQuantity: function (id, product, quantity) {
            const moved = quantity !== Number(product.quantity);
            this.$store.dispatch('frontendCart/quantity', {id: id, status: quantity}).then().catch();
            if (moved) {
                this.popQuantity(id);
            }
        },
        popQuantity: function (id) {
            clearTimeout(this.bumpTimer);
            this.bumped = id;
            this.bumpTimer = setTimeout(() => {
                this.bumped = null;
            }, 220);
        },
        removeProduct: function (id) {
            this.$store.dispatch('frontendCart/remove', {id: id}).then().catch();
        }
    }
}
</script>
