<template>
    <!-- Shop notice, written and toggled from Settings → Site. Rendered above
         everything so it is read before any payment decision. -->
    <div v-if="checkoutNotice" class="checkout-notice col-12">
        <!-- Inline, because lab-line-info has no glyph in iconly.css: the shop's
             policy statement opened with an empty box right before payment. -->
        <svg class="flex-shrink-0" width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
            <path d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20Zm1 15h-2v-6h2v6Zm0-8h-2V7h2v2Z" />
        </svg>
        <p>{{ checkoutNotice }}</p>
    </div>

    <div class="row">
        <div class="col-12 lg:col-8">
            <div class="flex flex-col gap-4">
                <!-- A visitor who arrives without a session gets the one-step
                     guest form, and keeps it until it has moved them on to
                     payment: its button starts the session part-way through,
                     and swapping to the signed-in layout at that moment would
                     yank the form away mid-submit. -->
                <GuestGateComponent v-if="guestMode" />

                <template v-else>
                    <div class="co-card">
                        <div class="co-card-head">
                            <span class="co-card-icon" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                                     stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M1 3h13v13H1zM14 8h4l3 3v5h-7z" />
                                    <circle cx="5.5" cy="18.5" r="2.5" /><circle cx="18.5" cy="18.5" r="2.5" />
                                </svg>
                            </span>
                            <h3>{{ $t('label.delivery') }}</h3>
                        </div>

                        <div class="co-card-body">
                            <span class="co-group-label">{{ $t('message.select_delivery_method') }}</span>
                            <div class="co-opts">
                                <button type="button" class="co-opt"
                                        :class="orderType === orderTypeEnum.DELIVERY ? 'selected' : ''"
                                        @click.prevent="changeOrderType(orderTypeEnum.DELIVERY)">
                                    <span class="co-radio" aria-hidden="true"></span>
                                    <span class="co-opt-text">
                                        <b>{{ $t('label.delivery') }}</b>
                                        <span>{{ money(shippingCharge) }}</span>
                                    </span>
                                </button>

                                <button v-if="outlets.length > 0" type="button" class="co-opt"
                                        :class="orderType === orderTypeEnum.PICK_UP ? 'selected' : ''"
                                        @click.prevent="changeOrderType(orderTypeEnum.PICK_UP)">
                                    <span class="co-radio" aria-hidden="true"></span>
                                    <span class="co-opt-text">
                                        <b>{{ $t('label.pick_up') }}</b>
                                        <span>{{ $t('label.store_location') }}</span>
                                    </span>
                                </button>
                            </div>

                            <p v-if="orderType === orderTypeEnum.DELIVERY" class="co-selbar">
                                {{ $t('message.shipping_charge_from_address') }}
                            </p>

                            <template v-if="orderType === orderTypeEnum.PICK_UP && outlets.length > 0">
                                <span class="co-group-label mt-4">{{ $t('label.store_location') }}</span>
                                <div class="co-opts">
                                    <button v-for="outlet in outlets" :key="outlet.id" type="button"
                                            class="co-opt"
                                            :class="modelOutlet && modelOutlet.id === outlet.id ? 'selected' : ''"
                                            @click.prevent="outletAddress(outlet)">
                                        <span class="co-radio" aria-hidden="true"></span>
                                        <span class="co-opt-text">
                                            <b>{{ outlet.name }}</b>
                                            <span>{{ outlet.address }}, {{ outlet.state }} {{ outlet.zip_code }}</span>
                                        </span>
                                    </button>
                                </div>
                            </template>
                        </div>
                    </div>

                    <AddressComponent v-if="orderType === orderTypeEnum.DELIVERY" :slug="'shipping'"
                                      :title="$t('label.shipping_address')" :show="true" :selectedAddress="getShippingAddress"
                                      :method="shippingAddress"/>

                    <label v-if="orderType === orderTypeEnum.DELIVERY" for="shipping-and-billing-is-same"
                           class="flex items-start gap-3 cursor-pointer">
                        <input checked="checked" :value="shippingAndBillingCheck" @click="checkBillingCheckBox($event)"
                               type="checkbox" id="shipping-and-billing-is-same" class="cs-custom-checkbox">
                        <span class="font-medium leading-tight">{{
                                $t('message.save_shipping_address_as_a_billing_address')
                            }}</span>
                    </label>

                    <AddressComponent v-if="orderType === orderTypeEnum.DELIVERY" :slug="'billing'"
                                      :title="$t('label.billing_address')" :show="billingStatus"
                                      :selectedAddress="getBillingAddress" :method="billingAddress"/>
                </template>
            </div>
        </div>

        <div class="col-12 lg:col-4">
            <div class="co-sticky">
                <SummeryComponent>
                    <template #promo>
                        <!-- Also while the guest form is on screen: the panel
                             holds the code and says it applies once the
                             account exists. -->
                        <ExtraComponent />
                    </template>

                    <template #action>
                        <!-- Desktop keeps the action in the card; on a phone it
                             lives in the bar pinned to the bottom instead. -->
                        <div v-if="!guestMode" class="max-lg:hidden mt-4">
                            <button type="button" class="co-place" @click.prevent="selectAddress">
                                {{ $t('button.save_and_pay') }}
                            </button>
                            <router-link :to="{ name: 'frontend.checkout.cartList' }"
                                         class="co-back">
                                {{ $t('button.back_to_cart') }}
                            </router-link>
                        </div>
                    </template>
                </SummeryComponent>
            </div>
        </div>
    </div>

    <div v-if="!guestMode" class="co-bar">
        <div class="co-bar-total">
            <span>{{ $t('label.total') }}</span>
            <b>{{ money(total) }}</b>
        </div>
        <button type="button" @click.prevent="selectAddress">{{ $t('button.save_and_pay') }}</button>
    </div>
