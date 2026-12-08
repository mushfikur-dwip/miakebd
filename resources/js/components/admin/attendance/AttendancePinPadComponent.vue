<template>
    <div class="fixed inset-0 z-50 p-3 w-screen h-dvh overflow-y-auto bg-black/50 transition-all duration-300 modal-active">
        <div class="w-full rounded-xl mx-auto bg-white transition-all duration-300 max-w-sm">
            <div class="flex items-center justify-between gap-2 py-4 px-4 border-b border-slate-100">
                <h3 class="text-lg font-bold">{{ tr('pin_pad_title', { name: employee.name }) }}</h3>
                <button type="button" class="text-danger text-xl leading-none" :aria-label="tr('cancel')" @click="$emit('close')">
                    <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                </button>
            </div>

            <div class="p-4">
                <!-- Read-only on purpose: the numbers come from the keys below,
                     so the phone's own keyboard never covers them. type=password
                     keeps the digits off the screen of a shared till. -->
                <input :value="pin" type="password" inputmode="numeric" readonly autocomplete="off"
                    class="db-field-control text-center text-2xl tracking-[0.5em] tabular-nums"
                    :aria-label="tr('pin_entered', { n: pin.length })" />
                <p class="mt-2 text-center text-xs text-gray-500">{{ tr('pin_digits') }}</p>

                <p v-if="message" class="mt-3 rounded-md bg-red-50 text-red-700 p-2 text-sm text-center" role="alert">{{ message }}</p>

                <div class="attendance-pad grid grid-cols-3 gap-2 mt-4">
                    <button type="button" class="pad-key" :aria-label="tr('key_digit', { n: '1' })" :disabled="busy" @click="press('1')">1</button>
                    <button type="button" class="pad-key" :aria-label="tr('key_digit', { n: '2' })" :disabled="busy" @click="press('2')">2</button>
                    <button type="button" class="pad-key" :aria-label="tr('key_digit', { n: '3' })" :disabled="busy" @click="press('3')">3</button>
                    <button type="button" class="pad-key" :aria-label="tr('key_digit', { n: '4' })" :disabled="busy" @click="press('4')">4</button>
                    <button type="button" class="pad-key" :aria-label="tr('key_digit', { n: '5' })" :disabled="busy" @click="press('5')">5</button>
                    <button type="button" class="pad-key" :aria-label="tr('key_digit', { n: '6' })" :disabled="busy" @click="press('6')">6</button>
                    <button type="button" class="pad-key" :aria-label="tr('key_digit', { n: '7' })" :disabled="busy" @click="press('7')">7</button>
                    <button type="button" class="pad-key" :aria-label="tr('key_digit', { n: '8' })" :disabled="busy" @click="press('8')">8</button>
                    <button type="button" class="pad-key" :aria-label="tr('key_digit', { n: '9' })" :disabled="busy" @click="press('9')">9</button>
                    <button type="button" class="pad-key pad-key-soft" :aria-label="tr('key_clear')" :disabled="busy" @click="clear">
                        <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                    </button>
                    <button type="button" class="pad-key" :aria-label="tr('key_digit', { n: '0' })" :disabled="busy" @click="press('0')">0</button>
                    <button type="button" class="pad-key pad-key-soft" :aria-label="tr('key_backspace')" :disabled="busy" @click="back">
                        <i class="fa-solid fa-delete-left" aria-hidden="true"></i>
                    </button>
                </div>

                <p v-if="triesNote" class="mt-3 text-center text-sm text-amber-700">{{ triesNote }}</p>

                <div class="mt-4 grid grid-cols-2 gap-2">
                    <button type="button" class="db-btn py-3 justify-center bg-gray-100" :disabled="busy" @click="$emit('close')">
                        {{ tr('cancel') }}
                    </button>
                    <button type="button" class="db-btn py-3 justify-center text-base font-semibold text-white bg-primary disabled:opacity-50"
                        :disabled="busy || !ready" @click="submit">
                        {{ busy ? tr('working') : tr('sign_in') }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>

<script>
import { tr } from "./attendanceText";

// The server takes 4 to 8 digits. A ninth is dropped here rather than sent and
// refused, which would cost the employee a try.
const MIN = 4;
const MAX = 8;

/**
 * The PIN pad for one employee: big touch keys, the digits masked.
 *
 * The PIN only lives in this component's `pin` while it is being typed, and
 * the component is thrown away as soon as the pad closes. It is handed up to
 * the board with `submit`, which posts it in the request body.
 */
export default {
    name: "AttendancePinPadComponent",
    props: {
        employee: { type: Object, required: true },
        maxTries: { type: Number, default: 2 },
        busy: { type: Boolean, default: false },
        message: { type: String, default: "" },
        triesLeft: { type: Number, default: null },
    },
    emits: ["submit", "close"],
    data() {
        return {
            pin: "",
        };
    },
    computed: {
        masked: function () {
            return "•".repeat(this.pin.length);
        },
        ready: function () {
            return this.pin.length >= MIN;
        },
        triesNote: function () {
            if (this.triesLeft === null || this.triesLeft === undefined) {
                return "";
            }

            return Number(this.triesLeft) === 1 ? tr("tries_left_one") : tr("tries_left", { n: this.triesLeft });
        },
    },
    methods: {
        tr: tr,
        press: function (digit) {
            if (this.pin.length < MAX) {
                this.pin = this.pin + digit;
            }
        },
        back: function () {
            this.pin = this.pin.slice(0, -1);
        },
        clear: function () {
            this.pin = "";
        },
        submit: function () {
            if (!this.ready) {
                return;
            }
            const pin = this.pin;
            // Cleared at once: a lost connection must not leave it on screen.
            this.pin = "";
            this.$emit("submit", pin);
        },
    },
};
</script>

<style scoped>
.pad-key {
    /* Big enough for a thumb on a phone and a finger on a till. */
    min-height: 56px;
    font-size: 1.5rem;
    font-weight: 600;
    border-radius: 0.5rem;
    background-color: rgb(243 244 246);
    color: rgb(31 41 55);
    transition: background-color 0.15s;
}

.pad-key:active {
    background-color: rgb(229 231 235);
}

.pad-key:disabled {
    opacity: 0.5;
}

.pad-key-soft {
    font-size: 1.125rem;
    color: rgb(107 114 128);
}
</style>
