<template>
    <input :id="id" :value="modelValue" type="text" inputmode="numeric" pattern="[0-9]*" :maxlength="max"
        autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false"
        class="db-field-control attendance-pin-input tabular-nums" :aria-label="label || null" @input="take" />
</template>

<script>
import { digitsOnly, PIN_MAX } from "./attendancePin";

/**
 * A PIN box that is masked without being a password field.
 *
 * A password field is what makes a browser offer to remember what was typed,
 * and on the shop's shared till a remembered admin PIN would then be filled in
 * for whoever opens the admin area next. A plain text box drawn as dots is
 * never handed to the password manager, and `autocomplete="off"` keeps it out
 * of the browser's form history as well.
 *
 * Only digits get through, at most eight - what the server accepts.
 */
export default {
    name: "AttendancePinInput",
    props: {
        modelValue: { type: String, default: "" },
        id: { type: String, default: null },
        label: { type: String, default: "" },
        max: { type: Number, default: PIN_MAX },
    },
    emits: ["update:modelValue"],
    methods: {
        take: function (event) {
            const digits = digitsOnly(event.target.value, this.max);

            // Put back what was kept, so a letter never shows as a dot.
            if (event.target.value !== digits) {
                event.target.value = digits;
            }
            this.$emit("update:modelValue", digits);
        },
    },
};
</script>

<style scoped>
.attendance-pin-input {
    -webkit-text-security: disc;
    text-security: disc;
}
</style>
