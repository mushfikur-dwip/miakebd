<template>
    <LoadingComponent :props="loading" />

    <!-- Everyone sees the coupon box and the shop's codes, guests included:
         the ads promise a first-purchase code, and most of that traffic
         checks out as a guest. A code is USED only from an account (the
         shop's rule; the server refuses guests - limit_per_user counts user
         rows and every guest checkout is a new one). So a guest's Apply keeps
         the code, points at the one-click account panel below, and applies it
         the moment the account exists. -->
    <div class="co-extra">
        <h4>
            <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                <path d="M11.59 2H4a2 2 0 0 0-2 2v7.59a2 2 0 0 0 .59 1.41l8.41 8.41a2 2 0 0 0 2.83 0l7.17-7.17a2 2 0 0 0 0-2.83L13 2.59A2 2 0 0 0 11.59 2ZM7 8.5A1.5 1.5 0 1 1 8.5 7 1.5 1.5 0 0 1 7 8.5Z" />
            </svg>
            {{ $t('label.coupon_code') }}
        </h4>

        <!-- Shown before the input so the saving is visible without the
             customer having to remember what they typed. -->
        <div v-if="hasCoupon" class="co-applied">
            <div class="co-applied-text">
                <b>{{ $t('message.coupon_applied') }}</b>
                <span>{{ $t('message.you_saved', { amount: cartCoupon.currency_discount }) }}</span>
            </div>
            <button @click.prevent="destroyCoupon" type="button" class="co-applied-remove"
                    :aria-label="$t('button.remove')">
                <i class="lab-line-trash" aria-hidden="true"></i>
            </button>
        </div>

        <template v-else>
            <form class="co-cpn" @submit.prevent="applyCoupon" novalidate>
                <input v-model.trim="code" type="text" :class="couponError ? 'invalid' : ''"
                       :placeholder="$t('label.enter_coupon_code')" @input="couponError = ''" />
                <button type="submit">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"
                         stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="m5 12.5 4.5 4.5L19 7" />
                    </svg>
                    {{ $t('button.apply') }}
                </button>
            </form>
            <small class="db-field-alert" v-if="couponError">{{ couponError }}</small>
            <p v-else-if="needsAccount && pendingCode" class="co-cpn-note" role="status">
                {{ $t('message.coupon_after_account', { code: pendingCode }) }}
            </p>

            <div v-if="coupons.length > 0" class="co-coupons">
                <button v-for="coupon in coupons" :key="coupon.id" type="button"
                        @click.prevent="pickCoupon(coupon)" class="co-coupon">
                    <b>{{ coupon.code }}</b>
                    <span>{{ coupon.description }}</span>
                </button>
            </div>
        </template>
    </div>

    <GuestAccountComponent v-if="isGuest" ref="account" />
</template>

<script>
import alertService from "../../../services/alertService";
import LoadingComponent from "../components/LoadingComponent.vue";
import askEnum from "../../../enums/modules/askEnum";
import GuestAccountComponent from "./GuestAccountComponent.vue";
import couponHold from "../../../composables/couponHold";

