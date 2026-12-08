<template>
    <!-- A guest at checkout turns their session into a real account without
         leaving the page: one tap sends a code to the number they have just
         typed for delivery, and the code creates the account. This order, its
         address and any earlier guest orders on the number move into it, and
         a coupon code the guest tried in the box above is applied straight
         away (ExtraComponent) - coupons are used from an account.

         The code is not optional: the shop requires phone verification for
         every account (Settings -> Site), and an unverified upgrade would also
         hand out coupon accounts for any number anyone typed. It reuses the
         post-order claim endpoints (auth/guest/send-otp and auth/guest/claim). -->
    <div class="gacc" :class="pulse ? 'gacc--pulse' : ''" @animationend.self="pulse = false">
        <span class="gacc-icon flex-shrink-0" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                 stroke-linecap="round" stroke-linejoin="round">
                <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2" />
                <circle cx="9" cy="7" r="4" />
                <path d="M19 8v6M22 11h-6" />
            </svg>
        </span>

        <div class="flex-auto min-w-0">
            <template v-if="step === 'intro'">
                <b>{{ $t('label.create_account_one_click') }}</b>
                <p>{{ $t('message.guest_account_note') }}</p>

                <PolicyAgreeComponent v-model="agreed" @update:modelValue="error = null" />

                <div class="gacc-actions">
                    <button type="button" class="gacc-cta" :disabled="loading" @click="start">
                        <span v-if="loading" class="gacc-spin" aria-hidden="true"></span>
                        {{ loading ? $t('label.please_wait') : $t('button.create_my_account') }}
                    </button>
                    <router-link :to="{ name: 'auth.login' }" class="gacc-link">
                        {{ $t('label.sign_in') }}
                    </router-link>
                </div>
            </template>

            <form v-else class="block" @submit.prevent="claim" novalidate>
                <b>{{ $t('label.enter_the_code') }}</b>
                <p>
                    {{ $t('message.code_sent_to') }}
                    <span class="font-semibold text-heading" dir="ltr">{{ phoneText }}</span>
                </p>

                <div class="gacc-code">
                    <input ref="code" v-model="code" type="text" inputmode="numeric" autocomplete="one-time-code"
                           :maxlength="otpLength" :placeholder="'•'.repeat(otpLength)"
                           :aria-label="$t('label.enter_the_code')" :class="error ? 'invalid' : ''"
                           @input="onCode" />
                    <button type="submit" :disabled="loading || code.length !== otpLength">
                        <span v-if="loading" class="gacc-spin" aria-hidden="true"></span>
                        {{ $t('button.verify_and_create') }}
                    </button>
                </div>

                <div class="gacc-actions">
                    <button type="button" class="gacc-link" :disabled="countdown > 0 || loading" @click="sendOtp">
                        {{ $t('button.resend_code') + (countdown > 0 ? ' ' + formattedCountdown : '') }}
                    </button>
                    <button type="button" class="gacc-link" :disabled="loading" @click="cancel">
                        {{ $t('button.cancel') }}
                    </button>
                </div>
            </form>

            <small v-if="error" class="gacc-error">{{ error }}</small>
        </div>
    </div>
</template>

<script>
import alertService from "../../../services/alertService";
import phoneService from "../../../services/phoneService";
import PolicyAgreeComponent from "../components/PolicyAgreeComponent.vue";

// The real length is the otp_digit_limit setting, the one the server generates
// codes against; this is only for a settings list that has not arrived.
const OTP_FALLBACK_LENGTH = 4;
const RESEND_SECONDS = 45;

