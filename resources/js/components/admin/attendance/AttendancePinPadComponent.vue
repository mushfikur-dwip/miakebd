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
                <!-- Dots in a plain box, not an input: the numbers come from
                     the keys below (or a till's own keyboard), so the phone's
                     keyboard never covers them, and with no password field on
                     the page the browser never offers to remember a PIN. -->
                <div class="attendance-pin-dots db-field-control flex items-center justify-center text-2xl tracking-[0.5em] select-none"
                    role="status" :aria-label="tr('pin_entered', { n: pin.length })">
                    {{ masked }}
                </div>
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
import { digitsOnly, PIN_MIN, PIN_MAX } from "./attendancePin";

// The server takes 4 to 8 digits. A ninth is dropped here rather than sent and
// refused, which would cost the employee a try.
const MIN = PIN_MIN;
const MAX = PIN_MAX;

/**
 * The PIN pad for one employee: big touch keys, the digits masked.
 *
 * The PIN only lives in this component's `pin` while it is being typed, and
 * the component is thrown away as soon as the pad closes. It is handed up to
 * the board with `submit`, which posts it in the request body.
 *
 * A till has a real keyboard, so the number keys, Backspace, Enter and Escape
 * work as well as the buttons do.
 */
export default {
    name: "AttendancePinPadComponent",
    props: {
        employee: { type: Object, required: true },
        maxTries: { type: Number, default: 2 },
        busy: { type: Boolean, default: false },
        // What the last try came back with ("Wrong PIN. 1 try left.").
        message: { type: String, default: "" },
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
    },
    mounted() {
        window.addEventListener("keydown", this.key);
    },
    beforeUnmount() {
        window.removeEventListener("keydown", this.key);
        this.pin = "";
    },
    methods: {
        tr: tr,
        /** One key of a real keyboard, doing what the button for it does. */
        key: function (event) {
            if (!event || this.busy || event.ctrlKey || event.metaKey || event.altKey) {
                return;
            }

            const name = String(event.key || "");
            const digit = name.length === 1 ? digitsOnly(name, 1) : "";

            if (digit) {
                this.press(digit);
            } else if (name === "Backspace") {
                this.back();
            } else if (name === "Enter") {
                this.submit();
            } else if (name === "Escape") {
                this.$emit("close");
            } else {
                return;
            }

            // Enter on a focused pad button would otherwise press that button too.
            if (typeof event.preventDefault === "function") {
                event.preventDefault();
            }
        },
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
.attendance-pin-dots {
    /* Keeps its height while empty, so the keys below never jump. */
    min-height: 3rem;
}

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