export default {
    name: "ExtraComponent",
    components: { LoadingComponent, GuestAccountComponent },
    data() {
        return {
            loading: {
                isActive: false
            },
            code: null,
            couponError: "",
            // A guest's code, held until their account exists.
            pendingCode: null
        }
    },
    computed: {
        isGuest: function () {
            const user = this.$store.getters.authInfo;
            return !!user && parseInt(user.is_guest, 10) === askEnum.YES;
        },
        // Who cannot USE a code yet: a guest session, and also a visitor who
        // has no session at all (the cart and address steps used to hide the
        // whole panel from them, which is most of the ads' traffic).
        needsAccount: function () {
            return this.isGuest || !this.$store.getters.authStatus;
        },
        coupons: function () {
            return this.$store.getters['frontendCoupon/lists'];
        },
        cartCoupon: function () {
            return this.$store.getters['frontendCart/coupon'];
        },
        hasCoupon: function () {
            return Object.keys(this.cartCoupon || {}).length !== 0;
        },
        subtotal: function () {
            return this.$store.getters['frontendCart/subtotal'];
        }
    },
    mounted() {
        // A coupon left in localStorage from an earlier signed-in order would
        // show as applied to a guest, who cannot use it: PaymentComponent sends
        // no coupon_id for a guest, and the order would then carry a discount
        // with no coupon behind it and be refused. Dropped here.
        if (this.needsAccount && this.hasCoupon) {
            this.$store.dispatch("frontendCart/destroyCoupon").then().catch();
        }

        // A code typed on the step before: this panel is on both the cart and
        // the address step and is destroyed in between, so the code waits in
        // couponHold rather than in this component.
        if (this.needsAccount) {
            this.pendingCode = couponHold.held();
        }

        // The codes are public; guests see them too.
        this.loadCoupons();
    },
    watch: {
        // The account now exists (the one-click panel below, or the guest form
        // on the address step started a session): use the code they tried. A
        // watcher, not an event from the panel - the panel is removed in the
        // same update that turns them into a customer, and an unmounted
        // component's events are dropped.
        needsAccount: function (value, before) {
            if (before && !value && this.pendingCode) {
                this.code = this.pendingCode;
                this.pendingCode = null;
                couponHold.release();
                this.applyCoupon();
            }
        }
    },
    methods: {
        loadCoupons() {
            this.loading.isActive = true;
            this.$store.dispatch("frontendCoupon/lists", {}).then(() => {
                this.loading.isActive = false;
            }).catch(() => {
                this.loading.isActive = false;
            });
        },
        pickCoupon(coupon) {
            this.code = coupon.code;
            this.couponError = "";
            this.applyCoupon();
        },
        applyCoupon() {
            if (!this.code) {
                return;
            }

            // Coupons are used from an account. Keep the code, say so, and
            // bring the one-click account panel into view; the watcher above
            // applies the code once the account exists.
            if (this.needsAccount) {
                this.couponError = "";
                this.pendingCode = this.code;
                couponHold.hold(this.code);
                this.$nextTick(() => {
                    if (this.$refs.account) {
                        this.$refs.account.attention();
                    }
                });
                return;
            }

            this.loading.isActive = true;
            this.$store.dispatch('frontendCoupon/checking', {
                total: this.subtotal,
                code: this.code
            }).then(res => {
                this.couponError = "";
                couponHold.release();
                this.$store.dispatch("frontendCart/coupon", res.data.data);
                this.loading.isActive = false;
                alertService.success(this.$t('message.coupon_add'));
            }).catch((err) => {
                this.loading.isActive = false;
                // The endpoint reports "expired", "minimum not met" and the
                // rest as a plain message; without this the field just cleared.
                const data = err && err.response ? err.response.data : null;
                this.couponError = (data && data.message) || this.$t('message.something_went_wrong');
            });
        },
        destroyCoupon() {
            this.loading.isActive = true;
            this.$store.dispatch("frontendCart/destroyCoupon").then(() => {
                this.code = null;
                couponHold.release();
                this.loading.isActive = false;
                alertService.success(this.$t('message.coupon_delete'));
            }).catch(() => {
                this.loading.isActive = false;
                alertService.error(this.$t('message.something_went_wrong'));
            });
        }
    }
}
</script>

<style scoped>
/* A guest's Apply: the code waits for the account panel below. Information,
   not an error - nothing they did was wrong. */
.co-cpn-note {
    margin: 8px 0 0;
    padding: 8px 11px;
    border-radius: 9px;
    font-size: 12px;
    line-height: 1.5;
    color: rgb(var(--heading));
    background: #ffffff;
    border: 1px dashed rgb(var(--primary) / 0.35);
}

/* Applied coupon */
.co-applied {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 12px 14px;
    border-radius: 12px;
    background: #f0fbf4;
    border: 1px solid #c9e9d8;
}

.co-applied-text {
    flex: 1;
    min-width: 0;
}

.co-applied-text b {
    display: block;
    font-size: 13px;
    font-weight: 700;
    color: #1b5e43;
}

.co-applied-text span {
    display: block;
    font-size: 11.5px;
    color: #4b7c66;
}

.co-applied-remove {
    flex-shrink: 0;
    font-size: 16px;
    color: #e93c3c;
    transition: transform 0.2s ease;
}

.co-applied-remove:hover {
    transform: scale(1.12);
}

/* Ready-made codes the shop is running */
.co-coupons {
    display: flex;
    flex-wrap: wrap;
    gap: 7px;
    margin-top: 10px;
}

/* White, not --primary-slate: the panel behind them is now that same tint,
   so the chips had no edge to read against. */
.co-coupon {
    padding: 7px 12px;
    text-align: start;
    border-radius: 10px;
    border: 1px dashed rgb(var(--primary) / 0.3);
    background: #ffffff;
    transition: border-color 0.2s ease, transform 0.2s ease;
}

.co-coupon:hover {
    border-color: rgb(var(--primary));
    transform: translateY(-1px);
}

.co-coupon b {
    display: block;
    font-size: 12px;
    font-weight: 700;
}

.co-coupon span {
    display: block;
    max-width: 190px;
    overflow: hidden;
    font-size: 10.5px;
    line-height: 1.4;
    color: rgb(var(--text));
    text-overflow: ellipsis;
    white-space: nowrap;
}

@media (prefers-reduced-motion: reduce) {
    .co-applied-remove,
    .co-coupon {
        transition: none;
    }

    .co-applied-remove:hover,
    .co-coupon:hover {
        transform: none;
    }
}
</style>
