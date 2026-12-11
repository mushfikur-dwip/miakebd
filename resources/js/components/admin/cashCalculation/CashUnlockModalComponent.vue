<template>
    <div class="fixed inset-0 z-50 p-3 w-screen h-dvh overflow-y-auto bg-black/50 transition-all duration-300 modal-active">
        <div class="cash-unlock w-full rounded-xl mx-auto mt-16 bg-white transition-all duration-300 max-w-sm">
            <div class="flex items-center justify-between gap-2 py-4 px-4 border-b border-slate-100">
                <div>
                    <h3 class="text-lg font-bold flex items-center gap-2">
                        <i class="fa-solid fa-lock text-primary" aria-hidden="true"></i>{{ tr('unlock_title') }}
                    </h3>
                    <p class="text-xs text-gray-500">{{ outlet.name }}</p>
                </div>
                <button @click="$emit('close')" type="button" class="lab-line-circle-cross text-lg text-danger" :aria-label="tr('close')"></button>
            </div>
            <form class="p-4" @submit.prevent="submit">
                <p class="text-sm text-gray-600 mb-4">{{ tr('unlock_help', { n: minutes }) }}</p>
                <label class="db-field-title required" for="cash-unlock-pin">{{ tr('pin') }}</label>
                <input id="cash-unlock-pin" ref="pin" v-model="pin" type="password" inputmode="numeric" autocomplete="off"
                    maxlength="8" class="db-field-control text-center text-xl tracking-[0.4em]" />
                <small class="db-field-alert block mt-2" v-if="message">{{ message }}</small>
                <div class="modal-btns mt-6">
                    <button type="submit" class="modal-btn-fill" :disabled="busy || !pin">
                        <i class="fa-solid fa-lock-open" aria-hidden="true"></i>
                        <span>{{ tr('unlock_button') }}</span>
                    </button>
                    <button type="button" class="modal-btn-outline" @click="$emit('close')">
                        <i class="fa-solid fa-circle-xmark" aria-hidden="true"></i>
                        <span>{{ tr('close') }}</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</template>

<script>
import axios from "axios";
import { tr } from "./cashCalculationText";
import { WRITE_TIMEOUT, failure } from "./cashHttp";

/**
 * The branch PIN that opens the page's figures. The server answers a right
 * PIN with a short-lived note (see cashUnlock.js); a wrong one is logged and
 * counts towards the PIN lock like any other try.
 */
export default {
    name: "CashUnlockModalComponent",
    props: {
        outlet: { type: Object, required: true },
        minutes: { type: Number, default: 10 },
    },
    emits: ["close", "unlocked"],
    data() {
        return { pin: "", busy: false, message: "" };
    },
    mounted() {
        this.$nextTick(() => {
            if (this.$refs.pin) {
                this.$refs.pin.focus();
            }
        });
    },
    methods: {
        tr: tr,
        submit: function () {
            if (this.busy || !this.pin) {
                return;
            }
            this.busy = true;
            this.message = "";
            axios.post("admin/cash-calculation/unlock", { outlet_id: this.outlet.id, pin: this.pin }, { timeout: WRITE_TIMEOUT })
                .then((res) => {
                    this.$emit("unlocked", res.data.data);
                })
                .catch((err) => {
                    const body = (err && err.response && err.response.data) || {};
                    this.message = body.errors ? Object.values(body.errors)[0][0] : failure(err);
                    // A refused PIN is typed again; a lost connection keeps it.
                    if (!err.isNetworkError) {
                        this.pin = "";
                    }
                })
                .finally(() => {
                    this.busy = false;
                });
        },
    },
};
</script>
