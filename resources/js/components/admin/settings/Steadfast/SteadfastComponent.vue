<template>
    <LoadingComponent :props="loading" />

    <div id="steadfast" class="db-card db-tab-div active">
        <div class="db-card-header">
            <h3 class="db-card-title">{{ $t("steadfast.title") }}</h3>
        </div>
        <div class="db-card-body">
            <p class="text-sm mb-5">{{ $t("steadfast.intro") }}</p>
            <form @submit.prevent="save" class="w-full block">
                <div class="form-row">
                    <div class="form-col-12">
                        <label class="db-field-title required" for="steadfast_status_active">
                            {{ $t("steadfast.auto_send") }}
                        </label>
                        <div class="db-field-radio-group">
                            <div class="db-field-radio">
                                <div class="custom-radio">
                                    <input :value="enums.askEnum.YES" v-model="form.steadfast_status"
                                        id="steadfast_status_active" type="radio" class="custom-radio-field" />
                                    <span class="custom-radio-span"></span>
                                </div>
                                <label for="steadfast_status_active" class="db-field-label">
                                    {{ $t("steadfast.on") }}
                                </label>
                            </div>
                            <div class="db-field-radio">
                                <div class="custom-radio">
                                    <input :value="enums.askEnum.NO" v-model="form.steadfast_status"
                                        id="steadfast_status_inactive" type="radio" class="custom-radio-field" />
                                    <span class="custom-radio-span"></span>
                                </div>
                                <label for="steadfast_status_inactive" class="db-field-label">
                                    {{ $t("steadfast.off") }}
                                </label>
                            </div>
                        </div>
                        <small class="db-field-alert" v-if="errors.steadfast_status">
                            {{ errors.steadfast_status[0] }}
                        </small>
                    </div>

                    <div class="form-col-12 sm:form-col-6">
                        <label for="steadfast_api_key" class="db-field-title">
                            {{ $t("steadfast.api_key") }}
                        </label>
                        <input v-model="form.steadfast_api_key" v-bind:class="errors.steadfast_api_key ? 'invalid' : ''"
                            type="text" id="steadfast_api_key" class="db-field-control" autocomplete="off"
                            :placeholder="saved.has_api_key ? $t('steadfast.key_saved') : ''" />
                        <small class="db-field-alert" v-if="errors.steadfast_api_key">
                            {{ errors.steadfast_api_key[0] }}
                        </small>
                    </div>

                    <div class="form-col-12 sm:form-col-6">
                        <label for="steadfast_secret_key" class="db-field-title">
                            {{ $t("steadfast.secret_key") }}
                        </label>
                        <input v-model="form.steadfast_secret_key"
                            v-bind:class="errors.steadfast_secret_key ? 'invalid' : ''" type="text"
                            id="steadfast_secret_key" class="db-field-control" autocomplete="off"
                            :placeholder="saved.has_secret_key ? $t('steadfast.key_saved') : ''" />
                        <small class="db-field-alert" v-if="errors.steadfast_secret_key">
                            {{ errors.steadfast_secret_key[0] }}
                        </small>
                    </div>

                    <div class="form-col-12">
                        <p class="text-xs">{{ $t("steadfast.key_help") }}</p>
                    </div>

                    <div class="form-col-12">
                        <div class="flex flex-wrap items-center gap-3">
                            <button type="submit" class="db-btn text-white bg-primary">
                                <i class="lab lab-fill-save"></i>
                                <span>{{ $t("button.save") }}</span>
                            </button>
                            <button type="button" @click="check" class="db-btn border border-primary text-primary bg-white"
                                v-if="saved.has_api_key && saved.has_secret_key">
                                <span>{{ $t("steadfast.check") }}</span>
                            </button>
                        </div>
                        <p v-if="result" class="text-sm font-medium mt-3" id="steadfast_check_result"
                            :class="result.ok ? 'text-green-700' : 'text-red-600'">
                            {{ result.message }}
                            <span v-if="result.ok && result.balance !== null">
                                {{ $t("steadfast.balance", { amount: result.balance }) }}
                            </span>
                        </p>
                    </div>
                </div>
            </form>

            <!-- Steadfast's webhook: Steadfast tells the shop each parcel
                 status change at once, instead of waiting for the next check. -->
            <div class="mt-8 pt-6 border-t border-gray-200" v-if="saved.webhook_url" id="steadfast_webhook">
                <h4 class="text-base font-semibold text-heading mb-1">{{ $t("courier.webhook_title") }}</h4>
                <p class="text-sm mb-3 whitespace-normal">{{ $t("courier.webhook_intro") }}</p>
                <ol class="list-decimal pl-5 text-sm mb-4 space-y-1">
                    <li>{{ $t("courier.webhook_step_1") }}</li>
                    <li>{{ $t("courier.webhook_step_2") }}</li>
                    <li>{{ $t("courier.webhook_step_3") }}</li>
                </ol>
                <div class="form-row">
                    <div class="form-col-12 sm:form-col-6">
                        <label for="steadfast_webhook_url" class="db-field-title">{{ $t("courier.webhook_url") }}</label>
                        <div class="flex gap-2">
                            <input id="steadfast_webhook_url" type="text" readonly :value="saved.webhook_url"
                                class="db-field-control" dir="ltr" @focus="$event.target.select()" />
                            <button type="button" class="db-btn border border-primary text-primary bg-white shrink-0"
                                @click="copy(saved.webhook_url)" :aria-label="$t('courier.copy')">
                                <i class="fa-solid fa-copy" aria-hidden="true"></i>
                                <span>{{ $t("courier.copy") }}</span>
                            </button>
                        </div>
                    </div>
                    <div class="form-col-12 sm:form-col-6">
                        <label for="steadfast_webhook_token" class="db-field-title">{{ $t("courier.webhook_token") }}</label>
                        <div class="flex gap-2">
                            <input id="steadfast_webhook_token" type="text" readonly :value="saved.webhook_token"
                                class="db-field-control" dir="ltr" autocomplete="off" @focus="$event.target.select()" />
                            <button type="button" class="db-btn border border-primary text-primary bg-white shrink-0"
                                @click="copy(saved.webhook_token)" :aria-label="$t('courier.copy')">
                                <i class="fa-solid fa-copy" aria-hidden="true"></i>
                                <span>{{ $t("courier.copy") }}</span>
                            </button>
                        </div>
                    </div>
                </div>
                <p class="text-xs mt-2 whitespace-normal">{{ $t("courier.webhook_fallback") }}</p>
            </div>
        </div>
    </div>
