<template>
    <div>
        <div class="flex flex-wrap items-center justify-between gap-3 mb-2">
            <h4 class="text-base font-semibold">{{ $t("adviser_admin.ai_lessons_title") }}</h4>
            <button v-if="!open" type="button" class="db-btn py-2 text-white bg-primary" :disabled="full" @click="draft('', '')">
                <i class="fa-solid fa-plus"></i>
                <span>{{ $t("adviser_admin.ai_lesson_add") }}</span>
            </button>
        </div>
        <p class="text-xs text-gray-500 mb-1">{{ $t("adviser_admin.ai_lessons_hint") }}</p>
        <p class="text-xs text-gray-500 mb-4" role="status">{{ sizeLine }}</p>

        <!-- One lesson, new or being changed. "Teach her" opens it filled in. -->
        <form v-if="open" ref="form" class="rounded-lg border border-gray-200 p-4 mb-4" @submit.prevent="save">
            <p class="text-sm font-semibold mb-3">{{ form.id ? $t("adviser_admin.ai_lesson_edit") : $t("adviser_admin.ai_lesson_new") }}</p>
            <label for="adviser_lesson_question" class="db-field-title required">{{ $t("adviser_admin.ai_lesson_question") }}</label>
            <input v-model="form.question" id="adviser_lesson_question" type="text" maxlength="200"
                class="db-field-control mb-3" :class="errors.question ? 'invalid' : ''" />
            <small class="db-field-alert" v-if="errors.question">{{ errors.question[0] }}</small>

            <label for="adviser_lesson_answer" class="db-field-title required">{{ $t("adviser_admin.ai_lesson_answer") }}</label>
            <textarea v-model="form.answer" id="adviser_lesson_answer" ref="answer" rows="4" maxlength="600"
                class="db-field-control" :class="errors.answer ? 'invalid' : ''"></textarea>
            <small class="db-field-alert" v-if="errors.answer">{{ errors.answer[0] }}</small>

            <label class="flex items-center gap-2 mt-3 text-sm cursor-pointer">
                <input v-model="form.quick" type="checkbox" class="h-4 w-4" :disabled="quickFull && !wasQuick" />
                <span>{{ $t("adviser_admin.ai_lesson_quick") }}</span>
            </label>
            <small class="db-field-alert" v-if="message">{{ message }}</small>

            <div class="flex flex-wrap gap-2 mt-4">
                <button type="submit" class="db-btn py-2 text-white bg-primary" :disabled="saving">
                    <i class="lab lab-fill-save"></i>
                    <span>{{ $t("adviser_admin.ai_lesson_save") }}</span>
                </button>
                <button type="button" class="db-btn py-2 bg-gray-100" :disabled="saving" @click="close">
                    <span>{{ $t("button.cancel") }}</span>
                </button>
            </div>
        </form>

        <p v-if="lessons.length === 0 && !open" class="text-sm text-gray-500">{{ $t("adviser_admin.ai_lessons_none") }}</p>

        <ul v-else class="divide-y divide-gray-100">
            <li v-for="lesson in lessons" :key="lesson.id" class="py-3 flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0 flex-1">
                    <p class="text-sm font-medium break-words">
                        {{ lesson.question }}
                        <span v-if="lesson.quick" class="db-table-badge ml-1 text-[10px] bg-primary/10 text-primary">{{ $t("adviser_admin.ai_lesson_quick_badge") }}</span>
                    </p>
                    <p class="text-sm text-paragraph whitespace-pre-line break-words mt-1">{{ lesson.answer }}</p>
                </div>
                <div class="flex gap-2 shrink-0">
                    <button type="button" class="db-btn py-1.5 bg-gray-100" :disabled="saving" :aria-label="$t('button.edit')" @click="edit(lesson)">
                        <i class="fa-solid fa-pen"></i>
                        <span>{{ $t("button.edit") }}</span>
                    </button>
                    <button type="button" class="db-btn py-1.5 text-white bg-red-600" :disabled="saving" :aria-label="$t('button.delete')" @click="remove(lesson)">
                        <i class="fa-solid fa-trash-can"></i>
                    </button>
                </div>
            </li>
        </ul>
    </div>
