<template>
    <div class="fixed inset-0 z-50 p-3 w-screen h-dvh overflow-y-auto bg-black/50 transition-all duration-300 modal-active"
        @click.self="close">
        <div class="w-full rounded-xl mx-auto bg-white transition-all duration-300 max-w-md mt-16">
            <div class="flex items-center justify-between gap-2 py-4 px-4 border-b border-slate-100">
                <div>
                    <h3 class="text-lg font-bold capitalize">{{ title }}</h3>
                    <p class="text-xs text-gray-500">{{ $t('label.current_available_balance') }}: <b>{{ balance }}</b></p>
                </div>
                <button type="button" @click="close" class="lab-line-circle-cross text-lg text-danger" :aria-label="$t('button.cancel')"></button>
            </div>

            <form @submit.prevent="submit" class="d-block w-full p-4">
                <div class="form-col-12">
                    <label for="walletAmount" class="db-field-title required">{{ $t('label.amount') }}</label>
                    <input v-model="form.amount" :class="errors.amount ? 'invalid' : ''" id="walletAmount" type="number"
                        step="0.01" min="0.01" inputmode="decimal" class="db-field-control" :placeholder="$t('label.enter_amount')" />
                    <small class="db-field-alert" v-if="errors.amount">{{ errors.amount[0] }}</small>
                </div>

                <div class="form-col-12 mt-3">
                    <label for="walletNote" class="db-field-title required">{{ $t('label.note') }}</label>
                    <textarea v-model="form.note" :class="errors.note ? 'invalid' : ''" id="walletNote" rows="3" maxlength="500"
                        class="db-field-control !h-24" :placeholder="$t('label.enter_reason')"></textarea>
                    <small class="db-field-alert" v-if="errors.note">{{ errors.note[0] }}</small>
                </div>

                <small class="db-field-alert block mt-2" v-if="message">{{ message }}</small>

                <div class="modal-btns mt-6">
                    <button type="submit" class="modal-btn-fill" :class="{ '!border-[#FB4E4E] !bg-[#FB4E4E]': mode === 'deduct' }" :disabled="loading">
                        <i class="fa-solid" :class="mode === 'deduct' ? 'fa-circle-minus' : 'fa-circle-plus'"></i>
                        <span>{{ loading ? $t('label.loading') + '…' : title }}</span>
                    </button>
                    <button type="button" class="modal-btn-outline" @click="close">
                        <i class="fa-solid fa-circle-xmark"></i>
                        <span>{{ $t('button.cancel') }}</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</template>

<script>
import alertService from "../../../services/alertService";

/**
 * Money into or out of a customer's wallet by hand. One dialog for both: the
 * mode picks the title, the colour and the store action. The server keeps the
 * wallet at or above zero and answers in the shop's language; whatever it
 * says is shown here, under the fields or as the general line.
 */
export default {
    name: "WalletCreditModal",
    props: {
        customerId: { type: Number, required: true },
        // 'add' or 'deduct'
        mode: { type: String, default: 'add' },
        balance: { type: String, default: '' },
    },
    emits: ["close", "success"],
    data() {
        return {
            loading: false,
            message: "",
            form: { amount: '', note: '' },
            errors: {},
        };
    },
    computed: {
        title: function () {
            return this.mode === 'deduct' ? this.$t('button.deduct_credit') : this.$t('button.add_credit');
        },
    },
    methods: {
        close() {
            this.$emit('close');
        },
        submit() {
            this.loading = true;
            this.errors = {};
            this.message = "";

            const action = this.mode === 'deduct' ? 'customerWallet/deductCredit' : 'customerWallet/addCredit';
            this.$store.dispatch(action, { customerId: this.customerId, form: this.form }).then((res) => {
                this.loading = false;
                alertService.success(res.data.message);
                this.form = { amount: '', note: '' };
                this.$emit('success');
            }).catch((err) => {
                this.loading = false;
                // A lost connection has no response body; a refusal ("the
                // wallet does not hold that much") has a message but no fields.
                const data = err?.response?.data || {};
                if (data.errors) {
                    this.errors = data.errors;
                } else {
                    this.message = data.message || this.$t('message.something_wrong');
                }
            });
        },
    },
};
</script>
