<template>
    <!-- The backdrop fades and the panel slides, each on its own property and
         on the shared motion tokens: `transition-all` for 500 ms made every
         add-to-cart wait half a second before the lines could be read, and had
         the browser watch every animatable property of a full-height panel.
         `invisible` stays a discrete change (.canvas-active flips it), so the
         drawer is interactive the moment it opens. -->
    <aside id="cart-canvas" @click="closeBackdrop" class="fixed inset-0 z-30 bg-black/50 transition-opacity duration-ui ease-out-soft invisible opacity-0">
        <div
            class="w-full max-w-md h-dvh overflow-x-hidden overflow-y-auto bg-white transition-transform duration-panel ease-out-soft ms-auto ltr:translate-x-full rtl:-translate-x-full">
            <!-- Contents only from the first open, or once the page is idle after loading: see lazyPanel. -->
            <template v-if="panelReady">
                <div class="py-5 flex items-center justify-between px-4 border-b border-slate-100">
                    <h3 class="text-[22px] font-bold capitalize">{{ $t('label.shopping_cart') }}</h3>
                    <button type="button" class="lab-line-circle-cross text-lg text-danger w-10 h-10 -m-2.5 inline-flex items-center justify-center rounded-full" aria-label="Close"
                        @click.prevent="closeCanvas('cart-canvas')"></button>
                </div>

                <div v-if="carts.length === 0" class="h-[calc(100vh_-_218px)] flex flex-col items-center justify-center">
                    <img class="w-52 h-auto art-float" :src="setting.image_cart" alt="empty" width="420" height="420">
                    <p class="text-sm">{{ $t('message.empty_cart') }}</p>
                    <!-- The drawer is what the phone bottom bar opens, and it
                         was a dead end; the cart page already has this link. -->
                    <router-link :to="{ name: 'frontend.product' }" v-on:click="closeCanvas('cart-canvas')"
                                 class="mt-5 h-11 px-6 inline-flex items-center rounded-full bg-primary text-white text-sm font-bold transition-all duration-300 hover:bg-primary-dark">
                        {{ $t('button.continue_shopping') }}
                    </router-link>
                </div>

                <ul v-if="carts.length > 0" class="px-4 pt-4 pb-10 sm:pb-4 sm:h-[calc(100vh_-_218px)] sm:overflow-y-auto">
                    <li v-for="(cart, index) in carts"
                        class="flex items-start gap-3 pb-4 mb-4 border-b last:mb-0 last:pb-0 last:border-none border-gray-100">
                        <!-- Back to the product. Lines persisted before the
                             slug was kept carry none and stay plain. -->
                        <router-link v-if="cart.slug" :to="{ name: 'frontend.product.details', params: { slug: cart.slug } }"
                                     v-on:click="closeCanvas('cart-canvas')" class="flex-shrink-0">
                            <img :src="cart.image" alt="products" class="w-28 rounded-lg" />
                        </router-link>
                        <img v-else :src="cart.image" alt="products" class="w-28 rounded-lg flex-shrink-0" />

                        <div class="relative w-full overflow-hidden">
                            <h4 class="font-semibold capitalize whitespace-nowrap overflow-hidden text-ellipsis mb-1">
                                <router-link v-if="cart.slug" :to="{ name: 'frontend.product.details', params: { slug: cart.slug } }"
                                             v-on:click="closeCanvas('cart-canvas')">
                                    {{ cart.name }}
                                </router-link>
                                <template v-else>{{ cart.name }}</template>
                            </h4>
                            <div v-if="cart.variation_id > 0" class="flex flex-wrap mb-2">
                                <span class="text-xs capitalize inline-flex items-center">{{ cart.variation_names }}</span>
                            </div>
                            <div class="flex flex-wrap gap-3 mb-3">
                                <span class="font-semibold font-sans">{{ currencyFormat(cart.price,
                                    setting.site_digit_after_decimal_point,
                                    setting.site_default_currency_symbol, setting.site_currency_position) }}</span>
                                <del v-if="cart.discount > 0" class="font-semibold font-sans text-[#FF6262]">
                                    {{ currencyFormat(cart.old_price, setting.site_digit_after_decimal_point,
                                        setting.site_default_currency_symbol, setting.site_currency_position) }}
                                </del>
                            </div>

                            <div class="flex items-start justify-between gap-3">
                                <div class="flex items-center gap-1 w-28 p-1 rounded-full bg-cream">
                                    <button @click.prevent="quantityDecrement(index, cart)" type="button"
                                        :class="cart.quantity === 1 ? 'cursor-not-allowed' : ''"
                                        aria-label="-" class="lab-fill-circle-minus w-8 h-8 shrink-0 inline-flex items-center justify-center rounded-full text-lg leading-none transition-all duration-300 hover:text-primary"></button>
                                    <input v-on:keypress="onlyNumber($event)" v-on:keyup="quantityUp(index, cart, $event)" v-on:blur="quantityUp(index, cart, $event)"
                                        type="number" min="1" step="1" :value="cart.quantity" :aria-label="$t('label.quantity')"
                                        class="text-center w-full min-w-0 h-8 text-sm font-medium bg-transparent">
                                    <button
                                        :class="quantityAtLimit(cart) ? 'cursor-not-allowed' : ''"
                                        @click.prevent="quantityIncrement(index, cart)" type="button"
                                        aria-label="+" class="lab-fill-circle-plus w-8 h-8 shrink-0 inline-flex items-center justify-center rounded-full text-lg leading-none transition-all duration-300 hover:text-primary"></button>
                                </div>
                                <button @click.prevent="removeProduct(index)"
                                    class="flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-[#FFF4F4] text-[#E93C3C] transition-all duration-300 hover:bg-[#E93C3C] hover:text-white">
                                    <i class="lab-line-trash text-sm"></i>
                                    <span class="text-xs font-medium capitalize hidden sm:block">{{ $t('button.remove')
                                        }}</span>
                                </button>
                            </div>
                        </div>
                    </li>
                </ul>

                <div v-if="carts.length > 0" class="p-4 border-t border-gray-100">
                    <div class="flex items-center justify-between mb-4">
                        <h3 class="font-semibold capitalize">{{ $t('label.subtotal') }}</h3>
                        <h4 class="font-semibold capitalize font-sans">{{ currencyFormat(subtotal,
                            setting.site_digit_after_decimal_point,
                            setting.site_default_currency_symbol, setting.site_currency_position) }} </h4>
                    </div>
                    <router-link :to="{ name: 'frontend.checkout' }" v-on:click="closeCanvas('cart-canvas')"
                        class="text-center w-full mb-3 h-12 leading-12 px-12 font-semibold tracking-wide rounded-full whitespace-nowrap text-white bg-primary">
                        {{ $t('button.process_to_checkout') }}
                    </router-link>
                    <p class="pb-12 sm:pb-0 capitalize text-xs text-center font-medium">{{ $t('message.checkout_guide') }}
                    </p>
                </div>
            </template>
        </div>
    </aside>
