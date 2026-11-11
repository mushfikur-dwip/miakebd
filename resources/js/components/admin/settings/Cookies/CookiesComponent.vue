<template>
    <LoadingComponent :props="loading" />

    <div id="cookies" class="db-card db-tab-div active">
        <div class="db-card-header">
            <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                <h3 class="db-card-title">{{ $t("menu.cookies") }}</h3>
                <!-- The storefront pop-up's On/Off switch. It saves the moment it
                     is flipped; Off hides the pop-up from every visitor. -->
                <div class="flex items-center gap-2">
                    <span class="text-sm text-paragraph">{{ $t("label.show_cookies_popup") }}</span>
                    <div class="custom-switch">
                        <input id="cookies_popup_status" type="checkbox" :checked="popupOn"
                            :aria-label="$t('label.show_cookies_popup')"
                            @change="switchPopup($event.target.checked)" />
                        <label for="cookies_popup_status">{{ popupOn ? $t("label.on") : $t("label.off") }}</label>
                    </div>
                </div>
            </div>
        </div>
        <div class="db-card-body">
            <form @submit.prevent="save" class="d-block w-full">
                <div class="form-row">
                    <div class="form-col-12 sm:form-col-12">
                        <label for="cookies_details_page_id" class="db-field-title" :class="{ required: popupOn }">
                            {{ $t("label.cookies_details_page") }}
                        </label>
                        <vue-select class="db-field-control f-b-custom-select" id="cookies_details_page_id"
                            v-bind:class="errors.cookies_details_page_id ? 'invalid' : ''"
                            v-model="form.cookies_details_page_id" :options="pages" label-by="title" value-by="id"
                            :closeOnSelect="true" :searchable="true" :clearOnClose="true" placeholder="--"
                            search-placeholder="--" />
                        <small class="db-field-alert" v-if="errors.cookies_details_page_id">
                            {{ errors.cookies_details_page_id[0] }}
                        </small>
                    </div>
                    <div class="form-col-12">
                        <label for="cookies_summary" class="db-field-title" :class="{ required: popupOn }">
                            {{ $t("label.cookies_summary") }}
                        </label>
                        <textarea v-model="form.cookies_summary" v-bind:class="errors.cookies_summary ? 'invalid' : ''"
                            id="cookies_summary" class="db-field-control"></textarea>
                        <small class="db-field-alert" v-if="errors.cookies_summary">
                            {{ errors.cookies_summary[0] }}
                        </small>
                    </div>
                    <div class="form-col-12">
                        <button type="submit" class="db-btn text-white bg-primary">
                            <i class="lab lab-fill-save"></i>
                            <span>{{ $t("button.save") }}</span>
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</template>

<script>
import LoadingComponent from "../../components/LoadingComponent";
import alertService from "../../../../services/alertService";
import statusEnum from "../../../../enums/modules/statusEnum";
import activityEnum from "../../../../enums/modules/activityEnum";
import { cookiePopupOn } from "../../../../services/cookiePopup";

export default {
    name: "CookiesComponent",
    components: { LoadingComponent },
    data() {
        return {
            loading: {
                isActive: false,
            },
            form: {
                cookies_popup_status: activityEnum.DISABLE,
                cookies_details_page_id: null,
                cookies_summary: "",
            },
            errors: {},
        };
    },
    computed: {
        pages: function () {
            return this.$store.getters["page/lists"];
        },
        popupOn: function () {
            return cookiePopupOn(this.form);
        },
    },
    mounted() {
        try {
            this.loading.isActive = true;
            this.$store.dispatch("page/lists", { order_column: "id", order_type: "asc", status: statusEnum.ACTIVE });
            this.$store.dispatch("cookies/lists").then((res) => {
                this.form = {
                    cookies_popup_status: res.data.data.cookies_popup_status,
                    cookies_details_page_id: res.data.data.cookies_details_page_id,
                    cookies_summary: res.data.data.cookies_summary,
                };
                this.loading.isActive = false;
            }).catch((err) => {
                this.loading.isActive = false;
            });
        } catch (err) {
            this.loading.isActive = false;
            alertService.error(err);
        }
    },
    methods: {
        // Saved straight away, page and summary included: a switch that
        // waited for the Save button would look done while the pop-up kept
        // showing. A refused save (no summary to show) flips it back.
        switchPopup: function (on) {
            const before = this.form.cookies_popup_status;
            this.form.cookies_popup_status = on ? activityEnum.ENABLE : activityEnum.DISABLE;
            return this.save().then((saved) => {
                if (!saved) {
                    this.form.cookies_popup_status = before;
                }
            });
        },
        save: function () {
            this.loading.isActive = true;
            return this.$store.dispatch("cookies/save", this.form).then((res) => {
                this.loading.isActive = false;
                alertService.successFlip(
                    res.config.method === "put" ?? 0,
                    this.$t("menu.cookies")
                );
                this.errors = {};
                return true;
            }).catch((err) => {
                this.loading.isActive = false;
                this.errors = err?.response?.data?.errors ?? {};
                if (Object.keys(this.errors).length === 0) {
                    alertService.error(err?.response?.data?.message);
                }
                return false;
            });
        },
    },
};
</script>
