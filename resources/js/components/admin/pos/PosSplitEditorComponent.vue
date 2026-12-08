<template>
    <div class="pos-split">
        <p class="mb-3 text-xs text-gray-500">{{ $t('label.split_help') }}</p>

        <div class="space-y-2.5">
            <div v-for="method in methods" :key="method.value"
                class="pos-split-row rounded-lg border p-2.5 transition"
                :class="amountOf(method.value) > 0 ? 'border-primary/60 bg-primary/5' : 'border-[#D9DBE9] bg-white'">
                <div class="flex items-center gap-2">
                    <span class="w-14 shrink-0 text-sm font-medium text-heading">{{ method.label }}</span>
                    <input :value="rows[method.value].amount" @input="setAmount(method.value, $event.target.value)"
                        @focus="focusField(method.value, 'amount')" @keydown.enter.prevent="$emit('confirm')"
                        type="text" inputmode="decimal" autocomplete="off" :placeholder="$t('label.amount')"
                        :aria-label="method.label + ' ' + $t('label.amount')"
                        class="pos-split-amount h-10 w-full min-w-0 rounded-lg border px-3 text-base font-medium tabular-nums text-black"
                        :class="focused(method.value, 'amount') ? 'border-primary ring-2 ring-primary/30' : 'border-[#D9DBE9]'" />
                    <!-- Fills the row with whatever is still unallocated. -->
                    <button type="button" @click="fillRest(method.value)" :disabled="remaining <= 0"
                        class="pos-split-rest shrink-0 rounded-full border px-2.5 py-1.5 text-xs font-medium transition"
                        :class="remaining > 0 ? 'border-primary text-primary hover:bg-primary hover:text-white' : 'border-[#D9DBE9] text-gray-400 cursor-not-allowed'">
                        {{ $t('label.rest_amount') }}
                    </button>
                </div>
                <div v-if="method.noteLabel && amountOf(method.value) > 0" class="mt-2 flex items-center gap-2">
                    <span class="w-14 shrink-0" aria-hidden="true"></span>
                    <input :value="rows[method.value].note" @input="setNote(method.value, $event.target.value)"
                        @focus="focusField(method.value, 'note')" @keydown.enter.prevent="$emit('confirm')"
                        type="text" :inputmode="method.inputmode" :maxlength="method.maxlength" autocomplete="off"
                        :placeholder="method.noteLabel" :aria-label="method.noteLabel"
                        class="pos-split-note h-10 w-full min-w-0 rounded-lg border px-3 text-sm"
                        :class="[noteErrors[method.value] ? 'border-amber-400' : 'border-[#D9DBE9]', focused(method.value, 'note') ? 'border-primary ring-2 ring-primary/30' : '']" />
                </div>
            </div>
        </div>

        <!-- What is still to be allocated, or that it all adds up. -->
        <p v-if="remaining > 0" class="pos-split-remaining mt-3 flex items-center justify-between text-sm font-medium text-amber-700" aria-live="polite">
            <span>{{ $t('label.remaining') }}</span>
            <span class="tabular-nums">{{ money(remaining) }}</span>
        </p>
        <p v-else-if="remaining < 0" class="pos-split-over mt-3 flex items-center justify-between text-sm font-medium text-red-600" aria-live="polite">
            <span>{{ $t('label.over_by') }}</span>
            <span class="tabular-nums">{{ money(-remaining) }}</span>
        </p>
        <p v-else-if="allocated > 0" class="pos-split-exact mt-3 text-sm font-medium text-emerald-700" aria-live="polite">
            &#10003; {{ $t('label.adds_up') }}
        </p>

        <!-- The notes handed over for the cash part, and the change due. -->
        <div v-if="withReceived && cashPortion > 0" class="pos-split-received mt-3 rounded-lg bg-[#F7F7FC] p-3">
            <label class="mb-1 block text-xs font-medium text-gray-600">{{ $t('label.cash_received') }}</label>
            <input :value="received" @input="setReceived($event.target.value)" @focus="focusField(null, 'received')"
                @keydown.enter.prevent="$emit('confirm')" type="text" inputmode="decimal" autocomplete="off"
                class="h-10 w-full rounded-lg border bg-white px-3 text-base font-medium tabular-nums text-black"
                :class="focused(null, 'received') ? 'border-primary ring-2 ring-primary/30' : 'border-[#D9DBE9]'" />
            <div class="mt-2 flex flex-wrap gap-2">
                <button v-for="quick in quickAmounts" :key="quick.key" type="button" @click="setReceived(quick.value)"
                    class="pos-quick-amount rounded-full border px-3 py-1.5 text-xs font-medium transition"
                    :class="receivedAmount === quick.value ? 'border-primary bg-primary text-white' : 'border-[#D9DBE9] bg-white text-heading hover:border-primary'">
                    {{ quick.label }}
                </button>
            </div>
            <p v-if="shortBy > 0" class="pos-short mt-2 text-sm font-medium text-amber-700" aria-live="polite">
                {{ $t('label.short_by') }} {{ money(shortBy) }}
            </p>
            <p v-else class="pos-change mt-2 flex items-center justify-between rounded-lg bg-emerald-50 px-3 py-2 text-sm" aria-live="polite">
                <span class="font-medium text-emerald-800">{{ $t('label.change_due') }}</span>
                <span class="text-lg font-bold tabular-nums text-emerald-800">{{ money(changeDue) }}</span>
            </p>
        </div>
    </div>