</template>

<script>
import orderTypeEnum from "../../../../enums/modules/orderTypeEnum";
import AddressComponent from "./AddressComponent.vue";
import GuestGateComponent from "./GuestGateComponent.vue";
import SummeryComponent from "../SummeryComponent.vue";
import ExtraComponent from "../ExtraComponent.vue";
import router from "../../../../router";
import alertService from "../../../../services/alertService";
import appService from "../../../../services/appService";
import checkoutLead from "../../../../services/checkoutLead";
import statusEnum from "../../../../enums/modules/statusEnum";
import activityEnum from "../../../../enums/modules/activityEnum";
import pixelService from "../../../../services/pixelService";
import { thanasOf } from "../../../../data/bdThanas";


export default {
    name: "CheckoutComponent",
    components: {ExtraComponent, SummeryComponent, AddressComponent, GuestGateComponent},
    data() {
        return {
            enums : {
                statusEnum: statusEnum,
                activityEnum: activityEnum
            },
            orderTypeEnum: orderTypeEnum,
            // Fixed at arrival, not tied to authStatus: see the template.
            guestMode: !this.$store.getters.authStatus,
            shippingAndBillingCheck: true,
            billingStatus: false
        }
    },
    computed: {
        authStatus: function () {
            return this.$store.getters.authStatus;
        },
        profile: function () {
            return this.$store.getters.authInfo;
        },
        setting: function () {
            return this.$store.getters['frontendSetting/lists'];
        },
        // Hidden when the admin switches it off OR leaves the text empty, so
        // clearing the box is enough — no need to also flip the toggle.
        checkoutNotice: function () {
            const setting = this.setting || {};

            if (parseInt(setting.site_checkout_notice_status, 10) === this.enums.activityEnum.DISABLE) {
                return null;
            }

            const text = (setting.site_checkout_notice || '').trim();

            return text !== '' ? text : null;
        },
        orderType: function () {
            return this.$store.getters['frontendCart/orderType'];
        },
        getShippingAddress: function () {
            return this.$store.getters['frontendCart/shippingAddress'];
        },
        getBillingAddress: function () {
            return this.$store.getters['frontendCart/billingAddress'];
        },
        // Read from the store rather than a local copy, so the selected outlet
        // survives a step back and forward.
        modelOutlet: function () {
            return this.$store.getters['frontendCart/outletAddress'];
        },
        outlets: function () {
            return this.$store.getters['frontendOutlet/lists'];
        },
        shippingCharge: function () {
            return this.$store.getters['frontendCart/shippingCharge'];
        },
        total: function () {
            return this.$store.getters['frontendCart/total'];
        }
    },
    mounted() {
        this.loadCheckoutData();

        // The step most shoppers abandon on, so this is where "started
        // checkout but did not buy" has to begin - it used to wait for the
        // payment step, and everyone who left at the address form was lost.
        pixelService.initiateCheckoutOnce(this.$store.getters['frontendCart/lists'] || [], this.total);
    },
    watch: {
        // Not while the guest form is on screen: its session starts part-way
        // through its own submit, and an address list fetched at that moment
        // predates the address it is about to save — syncAddresses would then
        // clear the very address the form had just selected.
        authStatus: function (value) {
            if (!value) {
                this.guestMode = true;
            } else if (!this.guestMode) {
                this.loadCheckoutData();
            }
        }
    },
    methods: {
        money(amount) {
            const setting = this.setting || {};

            return appService.currencyFormat(
                amount,
                setting.site_digit_after_decimal_point,
                setting.site_default_currency_symbol,
                setting.site_currency_position
            );
        },
        // No full-screen spinner: nothing here blocks the page. The address card
        // shows its own placeholder until its list arrives, and the pick-up
        // option appears when the outlets do.
        loadCheckoutData: function () {
            // Skipped for anonymous visitors — the guest form loads the one
            // list it needs itself.
            if (!this.authStatus) {
                return;
            }

            // The shipping charge is worked out from the district's order
            // area, and an address picked before this list arrived was priced
            // at the default. The server recomputes the total and refuses an
            // order that disagrees, so re-price once the areas are in.
            this.$store.dispatch('frontendOrderArea/lists').then(() => {
                if (this.getShippingAddress && this.getShippingAddress.id) {
                    this.$store.dispatch('frontendCart/shippingAddress', this.getShippingAddress).then().catch();
                }
            }).catch(() => {});

            this.$store.dispatch('frontendOutlet/lists', {
                status : this.enums.statusEnum.ACTIVE
            }).then().catch(() => {});

            // Loaded once here rather than by each address card: the shipping
            // and billing cards used to fetch the same list twice.
            this.$store.dispatch('frontendAddress/lists', {
                search: { paginate: 0, order_column: 'id', order_type: 'desc' }
            }).then(() => {
                this.syncAddresses();
            }).catch(() => {});
        },
        // The cart is persisted to localStorage, so the address chosen for an
        // earlier order survives into the next one — and every guest checkout
        // creates a fresh user row, so that id then belongs to somebody else.
        // OrderRequest requires shipping_id/billing_id and the order is
        // refused, which is why a second order could never be placed. Drop any
        // address that is not in this customer's own list, then pick their
        // newest one so a returning customer has nothing to click.
        syncAddresses: function () {
            const addresses = this.$store.getters['frontendAddress/lists'] || [];
            const owns = (address) => !!address && !!address.id && addresses.some(item => item.id === address.id);

            let shipping = this.getShippingAddress;

            if (!owns(shipping)) {
                shipping = addresses.length > 0 ? addresses[0] : {};
                this.shippingAddress(shipping);
            }

            if (!owns(this.getBillingAddress)) {
                this.$store.dispatch('frontendCart/billingAddress', this.shippingAndBillingCheck ? shipping : {}).then().catch();
            }

            // A signed-in shopper who chose or already had an address but
            // never reaches payment - never reached while the guest form is
            // on screen, since it is only on from here on (the watch above).
            // Name and phone come from the profile only, never the address:
            // on a shared device the persisted cart's address can still be
            // whoever used this browser before.
            const profile = this.profile || {};

            if (profile.phone) {
                const cartItems = this.$store.getters['frontendCart/lists'] || [];

                // An empty basket here means this browser's order already
                // went through (only a placed order clears the cart) and
                // this is a stray revisit - e.g. Back to checkout. Capturing
                // now would open a brand new, never-ordered-looking row
                // right after a real purchase - see the capture-after-order
                // finding. Nothing worth saving for an empty basket anyway.
                if (cartItems.length === 0) {
                    return;
                }

                // AddressResource carries user_id - without this check, an
                // address left behind by whoever used this browser before
                // (it is only dropped above when its id is not in THIS
                // profile's address list, which an anonymous read cannot do)
                // would be sent as if it were this profile's own.
                const address = shipping || {};
                const addressIsProfiles = !!address.user_id && String(address.user_id) === String(profile.id);

                // Wrapped in its own try/catch so a synchronous throw while
                // building this payload can never escape syncAddresses().
                try {
                    checkoutLead.capture({
                        step: 2,
                        name: profile.name || '',
                        phone: profile.phone,
                        state: addressIsProfiles ? (address.state || '') : '',
                        city: addressIsProfiles ? (address.city || '') : '',
                        address: addressIsProfiles ? (address.address || '') : '',
                        ...checkoutLead.fromCart(cartItems, this.total),
                    }, { owner: profile.id ? String(profile.id) : checkoutLead.anonOwner() });
                } catch (e) {
                    // ignore - a dropped lead is cheaper than a broken checkout
                }
            }
        },
        changeOrderType: function (e) {
            this.$store.dispatch('frontendCart/updateOrderType', e)
        },
        shippingAddress: function (e) {
            this.$store.dispatch('frontendCart/shippingAddress', e).then().catch();
            if (this.shippingAndBillingCheck) {
                this.$store.dispatch('frontendCart/billingAddress', e).then().catch();
            }
        },
        billingAddress: function (e) {
            this.$store.dispatch('frontendCart/billingAddress', e).then().catch();
        },
        outletAddress: function(outlet) {
            this.$store.dispatch('frontendCart/outletAddress', outlet).then().catch();
        },
        checkBillingCheckBox: function (e) {
            if (e.target.checked) {
                this.billingStatus           = false;
                this.shippingAndBillingCheck = true;
                this.$store.dispatch('frontendCart/billingAddress', this.getShippingAddress).then().catch();
            } else {
                this.billingStatus           = true;
                this.shippingAndBillingCheck = false;
            }
        },
        selectAddress: function () {
            if (this.orderType === orderTypeEnum.DELIVERY) {
                if (!(this.getShippingAddress || {}).id || !(this.getBillingAddress || {}).id) {
                    alertService.error(this.$t("message.save_your_address"));

                    const card = document.querySelector('.co-address');
                    if (card) {
                        card.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    }
                    return;
                }

                // The courier sorts parcels by thana. An address saved before
                // the thana box existed has none: its form is opened to add it.
                const shipping = this.getShippingAddress;
                const thanas = thanasOf(shipping.state);
                if (thanas.length > 0 && !thanas.includes(shipping.city)) {
                    alertService.error(this.$t("message.thana_missing"));

                    const card = document.querySelector('.co-address');
                    if (card) {
                        card.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        const edit = card.querySelector('.address-action');
                        if (edit) {
                            edit.click();
                        }
                    }
                    return;
                }
            } else if (Object.keys(this.modelOutlet || {}).length === 0) {
                // Pick-up without an outlet reaches the order endpoint as
                // outlet_id 0, which it rejects — catch it here instead.
                alertService.error(this.$t("message.select_a_store_location"));
                return;
            }

            router.push({name: "frontend.checkout.payment"});
        }
    }
}
</script>


<style scoped>
/* Shop notice above checkout. Mint ground so it reads as information, not an
   error — it is a standing policy statement, not something the customer did. */
.checkout-notice {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 13px 16px;
    margin-bottom: 20px;
    border-radius: 12px;
    background: #E9F6F1;
    border: 1px solid #C9E9DC;
    color: #1B5E43;
}

.checkout-notice svg {
    margin-top: 2px;
}

.checkout-notice p {
    margin: 0;
    font-size: 13.5px;
    line-height: 1.6;
}

@media (min-width: 640px) {
    .checkout-notice p {
        font-size: 14px;
    }
}

.co-back {
    display: block;
    margin-top: 12px;
    font-size: 12.5px;
    font-weight: 600;
    text-align: center;
    color: rgb(var(--text));
}

.co-back:hover {
    color: rgb(var(--primary));
    text-decoration: underline;
}
</style>