export default {
    name: "GuestAccountComponent",
    components: { PolicyAgreeComponent },
    data() {
        return {
            step: "intro",
            agreed: false,
            loading: false,
            error: null,
            code: "",
            countdown: 0,
            timer: null,
            // A short ring around the panel when a guest tries a coupon.
            pulse: false,
        };
    },
    computed: {
        user: function () {
            return this.$store.getters.authInfo || {};
        },
        phone: function () {
            return phoneService.local(this.user.phone);
        },
        countryCode: function () {
            return this.user.country_code || "+880";
        },
        phoneText: function () {
            return phoneService.display(this.phone, this.countryCode);
        },
        otpLength: function () {
            const setting = this.$store.getters["frontendSetting/lists"] || {};
            const limit = parseInt(setting.otp_digit_limit, 10);

            return limit > 0 ? limit : OTP_FALLBACK_LENGTH;
        },
        formattedCountdown: function () {
            const m = Math.floor(this.countdown / 60);
            const s = this.countdown % 60;

            return `${m}:${s < 10 ? "0" : ""}${s}`;
        },
    },
    beforeUnmount() {
        this.stopCountdown();
    },
    methods: {
        /** A guest pressed Apply on a coupon: show them where it gets used. */
        attention: function () {
            this.$el.scrollIntoView({ behavior: "smooth", block: "center" });
            this.pulse = false;
            this.$nextTick(() => {
                this.pulse = true;
            });
        },
        readError: function (err) {
            const data = err && err.response ? err.response.data : null;

            return (data && data.message) || this.$t("message.something_went_wrong");
        },
        start: function () {
            if (!this.agreed) {
                this.error = this.$t("message.agree_policies_required");
                return;
            }

            // A guest session always carries the number it was started with;
            // without one there is nothing to send a code to, and the sign-up
            // page asks for everything instead.
            if (!phoneService.isValid(this.phone)) {
                this.$router.push({ name: "auth.signup" });
                return;
            }

            this.sendOtp();
        },
        sendOtp: function () {
            if (this.loading || this.countdown > 0) {
                return;
            }

            this.loading = true;
            this.error = null;

            this.$store.dispatch("frontendGuest/sendOtp", {
                phone: this.phone,
                country_code: this.countryCode,
            }).then((res) => {
                this.loading = false;
                this.code = "";
                this.step = "code";
                this.startCountdown();
                this.$nextTick(() => this.$refs.code && this.$refs.code.focus());
                alertService.success(res.data.message, "bottom-center");
            }).catch((err) => {
                this.loading = false;
                this.error = this.readError(err);
            });
        },
        onCode: function () {
            this.error = null;
            this.code = phoneService.clean(this.code).slice(0, this.otpLength);

            // A code pasted or filled in from the SMS is sent at once.
            if (this.code.length === this.otpLength) {
                this.claim();
            }
        },
        claim: function () {
            if (this.loading || this.code.length !== this.otpLength) {
                return;
            }

            this.loading = true;
            this.error = null;

            this.$store.dispatch("frontendGuest/claim", {
                phone: this.phone,
                country_code: this.countryCode,
                token: this.code,
                name: this.user.name,
            }).then(() => {
                // The store now holds the account, so this panel is already
                // on its way out; ExtraComponent watches that change and
                // applies the coupon the guest tried.
                this.loading = false;
                this.stopCountdown();
                alertService.success(this.$t("message.guest_account_created"), "bottom-center");
            }).catch((err) => {
                this.loading = false;
                this.code = "";
                this.error = this.readError(err);
                this.$nextTick(() => this.$refs.code && this.$refs.code.focus());
            });
        },
        cancel: function () {
            this.stopCountdown();
            this.step = "intro";
            this.code = "";
            this.error = null;
        },
        startCountdown: function () {
            this.stopCountdown();
            this.countdown = RESEND_SECONDS;
            this.timer = window.setInterval(() => {
                this.countdown -= 1;
                if (this.countdown <= 0) {
                    this.stopCountdown();
                }
            }, 1000);
        },
        stopCountdown: function () {
            if (this.timer) {
                window.clearInterval(this.timer);
                this.timer = null;
            }
            this.countdown = 0;
        },
    },
};
</script>