</template>

<script>
import appService from "../../../services/appService";
import posPaymentMethodEnum from "../../../enums/modules/posPaymentMethodEnum";

// Till order: cash, card, MFS, other - the order the server stores them in.
const METHODS = [posPaymentMethodEnum.CASH, posPaymentMethodEnum.CARD, posPaymentMethodEnum.MOBILE_BANKING, posPaymentMethodEnum.OTHER];

const round2 = (value) => Math.round((Number(value) || 0) * 100) / 100;
// What was typed, as money: anything that is not a positive number is 0.
const typed = (value) => {
    const number = parseFloat(value);
    return Number.isFinite(number) && number > 0 ? number : 0;
};
const blankRows = () => {
    const rows = {};
    METHODS.forEach((method) => {
        rows[method] = { amount: '', note: '' };
    });
    return rows;
};

/**
 * A sale paid by more than one method. One row per method: how much, and
 * the reference that method needs (card last 4 digits, MFS TrxID, a note).
 * The rows must add up to the total exactly; the change is worked out on
 * the cash part only. Shared by the payment modal (with the cash-received
 * box) and the change-payment-method modal (without it).
 *
 * Emits `update` with { valid, used, remaining, payload } on every change
 * and `confirm` on Enter. payload() is what the API takes: one used row is
 * sent as that single method, two or more as a split.
 */