</template>

<script>
import alertService from "../../../services/alertService";
import appService from "../../../services/appService";
import api, { lessonDraft } from "../../../services/adviser/adviserAiAdmin.js";

// "Improve her brain", the lessons (2026-12-06): one question and the
// answer she should give. She reads every lesson before each answer. A
// lesson ticked "quick question" is also a button in the customer's panel
// that answers at once, with no AI and at no cost.
//
// Lessons are rows in the shop's own database. Nothing here is sent to the
// AI company until a customer asks her something.
export default {
    name: "AdviserLessonsComponent",
    props: {
        lessons: { type: Array, default: () => [] },
        brain: { type: Object, default: () => ({}) },
    },
    emits: ["changed"],
    data() {
        return {
            open: false,
            form: lessonDraft("", ""),
            wasQuick: false,
            errors: {},
            message: "",
            saving: false,
        };
    },
    computed: {
        full: function () {
            return Number(this.brain.lessons) >= Number(this.brain.lessons_max || 40);
        },
        quickFull: function () {
            return Number(this.brain.quick) >= Number(this.brain.quick_max || 8);
        },
        sizeLine: function () {
            return this.$t("adviser_admin.ai_brain_size", {
                lessons: Number(this.brain.lessons) || 0,
                lessons_max: Number(this.brain.lessons_max) || 40,
                quick: Number(this.brain.quick) || 0,
                quick_max: Number(this.brain.quick_max) || 8,
                chars: Number(this.brain.chars) || 0,
            });
        },
    },
    methods: {
        // A new lesson, started from a question and what she answered. The
        // page calls this for "Teach her".
        draft: function (question, answer) {
            this.form = lessonDraft(question, answer);
            this.wasQuick = false;
            this.show();
        },
        edit: function (lesson) {
            this.form = { id: lesson.id, question: lesson.question, answer: lesson.answer, quick: !!lesson.quick };
            this.wasQuick = !!lesson.quick;
            this.show();
        },
        show: function () {
            this.errors = {};
            this.message = "";
            this.open = true;

            this.$nextTick(() => {
                if (this.$refs.form && this.$refs.form.scrollIntoView) {
                    this.$refs.form.scrollIntoView({ behavior: "smooth", block: "center" });
                }
                if (this.$refs.answer) {
                    this.$refs.answer.focus({ preventScroll: true });
                }
            });
        },
        close: function () {
            this.open = false;
            this.errors = {};
            this.message = "";
        },
        save: function () {
            if (this.saving) {
                return;
            }

            const lesson = { question: this.form.question, answer: this.form.answer, quick: !!this.form.quick };

            this.saving = true;
            this.errors = {};
            this.message = "";

            (this.form.id ? api.reteach(this.form.id, lesson) : api.teach(lesson)).then((page) => {
                this.$emit("changed", page);
                this.close();
                alertService.success(this.$t("adviser_admin.ai_lesson_saved"));
            }).catch((err) => {
                const data = (err && err.response && err.response.data) || {};

                this.errors = data.errors || {};
                this.message = data.errors ? "" : (data.message || this.$t("message.something_went_wrong"));
            }).finally(() => {
                this.saving = false;
            });
        },
        remove: function (lesson) {
            appService.destroyConfirmation().then(() => {
                this.saving = true;

                api.unteach(lesson.id).then((page) => {
                    this.$emit("changed", page);
                    if (this.form.id === lesson.id) {
                        this.close();
                    }
                    alertService.success(this.$t("adviser_admin.ai_lesson_deleted"));
                }).catch((err) => {
                    alertService.error((err && err.response && err.response.data && err.response.data.message) || this.$t("message.something_went_wrong"));
                }).finally(() => {
                    this.saving = false;
                });
            }).catch(() => {
                // Cancelled.
            });
        },
    },
};
</script>
