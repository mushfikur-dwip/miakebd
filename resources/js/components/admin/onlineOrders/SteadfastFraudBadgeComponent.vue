<template>
    <!-- Customer risk: does this phone number usually take its parcels?
         Steadfast's record of it across every shop. -->
    <div class="flex flex-col items-start gap-1 whitespace-normal min-w-[150px] max-w-[230px]"
        v-if="courier && (courier.fraud || courier.can_check)">
        <template v-if="courier.fraud">
            <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold" :class="toneClass"
                data-test="risk-title">
                <i class="fa-solid" :class="icon" aria-hidden="true"></i>
                {{ $t('courier.risk_' + level) }}
            </span>
            <span class="text-xs leading-4 text-gray-600" data-test="risk-detail">{{ detail }}</span>
            <span v-if="courier.fraud.reports > 0"
                class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-semibold bg-red-600 text-white">
                <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                {{ $t('courier.fraud_reports', { count: courier.fraud.reports }) }}
            </span>
            <span class="text-[11px] text-gray-400" v-if="!loading">
                {{ checkedText }}
                <button type="button" v-if="courier.can_check" @click="$emit('check', true)"
                    class="ml-1 font-medium text-primary hover:underline">{{ $t('courier.check_again') }}</button>
            </span>
        </template>

        <span v-if="loading" class="inline-flex items-center gap-1.5 text-xs text-gray-500">
            <i class="fa-solid fa-circle-notch fa-spin" aria-hidden="true"></i>
            {{ $t('courier.checking_customer') }}
        </span>
        <template v-else-if="!courier.fraud">
            <template v-if="error">
                <span class="inline-flex items-center gap-1 text-xs font-medium text-red-600">
                    <i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>
                    {{ $t('courier.check_failed') }}
                </span>
                <span class="text-[11px] leading-4 text-gray-500">{{ error }}</span>
            </template>
            <button type="button" @click="$emit('check', false)" data-test="check-customer"
                class="inline-flex items-center gap-1.5 rounded border border-primary px-2 py-1 text-xs font-medium text-primary bg-white hover:bg-primary/5">
                <i class="fa-solid fa-user-shield" aria-hidden="true"></i>
                {{ error ? $t('courier.try_again') : $t('courier.check_customer') }}
            </button>
        </template>
    </div>
    <span v-else class="text-gray-400">-</span>
</template>

<script>
import { fraudIcon, fraudLevel, fraudPercent, fraudTone, hasCounts, timeAgo, TONE_CLASSES, volumeKey } from "../../../services/steadfastCourier";

export default {
    name: "SteadfastFraudBadgeComponent",
    props: {
        // The list row's `courier` block: { parcel, fraud, can_check }.
        courier: { type: Object, default: null },
        loading: { type: Boolean, default: false },
        error: { type: String, default: "" },
        // Date.now() of the page, ticking, for "checked 5 min ago".
        now: { type: Number, default: () => Date.now() },
    },
    emits: ["check"],
    computed: {
        level: function () {
            return fraudLevel(this.courier?.fraud);
        },
        toneClass: function () {
            return TONE_CLASSES[fraudTone(this.level)];
        },
        icon: function () {
            return fraudIcon(this.level);
        },
        // The one line under the title, in words.
        detail: function () {
            const fraud = this.courier?.fraud;
            if (!fraud) {
                return "";
            }
            if (this.level === 'new') {
                return this.$t('courier.detail_new');
            }
            if (this.level === 'waiting') {
                return this.$t('courier.detail_waiting');
            }
            if (hasCounts(fraud)) {
                return this.$t('courier.detail_counts', { delivered: fraud.delivered, returned: fraud.cancelled, percent: fraudPercent(fraud) });
            }
            const volume = volumeKey(fraud.volume_band);
            return this.$t('courier.detail_ratio', { percent: fraudPercent(fraud) }) + (volume ? ' · ' + this.$t(volume) : '');
        },
        checkedText: function () {
            const ago = timeAgo(this.courier?.fraud?.checked_iso, this.now);
            return ago ? this.$t('courier.checked', { when: this.$t(ago[0], ago[1]) }) : '';
        },
    },
}
</script>
