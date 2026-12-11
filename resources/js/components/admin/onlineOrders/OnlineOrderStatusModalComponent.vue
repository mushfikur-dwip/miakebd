<template>
    <!-- Reject (a pending order) or Cancel (an accepted one), with the reason
         the customer is told. One box for the list and the order page. -->
    <div :id="modalId" class="modal" :class="{ active: open }" @click.self="close">
        <div class="modal-dialog">
            <div class="modal-header">
                <h3 class="modal-title">{{ title }}</h3>
                <button type="button" class="fa-solid fa-xmark text-xl text-slate-400 hover:text-red-500"
                    :aria-label="$t('button.close')" @click.prevent="close"></button>
            </div>
            <div class="modal-body">
                <form @submit.prevent="submit" class="w-full block">
                    <div class="form-row">
                        <div class="form-col-12" v-if="parcelBooked">
                            <p class="flex items-start gap-2 rounded p-3 text-sm bg-amber-50 text-amber-800">
                                <i class="fa-solid fa-triangle-exclamation mt-0.5" aria-hidden="true"></i>
                                <span>{{ $t('online_order_actions.parcel_warning', { id: consignment }) }}</span>
                            </p>
                        </div>
                        <div class="form-col-12">
                            <label :for="modalId + '-reason'" class="db-field-title required">
                                {{ $t("label.reason") }}
                            </label>
                            <input v-model="reason" :class="error ? 'invalid' : ''" type="text" :id="modalId + '-reason'"
                                maxlength="700" class="db-field-control" ref="reason" />
                            <small class="db-field-alert" v-if="error">{{ error }}</small>
                        </div>
                        <div class="form-col-12">
                            <div class="modal-btns">
                                <button type="button" class="modal-btn-outline" @click.prevent="close">
                                    <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                                    <span>{{ $t("button.close") }}</span>
                                </button>
                                <button type="submit" class="db-btn py-2 text-white bg-[#FB4E4E]" :disabled="saving">
                                    <i class="fa-solid" :class="saving ? 'fa-circle-notch fa-spin' : (isCancel ? 'fa-ban' : 'fa-xmark')" aria-hidden="true"></i>
                                    <span>{{ isCancel ? $t('online_order_actions.cancel_order') : $t('online_order_actions.reject_order') }}</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>

<script>
import orderStatusEnum from "../../../enums/modules/orderStatusEnum";

export default {
    name: "OnlineOrderStatusModalComponent",
    props: {
        modalId: { type: String, default: "orderStatusModal" },
    },
    emits: ["done"],
    data() {
        return {
            open: false,
            saving: false,
            order: null,
            status: null,
            // The Steadfast parcel, when the order has one: { status, consignment_id }.
            parcel: null,
            reason: "",
            error: "",
        };
    },
    computed: {
        isCancel: function () {
            return this.status === orderStatusEnum.CANCELED;
        },
        title: function () {
            const serial = this.order?.order_serial_no ?? "";
            return this.isCancel
                ? this.$t('online_order_actions.cancel_title', { id: serial })
                : this.$t('online_order_actions.reject_title', { id: serial });
        },
        parcelBooked: function () {
            return this.isCancel && ['booked', 'exists'].includes(this.parcel?.status);
        },
        consignment: function () {
            return this.parcel?.consignment_id || "-";
        },
    },
    methods: {
        // order: { id, order_serial_no }; status: REJECTED or CANCELED;
        // parcel: the order's Steadfast parcel summary, if any.
        show: function (order, status, parcel = null) {
            this.order = order;
            this.status = status;
            this.parcel = parcel;
            this.reason = "";
            this.error = "";
            this.saving = false;
            this.open = true;
            document.body.style.overflowY = "hidden";
            this.$nextTick(() => this.$refs.reason?.focus?.());
        },
        close: function () {
            if (this.saving) {
                return;
            }
            this.open = false;
            this.error = "";
            document.body.style.overflowY = "auto";
        },
        submit: function () {
            if (this.saving || !this.order) {
                return;
            }
            if (!this.reason.trim()) {
                this.error = this.$t('online_order_actions.reason_required');
                return;
            }
            this.saving = true;
            this.error = "";
            return this.$store.dispatch("onlineOrder/changeStatus", {
                id: this.order.id,
                status: this.status,
                reason: this.reason.trim(),
            }).then((res) => {
                this.saving = false;
                this.close();
                this.$emit("done", { order: res.data.data, status: this.status });
            }).catch((err) => {
                this.saving = false;
                const errors = err?.response?.data?.errors;
                this.error = (errors?.reason && errors.reason[0]) || err?.response?.data?.message || this.$t('online_order_actions.failed');
            });
        },
    },
}
</script>
