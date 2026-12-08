<template>
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50" @click.self="close">
        <div class="bg-white rounded-2xl shadow-xl w-full max-w-lg mx-4 overflow-hidden max-h-[90vh] overflow-y-auto">
            <div class="p-6 border-b border-gray-200">
                <div class="flex items-center justify-between">
                    <div>
                        <h3 class="text-xl font-bold capitalize">{{ $t('label.follow_up_note') }}</h3>
                        <p class="text-sm text-gray-500" dir="ltr">{{ customer.name }} - {{ customer.country_code }}{{ customer.phone }}</p>
                    </div>
                    <button type="button" @click="close" class="text-gray-400 hover:text-gray-600">
                        <i class="lab lab-line-cross lab-font-size-22"></i>
                    </button>
                </div>
            </div>

            <form @submit.prevent="submit" class="p-6">
                <div class="mb-4">
                    <label class="text-sm font-medium capitalize mb-2 field-title required">
                        {{ $t('label.channel') }}
                    </label>
                    <div class="flex flex-wrap gap-4 mt-2">
                        <label class="flex items-center gap-1.5 text-sm" v-for="channel in channels" :key="channel.id">
                            <input type="radio" name="followUpChannel" :value="channel.id" v-model="form.channel" />
                            {{ $t(channel.label) }}
                        </label>
                    </div>
                    <small class="db-field-alert" v-if="errors.channel">{{ errors.channel[0] }}</small>
                </div>

                <div class="mb-6">
                    <label for="followUpNote" class="text-sm font-medium capitalize mb-2 field-title required">
                        {{ $t('label.follow_up_note') }}
                    </label>
                    <textarea v-model="form.note" :class="errors.note ? 'invalid' : ''" id="followUpNote" rows="4"
                        class="w-full px-4 py-3 rounded-lg text-base border border-gray-200 focus:border-primary focus:ring-2 focus:ring-primary/20"></textarea>
                    <small class="db-field-alert" v-if="errors.note">{{ errors.note[0] }}</small>
                </div>

                <div class="flex gap-3">
                    <button type="button" @click="close"
                        class="flex-1 py-2.5 px-4 rounded-lg border border-gray-300 text-gray-700 font-semibold transition-all duration-300 hover:bg-gray-50">
                        {{ $t('button.cancel') }}
                    </button>
                    <button type="submit" :disabled="saving"
                        class="flex-1 py-2.5 px-4 rounded-lg bg-primary text-white font-semibold transition-all duration-300 hover:bg-primary/90 disabled:opacity-50">
                        <span v-if="!saving">{{ $t('button.save_note') }}</span>
                        <span v-else>{{ $t('label.loading') }}...</span>
                    </button>
                </div>
            </form>

            <div class="px-6 pb-6">
                <h4 class="text-sm font-semibold mb-3">{{ $t('label.note_history') }}</h4>
                <LoadingComponent :props="loading" />
                <ul class="flex flex-col gap-3" v-if="history.length > 0">
                    <li class="border border-gray-100 rounded-lg p-3" v-for="item in history" :key="item.id">
                        <div class="flex items-center justify-between text-xs text-gray-500">
                            <span>{{ item.created_at }} - {{ $t(channelLabel(item.channel)) }}</span>
                            <span v-if="item.by">{{ item.by }}</span>
                        </div>
                        <p class="text-sm mt-1">{{ item.note }}</p>
                    </li>
                </ul>
                <p class="text-sm text-gray-400" v-else>{{ $t('label.no_notes_yet') }}</p>
            </div>
        </div>
    </div>
</template>

<script>
import alertService from "../../../services/alertService";
import LoadingComponent from "../components/LoadingComponent";

// FollowUpChannel: 1 Call, 2 WhatsApp, 3 SMS, 4 Other (see task-5-brief.md).
export default {
    name: "FollowUpNoteModal",
    components: {
        LoadingComponent,
    },
    props: {
        customer: {
            type: Object,
            required: true,
        },
        // Kept to match the brief's interface; the parent only mounts this
        // modal (v-if) once there is a customer to note, so the component
        // itself has nothing extra to gate on - it is always "shown" while
        // it exists.
        show: {
            type: Boolean,
            default: true,
        },
    },
    emits: ["close", "saved"],
    data() {
        return {
            loading: {
                isActive: false,
            },
            saving: false,
            form: {
                channel: 1,
                note: "",
            },
            errors: {},
            history: [],
            channels: [
                { id: 1, label: "label.channel_call" },
                { id: 2, label: "label.channel_whatsapp" },
                { id: 3, label: "label.channel_sms" },
                { id: 4, label: "label.channel_other" },
            ],
        };
    },
    mounted() {
        this.load();
    },
    methods: {
        close() {
            this.$emit("close");
        },
        channelLabel(channel) {
            const found = this.channels.find((item) => item.id === channel);
            return found ? found.label : "label.channel_other";
        },
        load() {
            this.loading.isActive = true;
            this.$store
                .dispatch("customerFollowUp/notes", this.customer.id)
                .then((res) => {
                    this.history = res.data.data;
                    this.loading.isActive = false;
                })
                .catch((err) => {
                    this.loading.isActive = false;
                    alertService.downloadError(err);
                });
        },
        submit() {
            this.saving = true;
            this.errors = {};
            this.$store
                .dispatch("customerFollowUp/saveNote", {
                    id: this.customer.id,
                    form: this.form,
                })
                .then((res) => {
                    this.saving = false;
                    this.history.unshift(res.data.data);
                    this.form.note = "";
                    this.$emit("saved", res.data.data);
                })
                .catch((err) => {
                    this.saving = false;
                    // A network failure has no response, and a gateway error
                    // page no data: reading .data off either threw here and the
                    // owner saw nothing at all.
                    const data = err.response && err.response.data;
                    if (data && data.errors) {
                        this.errors = data.errors;
                    } else {
                        alertService.downloadError(err);
                    }
                });
        },
    },
};
</script>