<style scoped>
.gacc {
    display: flex;
    gap: 11px;
    align-items: flex-start;
    margin: 14px 0;
    padding: 14px;
    border-radius: 11px;
    background: linear-gradient(140deg, #ffffff, rgb(var(--primary) / 0.045));
    border: 1px solid rgb(var(--primary) / 0.16);
}

.gacc--pulse {
    animation: gacc-pulse 1.4s ease-out 2;
}

@keyframes gacc-pulse {
    0% {
        box-shadow: 0 0 0 0 rgb(var(--primary) / 0.45);
    }

    100% {
        box-shadow: 0 0 0 12px rgb(var(--primary) / 0);
    }
}

.gacc-icon {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 32px;
    height: 32px;
    border-radius: 9px;
    color: rgb(var(--primary));
    background: rgb(var(--primary) / 0.08);
}

.gacc-icon svg {
    width: 16px;
    height: 16px;
}

.gacc b {
    display: block;
    margin-bottom: 2px;
    font-size: 14px;
    font-weight: 700;
}

.gacc p {
    margin: 0;
    font-size: 12px;
    line-height: 1.55;
    color: rgb(var(--text));
}

.gacc :deep(.co-terms) {
    margin: 10px 0 0;
    line-height: 1.55;
}

.gacc-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px 16px;
    margin-top: 12px;
}

.gacc-cta {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    height: 38px;
    padding: 0 18px;
    border-radius: 99px;
    font-size: 13px;
    font-weight: 700;
    color: #ffffff;
    background: rgb(var(--primary));
    transition: filter 0.2s ease, transform 0.2s ease;
}

.gacc-cta:hover:not(:disabled) {
    filter: brightness(1.2);
    transform: translateY(-1px);
}

.gacc-cta:disabled {
    opacity: 0.7;
    cursor: wait;
}

.gacc-link {
    font-size: 12.5px;
    font-weight: 700;
    color: rgb(var(--primary));
}

.gacc-link:hover:not(:disabled) {
    text-decoration: underline;
}

.gacc-link:disabled {
    opacity: 0.55;
    cursor: not-allowed;
}

.gacc-code {
    display: flex;
    gap: 8px;
    margin-top: 10px;
}

.gacc-code input {
    flex: 1;
    min-width: 0;
    height: 44px;
    padding: 0 14px;
    font-size: 18px;
    font-weight: 700;
    letter-spacing: 0.3em;
    background: #ffffff;
    border: 1px solid rgb(var(--primary) / 0.2);
    border-radius: 10px;
}

.gacc-code input::placeholder {
    color: rgb(var(--line-strong));
}

.gacc-code input:focus {
    border-color: rgb(var(--primary) / 0.55);
    box-shadow: 0 0 0 3px rgb(var(--primary) / 0.07);
}

.gacc-code input.invalid {
    border-color: #e93c3c;
}

.gacc-code button {
    display: inline-flex;
    flex-shrink: 0;
    align-items: center;
    gap: 6px;
    height: 44px;
    padding: 0 14px;
    border-radius: 10px;
    font-size: 12.5px;
    font-weight: 700;
    color: #ffffff;
    background: rgb(var(--primary));
}

.gacc-code button:disabled {
    opacity: 0.6;
    cursor: not-allowed;
}

.gacc-error {
    display: block;
    margin-top: 8px;
    font-size: 12px;
    color: #e93c3c;
}

.gacc-spin {
    width: 14px;
    height: 14px;
    border-radius: 9999px;
    border: 2px solid rgb(255 255 255 / 0.35);
    border-top-color: #ffffff;
    animation: gacc-spin 0.7s linear infinite;
}

@keyframes gacc-spin {
    to {
        transform: rotate(360deg);
    }
}

@media (prefers-reduced-motion: reduce) {
    .gacc-cta {
        transition: none;
    }

    .gacc-cta:hover:not(:disabled) {
        transform: none;
    }

    .gacc-spin {
        animation: none;
    }

    /* No ring: a steady edge marks the panel instead. */
    .gacc--pulse {
        animation: none;
        border-color: rgb(var(--primary) / 0.6);
    }
}
</style>
