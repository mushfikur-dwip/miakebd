<template>
    <LoadingComponent :props="loading" />

    <div id="notify" class="db-tab-div font-medium active">
        <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-3 mb-5">
            <button @click="selectActive(index)"
                class=" db-tab-sub-btn w-full flex items-center gap-3 h-10 px-4 rounded-lg transition                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                     bg-white hover:text-primary hover:bg-primary/5"
                v-for="(notificationAlert, index) in  enums.notificationAlertObject" :key="notificationAlert"
                :data-tab="'#' + notificationAlert.slug" :class="index === selectIndex ? 'active' : ''">
                <i class="lab lab-line-mail text-sm" v-if="notificationAlert.slug === 'mail'"></i>
                <i class="lab lab-line-sms text-sm" v-if="notificationAlert.slug === 'sms'"></i>
                <i class="lab lab-line-notification text-sm" v-if="notificationAlert.slug === 'push_notification'"></i>
                <span class="whitespace-nowrap text-[15px]">{{ notificationAlert.name }}</span>
            </button>
        </div>
        <div :id="notificationAlert.slug" class="db-card db-tab-sub-div"
            v-for="(notificationAlert, index) in  enums.notificationAlertObject" :key="notificationAlert"
            :class="index === selectIndex ? 'active' : ''">
            <div class="db-card-header">
                <h3 class="db-card-title" v-if="notificationAlert.slug === 'push_notification'">{{ notificationAlert.name }}
                    {{ $t("label.messages") }}</h3>
                <h3 class="db-card-title" v-else>{{ notificationAlert.name }} {{ $t("label.notification") }} {{
                    $t("label.messages") }}</h3>
            </div>

            <div class="db-card-body" v-if="notificationAlert.slug === 'mail'">
                <form class="row" @submit.prevent="save(notificationAlert.slug, index)"
                    :id="'formElem_' + notificationAlert.slug + index">
                    <!-- The till's two messages and the incomplete-order reminder are SMS only, so they are left off this tab. -->
                    <div class="col-12 xl:col-6" v-for="notification in notificationAlerts.filter(alert => !smsOnly(alert.language))" :key="notification">
                        <div class="flex items-center justify-between mb-3">
                            <label class="capitalize text-sm text-heading">{{ notification.name }}</label>
                            <div class="custom-switch">
                                <input @click="selectCheckbox($event, notificationAlert.slug, notification.id)"
                                    :id="notificationAlert.slug + notification.id" type="checkbox"
                                    :value="notification.mail" :name="notificationAlert.slug + notification.id"
                                    :checked="notification.mail === enums.switchEnum.ON">
                                <label v-if="notification.mail === enums.switchEnum.ON"
                                    :for="notificationAlert.slug + notification.id">{{ $t('label.on') }}</label>
                                <label v-else :for="notificationAlert.slug + notification.id">{{ $t('label.off') }}</label>
                            </div>
                        </div>
                        <textarea :name="notification.id"
                            class="w-full h-14 rounded-lg py-2 px-3 resize-none border transition border-[#EFF0F6] focus-within:border-primary/20">{{ notification.mail_message }}</textarea>
                        <p v-if="placeholders(notification.language)" class="text-xs text-text mt-1">{{ $t('label.you_can_use') }} {name}, {order}<template v-if="placeholders(notification.language) === 'link'">, {link} — {link}: {{ $t('label.review_link_hint') }}</template></p>
                    </div>
                    <input type="hidden" name="type" :value="notificationAlert.slug">
                    <div class="col-12">
                        <button type="submit" class="db-btn text-white bg-primary">
                            <i class="lab lab-fill-save"></i>
                            <span>{{ $t("label.save") }}</span>
                        </button>
                    </div>
                </form>
            </div>
            <div class="db-card-body" v-if="notificationAlert.slug === 'sms'">
                <form class="row" @submit.prevent="save(notificationAlert.slug, index)"
                    :id="'formElem_' + notificationAlert.slug + index">
                    <div class="col-12 xl:col-6" v-for="notification in notificationAlerts" :key="notification">
                        <div class="flex items-center justify-between mb-3">
                            <label class="capitalize text-sm text-heading">{{ notification.name }}</label>
                            <div class="custom-switch">
                                <input @click="selectCheckbox($event, notificationAlert.slug, notification.id)"
                                    :id="notificationAlert.slug + notification.id" type="checkbox" :value="notification.sms"
                                    :name="notificationAlert.slug + notification.id"
                                    :checked="notification.sms === enums.switchEnum.ON">
                                <label v-if="notification.sms === enums.switchEnum.ON"
                                    :for="notificationAlert.slug + notification.id">{{ $t('label.on') }}</label>
                                <label v-else :for="notificationAlert.slug + notification.id">{{ $t('label.off') }}</label>
                            </div>
                        </div>
                        <textarea :name="notification.id"
                            class="w-full h-14 rounded-lg py-2 px-3 resize-none border transition border-[#EFF0F6] focus-within:border-primary/20">{{ notification.sms_message }}</textarea>
                        <!-- The till's message has its own words; its {link} is the sale's private receipt page. -->
                        <p v-if="placeholders(notification.language) === 'receipt'" class="text-xs text-text mt-1">{{ $t('label.you_can_use') }} {name}, {order}, {total}, {shop}, {time}, {date}, {link} — {link}: {{ saleTr('receipt_link_hint') }}</p>
                        <!-- The incomplete-order reminder: its {link} reopens the shopper's own checkout. -->
                        <p v-else-if="placeholders(notification.language) === 'basket'" class="text-xs text-text mt-1">{{ $t('label.you_can_use') }} {link}, {name}, {total} — {link}: {{ $t('label.lead_sms_link_hint') }}</p>
                        <p v-else-if="placeholders(notification.language)" class="text-xs text-text mt-1">{{ $t('label.you_can_use') }} {name}, {order}<template v-if="placeholders(notification.language) === 'link'">, {link} — {link}: {{ $t('label.review_link_hint') }}</template></p>
                    </div>
                    <input type="hidden" name="type" :value="notificationAlert.slug">
                    <div class="col-12">
                        <button type="submit" class="db-btn text-white bg-primary">
                            <i class="lab lab-fill-save"></i>
                            <span>{{ $t("label.save") }}</span>
                        </button>
                    </div>
                </form>
            </div>
            <div class="db-card-body" v-if="notificationAlert.slug === 'push_notification'">
                <form class="row" @submit.prevent="save(notificationAlert.slug, index)"
                    :id="'formElem_' + notificationAlert.slug + index">
                    <!-- The till's two messages and the incomplete-order reminder are SMS only, so they are left off this tab. -->
                    <div class="col-12 xl:col-6" v-for="notification in notificationAlerts.filter(alert => !smsOnly(alert.language))" :key="notification">
                        <div class="flex items-center justify-between mb-3">
                            <label class="capitalize text-sm text-heading">{{ notification.name }}</label>
                            <div class="custom-switch">
                                <input @click="selectCheckbox($event, notificationAlert.slug, notification.id)"
                                    :id="notificationAlert.slug + notification.id" type="checkbox"
                                    :value="notification.push_notification" :name="notificationAlert.slug + notification.id"
                                    :checked="notification.push_notification === enums.switchEnum.ON">
                                <label v-if="notification.push_notification === enums.switchEnum.ON"
                                    :for="notificationAlert.slug + notification.id">{{ $t('label.on') }}</label>
                                <label v-else :for="notificationAlert.slug + notification.id">{{ $t('label.off') }}</label>
                            </div>
                        </div>
                        <textarea :name="notification.id"
                            class="w-full h-14 rounded-lg py-2 px-3 resize-none border transition border-[#EFF0F6] focus-within:border-primary/20">{{ notification.push_notification_message }}</textarea>
                        <p v-if="placeholders(notification.language)" class="text-xs text-text mt-1">{{ $t('label.you_can_use') }} {name}, {order}<template v-if="placeholders(notification.language) === 'link'">, {link} — {link}: {{ $t('label.review_link_hint') }}</template></p>
                    </div>
                    <input type="hidden" name="type" :value="notificationAlert.slug">
                    <div class="col-12">
                        <button type="submit" class="db-btn text-white bg-primary">
                            <i class="lab lab-fill-save"></i>
                            <span>{{ $t("label.save") }}</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>

