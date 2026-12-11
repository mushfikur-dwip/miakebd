<template>
    <!-- Steadfast delivery: where the order's parcel is now, in words. It
         updates by itself (webhook, the list's own check, every 10 minutes). -->
    <div class="flex flex-col items-start gap-1 whitespace-normal min-w-[160px] max-w-[240px]" v-if="parcel">
        <!-- At Steadfast. -->
        <template v-if="booked">
            <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold" :class="toneClass"
                data-test="delivery-title">
                <i class="fa-solid" :class="icon" aria-hidden="true"></i>
                {{ statusLabel }}
            </span>
            <span v-if="parcel.tracking_message" class="text-xs leading-4 text-gray-600" data-test="tracking-message">
                “{{ parcel.tracking_message }}”
            </span>
            <a v-if="parcel.consignment_id && parcel.tracking_url" :href="parcel.tracking_url" target="_blank"
                rel="noopener" class="inline-flex items-center gap-1 text-[11px] text-primary hover:underline" dir="ltr">
                {{ $t('courier.track', { id: parcel.consignment_id }) }}
                <i class="fa-solid fa-arrow-up-right-from-square text-[9px]" aria-hidden="true"></i>
            </a>
            <span class="text-[11px] text-gray-400">
                <template v-if="refreshing">
                    <i class="fa-solid fa-circle-notch fa-spin" aria-hidden="true"></i> {{ $t('courier.updating') }}
                </template>
                <template v-else>
                    {{ updatedText }}
                    <button type="button" v-if="parcel.can_refresh" @click="$emit('refresh')"
                        class="ml-1 font-medium text-primary hover:underline">{{ $t('courier.check_now') }}</button>
                </template>
            </span>
        </template>

        <!-- Being sent right now. -->
        <span v-else-if="parcel.status === 'sending'" class="inline-flex items-center gap-1.5 text-xs text-gray-500">
            <i class="fa-solid fa-circle-notch fa-spin" aria-hidden="true"></i>
            {{ $t('courier.sending') }}
        </span>

        <!-- Steadfast refused it. -->
        <template v-else-if="parcel.status === 'failed'">
            <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold bg-red-100 text-red-700">
                <i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>
                {{ $t('courier.not_accepted') }}
            </span>
            <span v-if="parcel.error" class="text-[11px] leading-4 text-gray-500">{{ parcel.error }}</span>
        </template>

        <!-- Never sent. -->
        <span v-else-if="parcel.can_send" class="text-xs text-gray-500">{{ $t('courier.not_sent') }}</span>
        <span v-else-if="waitingForAccept" class="text-xs text-gray-400">{{ $t('courier.sent_on_accept') }}</span>
        <span v-else class="text-gray-400">-</span>

        <button type="button" v-if="parcel.can_send" @click="$emit('send')" :disabled="sending" data-test="send"
            class="inline-flex items-center gap-1.5 rounded px-2 py-1 text-xs font-medium text-white bg-primary disabled:opacity-60">
            <i class="fa-solid" :class="sending ? 'fa-circle-notch fa-spin' : 'fa-paper-plane'" aria-hidden="true"></i>
            {{ parcel.status === 'failed' ? $t('courier.try_again') : $t('courier.send') }}
        </button>

        <span v-if="parcel.cancel_notice" data-test="cancel-notice"
            class="rounded px-2 py-1 text-[11px] font-medium leading-4 text-red-700 bg-red-50">
            {{ $t('courier.cancel_there_too') }}
        </span>
    </div>
    <span v-else class="text-gray-400">-</span>
</template>

<script>
import orderStatusEnum from "../../../enums/modules/orderStatusEnum";
import { deliveryIcon, deliveryStatusKey, deliveryTone, humanize, timeAgo, TONE_CLASSES } from "../../../services/steadfastCourier";

export default {
    name: "SteadfastParcelCellComponent",
    props: {
        // The `parcel` part of the row's `courier` block (SteadfastCourier::summary).
        parcel: { type: Object, default: null },
        // The order's own status: a pending order is sent when it is accepted.
        orderStatus: { type: Number, default: null },
        refreshing: { type: Boolean, default: false },
        sending: { type: Boolean, default: false },
        // Date.now() of the page, ticking, for "updated 5 min ago".
        now: { type: Number, default: () => Date.now() },
    },
    emits: ["refresh", "send"],
    computed: {
        booked: function () {
            return ['booked', 'exists'].includes(this.parcel?.status);
        },
        statusLabel: function () {
            const status = this.parcel?.delivery_status;
            const key = deliveryStatusKey(status);
            return key ? this.$t(key) : humanize(status);
        },
        toneClass: function () {
            return TONE_CLASSES[deliveryTone(this.parcel?.delivery_status)];
        },
        icon: function () {
            return deliveryIcon(this.parcel?.delivery_status);
        },
        updatedText: function () {
            const ago = timeAgo(this.parcel?.status_checked_iso, this.now);
            return ago ? this.$t('courier.updated', { when: this.$t(ago[0], ago[1]) }) : '';
        },
        waitingForAccept: function () {
            return this.parcel?.status === 'none' && this.orderStatus === orderStatusEnum.PENDING;
        },
    },
}
</script>