</template>

<script>
import LoadingComponent from "../../components/LoadingComponent";
import alertService from "../../../../services/alertService";
import askEnum from "../../../../enums/modules/askEnum";

export default {
    name: "SteadfastComponent",
    components: { LoadingComponent },
    data() {
        return {
            loading: {
                isActive: false,
            },
            enums: {
                askEnum: askEnum,
            },
            form: {
                steadfast_status: askEnum.NO,
                steadfast_api_key: "",
                steadfast_secret_key: "",
            },
            // What the server holds: whether each key is saved, never the key.
            saved: {
                has_api_key: false,
                has_secret_key: false,
                // What to paste in the Steadfast panel's Webhook page.
                webhook_url: "",
                webhook_token: "",
            },
            result: null,
            errors: {},
        };
    },
    mounted() {
        this.loading.isActive = true;
        this.$store
            .dispatch("steadfast/lists")
            .then((res) => {
                this.fill(res.data.data);
                this.loading.isActive = false;
            })
            .catch(() => {
                this.loading.isActive = false;
            });
    },
    methods: {
        fill: function (data) {
            this.form = {
                steadfast_status: data.steadfast_status,
                steadfast_api_key: "",
                steadfast_secret_key: "",
            };
            this.saved = {
                has_api_key: data.has_api_key,
                has_secret_key: data.has_secret_key,
                webhook_url: data.webhook_url || "",
                webhook_token: data.webhook_token || "",
            };
        },
        save: function () {
            this.loading.isActive = true;
            this.result = null;
            this.$store
                .dispatch("steadfast/save", this.form)
                .then((res) => {
                    this.loading.isActive = false;
                    this.fill(res.data.data);
                    this.errors = {};
                    alertService.successFlip(1, this.$t("steadfast.title"));
                })
                .catch((err) => {
                    this.loading.isActive = false;
                    this.errors = err.response?.data?.errors ?? {};
                    if (err.response?.data?.message) {
                        alertService.error(err.response.data.message);
                    }
                });
        },
        copy: function (text) {
            const done = () => alertService.success(this.$t("courier.copied"));
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(done).catch(() => this.copyByHand(text, done));
            } else {
                this.copyByHand(text, done);
            }
        },
        copyByHand: function (text, done) {
            const box = document.createElement("textarea");
            box.value = text;
            box.setAttribute("readonly", "");
            box.style.position = "fixed";
            box.style.opacity = "0";
            document.body.appendChild(box);
            box.select();
            try {
                document.execCommand("copy");
                done();
            } finally {
                document.body.removeChild(box);
            }
        },
        check: function () {
            this.loading.isActive = true;
            this.result = null;
            this.$store
                .dispatch("steadfast/check")
                .then((res) => {
                    this.loading.isActive = false;
                    this.result = res.data.data;
                })
                .catch((err) => {
                    this.loading.isActive = false;
                    alertService.error(err.response?.data?.message ?? err);
                });
        },
    },
};
</script>