</template>

<script>
import targetService from "../../../services/targetService";
import appService from "../../../services/appService";
import alertService from "../../../services/alertService";
import {useCanvas} from "../../../composables/canvas";
import { normalizeQuantity, quantityAtLimit } from "../../frontend/components/quantityControl";
import lazyPanel from "../../../composables/lazyPanel";

export default {
    name: "FrontendCartComponent",
    mixins: [lazyPanel],
    data() {
        return {}
    },
    setup() {
        const {closeCanvas, closeBackdrop} = useCanvas();

        return {
            closeCanvas,
            closeBackdrop
        }
    },
    computed: {
        setting: function () {
            return this.$store.getters['frontendSetting/lists'];
        },
        carts: function () {
            return this.$store.getters['frontendCart/lists'];
        },
        subtotal: function () {
            return this.$store.getters['frontendCart/subtotal'];
        },
        cartCoupon: function () {
            return this.$store.getters['frontendCart/coupon'];
        }

    },
    methods: {
        quantityAtLimit,
        hideTarget: function (id, cClass) {
            targetService.hideTarget(id, cClass);
        },
        onlyNumber: function (e) {
            return appService.onlyNumber(e);
        },
        currencyFormat(amount, decimal, currency, position) {
            return appService.currencyFormat(amount, decimal, currency, position);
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
            this.$store.dispatch('frontendCart/quantity', { id: id, status: quantity }).then().catch();
        },
        quantityIncrement: function (id, product) {
            const quantity = normalizeQuantity(normalizeQuantity(product.quantity) + 1, product);
            this.$store.dispatch('frontendCart/quantity', { id: id, status: quantity }).then().catch();
        },
        quantityDecrement: function (id, product) {
            const quantity = normalizeQuantity(normalizeQuantity(product.quantity) - 1, product);
            this.$store.dispatch('frontendCart/quantity', { id: id, status: quantity }).then().catch();
        },
        // The coupon is re-quoted for the smaller cart by the store (see
        // frontendCart linesChanged), and only dropped if it no longer applies.
        removeProduct: function (id) {
            this.$store.dispatch('frontendCart/remove', { id: id }).then().catch();
        }
    }
}
</script>