<script>
import LoadingComponent from "../../components/LoadingComponent";
import alertService from "../../../../services/alertService";
import switchEnum from "../../../../enums/modules/switchEnum";
import { tr as saleTr } from "../../posOrders/posSaleText";

export default {
    name: "NotificationAlertComponent",
    components: { LoadingComponent },
    data() {
        return {
            loading: {
                isActive: false,
            },
            enums: {
                switchEnum: switchEnum,
                notificationAlertObject: [
                    {
                        name: this.$t("label.mail"),
                        slug: "mail"
                    },
                    {
                        name: this.$t("label.sms"),
                        slug: "sms"
                    },
                    {
                        name: this.$t("label.push_notification"),
                        slug: "push_notification"
                    },
                ],
            },
            selectIndex: 0,
            form: {
                license_key: "",
            },
            errors: {},
        };
    },
    mounted() {
        try {
            this.loading.isActive = true;
            this.$store.dispatch("notificationAlert/lists").then((res) => {
                this.loading.isActive = false;
            }).catch((err) => {
                this.loading.isActive = false;
            });
        } catch (err) {
            this.loading.isActive = false;
            alertService.error(err);
        }
    },
    computed: {
        notificationAlerts: function () {
            return this.$store.getters["notificationAlert/lists"];
        },
    },
    methods: {
        saleTr: saleTr,
        // Which placeholders a message's hint lists: 'link' adds {link}, the
        // review link, which only opens once the order is delivered; 'basic'
        // is {name} and {order}; 'receipt' is the till's own list, whose
        // {link} is the sale's private receipt page (SMS only); 'basket' is
        // the incomplete-order reminder's (SMS only); false shows no hint.
        placeholders: function (language) {
            if (language === 'pos_order_message') {
                return 'receipt';
            }
            // The reminder texted to a shopper who left checkout unfinished:
            // {link} reopens their checkout, {name} and {total} are theirs.
            if (language === 'incomplete_order_reminder_message') {
                return 'basket';
            }
            if (['order_delivered_message', 'review_reminder_message'].includes(language)) {
                return 'link';
            }
            if (['order_pending_message', 'order_confirmation_message', 'order_on_the_way_message',
                'order_canceled_message', 'order_rejected_message'].includes(language)) {
                return 'basic';
            }
            return false;
        },
        // Messages that only ever go out as a text: listed on the SMS tab
        // alone, so no one writes an e-mail or push wording nothing will send.
        smsOnly: function (language) {
            return ['pos_order_message', 'pos_customer_message', 'incomplete_order_reminder_message'].includes(language);
        },
        selectActive: function (index) {
            this.selectIndex = index;
        },
        selectCheckbox: function (e, slug, id) {
            document.getElementById(slug + id).value = e.target.checked ? 5 : 10;
        },
        save: function (slug, index) {
            try {
                let form = document.getElementById("formElem_" + slug + index);
                let formDataObj = {};
                [...form.elements].filter((el) => el.tagName !== 'BUTTON').forEach((item) => {
                    formDataObj[item.name] = item.value;
                });

                this.loading.isActive = true;
                this.$store.dispatch("notificationAlert/save", { form: formDataObj }).then((res) => {
                    this.loading.isActive = false;
                    alertService.successFlip(res.config.method === "put" ?? 0, this.$t("menu.notification_alert"));
                    this.errors = {};
                }).catch((err) => {
                    this.loading.isActive = false;
                    this.errors = err.response?.data?.errors ?? {};
                    // Without this a failed save looked exactly like a
                    // successful one that showed no message.
                    alertService.error(err.response?.data?.message ?? this.$t("message.something_went_wrong"));
                });
            } catch (err) {
                this.loading.isActive = false;
                alertService.error(err);
            }
        },
    },
};
</script>