export default {
    name: "PosSplitEditorComponent",
    props: {
        amount: { type: Number, default: 0 },
        withReceived: { type: Boolean, default: true },
    },
    emits: ["update", "confirm"],
    data() {
        return {
            rows: blankRows(),
            received: '',
            // Once typed by hand the received box stops following the cash part.
            receivedTouched: false,
            // Where the on-screen numpad types: a row's amount or note, or the received box.
            focus: { method: posPaymentMethodEnum.CASH, field: 'amount' },
        };
    },
    computed: {
        setting: function () {
            return this.$store.getters['frontendSetting/lists'] || {};
        },
        methods: function () {
            return [
                { value: posPaymentMethodEnum.CASH, label: this.$t('label.cash'), noteLabel: '', inputmode: 'text', maxlength: 200 },
                { value: posPaymentMethodEnum.CARD, label: this.$t('label.card'), noteLabel: this.$t('label.enter_card_last_4_digits'), inputmode: 'numeric', maxlength: 4 },
                { value: posPaymentMethodEnum.MOBILE_BANKING, label: this.$t('label.mfs'), noteLabel: this.$t('label.enter_transaction_id'), inputmode: 'text', maxlength: 100 },
                { value: posPaymentMethodEnum.OTHER, label: this.$t('label.other'), noteLabel: this.$t('label.enter_note'), inputmode: 'text', maxlength: 200 },
            ];
        },
        total: function () {
            return round2(this.amount);
        },
        allocated: function () {
            return round2(METHODS.reduce((sum, method) => sum + this.amountOf(method), 0));
        },
        // Positive while short of the total, negative when over, 0 when exact.
        remaining: function () {
            return round2(this.total - this.allocated);
        },
        used: function () {
            return METHODS.filter((method) => this.amountOf(method) > 0);
        },
        cashPortion: function () {
            return this.amountOf(posPaymentMethodEnum.CASH);
        },
        receivedAmount: function () {
            return round2(typed(this.received));
        },
        changeDue: function () {
            return Math.max(0, round2(this.receivedAmount - this.cashPortion));
        },
        shortBy: function () {
            return Math.max(0, round2(this.cashPortion - this.receivedAmount));
        },
        noteErrors: function () {
            const errors = {};
            this.used.forEach((method) => {
                errors[method] = !this.noteValid(method);
            });
            return errors;
        },
        valid: function () {
            if (this.used.length === 0 || this.remaining !== 0) {
                return false;
            }
            if (this.used.some((method) => !this.noteValid(method))) {
                return false;
            }
            return !this.withReceived || this.cashPortion === 0 || this.receivedAmount >= this.cashPortion;
        },
        // The exact cash part, then the notes it rounds up to (100, 500, 1000).
        quickAmounts: function () {
            const cash = this.cashPortion;
            if (cash <= 0) {
                return [];
            }
            const options = [{ key: 'exact', value: cash, label: this.$t('label.exact_amount') + ' ' + this.money(cash) }];
            [100, 500, 1000].forEach((note) => {
                const rounded = Math.ceil(cash / note) * note;
                if (rounded > cash && !options.some((option) => option.value === rounded)) {
                    options.push({ key: 'note' + note, value: rounded, label: this.money(rounded) });
                }
            });
            return options;
        },
    },
    watch: {
        rows: { deep: true, handler: 'emitState' },
        received: 'emitState',
        amount: 'emitState',
    },
    mounted() {
        this.emitState();
    },
    methods: {
        money: function (amount) {
            return appService.currencyFormat(Number(amount) || 0, this.setting.site_digit_after_decimal_point,
                this.setting.site_default_currency_symbol, this.setting.site_currency_position);
        },
        amountOf: function (method) {
            return round2(typed(this.rows[method].amount));
        },
        noteOf: function (method) {
            return String(this.rows[method].note || '').trim();
        },
        noteValid: function (method) {
            switch (method) {
                case posPaymentMethodEnum.CARD:
                    return /^\d{4}$/.test(this.noteOf(method));
                case posPaymentMethodEnum.MOBILE_BANKING:
                case posPaymentMethodEnum.OTHER:
                    return this.noteOf(method) !== '';
                default:
                    return true;
            }
        },
        focused: function (method, field) {
            return this.focus.method === method && this.focus.field === field;
        },
        setAmount: function (method, value) {
            this.rows[method].amount = String(value);
            if (method === posPaymentMethodEnum.CASH && !this.receivedTouched) {
                this.received = this.cashPortion > 0 ? String(this.cashPortion) : '';
            }
        },
        setNote: function (method, value) {
            this.rows[method].note = String(value);
        },
        // The row takes whatever is still unallocated; then its reference box, if it has one.
        fillRest: function (method) {
            if (this.remaining <= 0) {
                return;
            }
            this.setAmount(method, String(round2(this.amountOf(method) + this.remaining)));
            const needsNote = this.methods.find((option) => option.value === method).noteLabel !== '';
            this.focusField(method, needsNote ? 'note' : 'amount');
        },
        setReceived: function (value) {
            this.received = String(value);
            this.receivedTouched = this.received !== '';
        },
        focusField: function (method, field) {
            this.focus = { method: method, field: field };
        },
        // ---- the on-screen numpad, into whichever box was tapped last
        type: function (char) {
            const target = this.focus;
            if (target.field === 'received') {
                this.setReceived((this.received || '') + char);
                return;
            }
            if (target.method === null || target.method === undefined) {
                return;
            }
            const row = this.rows[target.method];
            if (target.field === 'note') {
                if (target.method === posPaymentMethodEnum.CARD && (!/^\d+$/.test(char) || (row.note + char).length > 4)) {
                    return;
                }
                this.setNote(target.method, row.note + char);
                return;
            }
            if (char === '.' && String(row.amount).includes('.')) {
                return;
            }
            this.setAmount(target.method, String(row.amount) + char);
        },
        backspace: function () {
            this.edit((value) => value.slice(0, -1));
        },
        clear: function () {
            this.edit(() => '');
        },
        edit: function (change) {
            const target = this.focus;
            if (target.field === 'received') {
                this.setReceived(change(String(this.received || '')));
                return;
            }
            if (target.method === null || target.method === undefined) {
                return;
            }
            if (target.field === 'note') {
                this.setNote(target.method, change(String(this.rows[target.method].note || '')));
            } else {
                this.setAmount(target.method, change(String(this.rows[target.method].amount || '')));
            }
        },
        reset: function () {
            this.rows = blankRows();
            this.received = '';
            this.receivedTouched = false;
            this.focus = { method: posPaymentMethodEnum.CASH, field: 'amount' };
        },
        /**
         * What the API takes. One used row is that single method - a split
         * of one is not a split; two or more are a SPLIT with its parts. The
         * notes handed over go with any cash part.
         */
        payload: function () {
            const rows = this.used.map((method) => ({
                method: method,
                amount: this.amountOf(method),
                note: method === posPaymentMethodEnum.CASH ? null : this.noteOf(method),
            }));
            const received = this.cashPortion > 0 ? String(this.receivedAmount) : null;
            if (rows.length === 1) {
                return {
                    pos_payment_method: rows[0].method,
                    pos_payment_note: rows[0].method === posPaymentMethodEnum.CASH ? '' : rows[0].note,
                    pos_payments: null,
                    pos_received_amount: received,
                };
            }
            return {
                pos_payment_method: posPaymentMethodEnum.SPLIT,
                pos_payment_note: '',
                pos_payments: rows,
                pos_received_amount: received,
            };
        },
        emitState: function () {
            this.$emit('update', { valid: this.valid, used: this.used.slice(), remaining: this.remaining, payload: this.payload() });
        },
    },
};
</script>
