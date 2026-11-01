<template>
    <LoadingComponent :props="loading" />
    <div class="col-12">
        <div class="db-card">
            <div class="db-card-header border-none">
                <h3 class="db-card-title">{{ $t("menu.customer_follow_up") }}</h3>
                <div class="db-card-filter">
                    <TableLimitComponent :method="list" :search="props.search" :page="paginationPage" />
                    <div class="dropdown-group">
                        <ExportComponent />
                        <div class="dropdown-list db-card-filter-dropdown-list">
                            <PrintComponent :props="printObj" />
                            <ExcelComponent :method="xls" />
                        </div>
                    </div>
                    <router-link :to="{ name: 'admin.customerMessage', query: { audience: props.search.group } }"
                        class="db-btn py-2 text-white bg-primary">
                        <i class="lab lab-line-sms lab-font-size-16"></i>
                        <span>{{ $t('button.sms_this_group') }}</span>
                    </router-link>
                </div>
            </div>

            <!-- The owner's rule (2026-10-29): one person in one list only -
                 last bought 7-14, 14-30 or 30+ days ago. Regular is separate. -->
            <div class="p-4 sm:p-5 flex flex-wrap items-center gap-3 border-b border-gray-100">
                <button type="button" v-for="tab in tabs" :key="tab.group"
                    class="follow-up-tab db-table-badge"
                    :class="props.search.group === tab.group ? 'bg-primary text-white' : 'bg-gray-100 text-gray-600'"
                    @click="selectGroup(tab.group)">
                    {{ $t(tab.label) }} &middot; {{ summary[tab.group] || 0 }}
                </button>
                <span class="text-sm text-gray-500">{{ $t('label.never_bought') }}: {{ summary.never_bought || 0 }}</span>
            </div>
            <p class="px-4 sm:px-5 pt-3 text-xs text-gray-500">{{ $t('label.follow_up_hint') }}</p>

            <form class="p-4 sm:p-5 flex flex-wrap items-end gap-3" @submit.prevent="search">
                <div class="col-12 sm:col-6 md:col-4 xl:col-3">
                    <label for="followUpSearch" class="db-field-title after:hidden">{{ $t('label.search_name_or_phone') }}</label>
                    <input id="followUpSearch" v-model="props.search.search" type="text" class="db-field-control" />
                </div>
                <div class="col-12 sm:col-6 md:col-4 xl:col-3">
                    <label for="followUpSort" class="db-field-title after:hidden">{{ $t('label.sort_by') }}</label>
                    <!-- An empty value means the tab's own order (longest gap first;
                         Regular: most active lately), which is what the API does
                         when no sort is sent. -->
                    <select id="followUpSort" v-model="props.search.sort" class="db-field-control" @change="list()">
                        <option value="">{{ $t('label.sort_gap') }}</option>
                        <option value="spent">{{ $t('label.sort_spent') }}</option>
                        <option value="purchases">{{ $t('label.sort_purchases') }}</option>
                    </select>
                </div>
                <div class="flex flex-wrap gap-3">
                    <button class="db-btn py-2 text-white bg-primary">
                        <i class="lab lab-line-search lab-font-size-16"></i>
                        <span>{{ $t("button.search") }}</span>
                    </button>
                    <button type="button" class="db-btn py-2 text-white bg-gray-600" @click="clear">
                        <i class="lab lab-line-cross lab-font-size-22"></i>
                        <span>{{ $t("button.clear") }}</span>
                    </button>
                </div>
            </form>

            <div class="db-table-responsive">
                <table class="db-table stripe" id="print">
                    <thead class="db-table-head">
                        <tr class="db-table-head-tr">
                            <th class="db-table-head-th">{{ $t("label.customer") }}</th>
                            <th class="db-table-head-th">{{ $t("label.phone") }}</th>
                            <th class="db-table-head-th">{{ $t("label.last_purchase") }}</th>
                            <th class="db-table-head-th">{{ $t("label.days_since") }}</th>
                            <th class="db-table-head-th">{{ $t("label.purchases") }}</th>
                            <th class="db-table-head-th">{{ $t("label.spent") }}</th>
                            <th class="db-table-head-th">{{ $t("label.last_note") }}</th>
                            <th class="db-table-head-th">{{ $t("label.last_sms") }}</th>
                            <th class="db-table-head-th hidden-print">{{ $t("label.action") }}</th>
                        </tr>
                    </thead>
                    <tbody class="db-table-body" v-if="rows.length > 0">
                        <tr class="db-table-body-tr" v-for="row in rows" :key="row.id">
                            <td class="db-table-body-td">
                                {{ textShortener(row.name, 20) }}
                                <!-- is_guest is the Ask enum (YES 5 / NO 10): both are
                                     truthy, so it must be compared, never just tested. -->
                                <span class="db-table-badge bg-gray-100 text-gray-600" v-if="row.is_guest === enums.askEnum.YES">{{ $t('label.guest') }}</span>
                            </td>
                            <td class="db-table-body-td">
                                <div class="flex items-center gap-2">
                                    <span dir="ltr">{{ row.country_code }}{{ row.phone }}</span>
                                    <a v-if="row.dial" :href="'tel:+' + row.dial" class="db-table-action">
                                        <i class="lab lab-line-call-calling lab-font-size-14"></i>
                                    </a>
                                    <a v-if="row.dial" :href="'https://wa.me/' + row.dial" target="_blank" rel="noopener" class="db-table-action">
                                        <svg viewBox="0 0 24 24" fill="currentColor" class="follow-up-wa-icon" width="14" height="14" aria-hidden="true">
                                            <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51a12.8 12.8 0 0 0-.57-.01c-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347M12.05 21.785h-.004a9.87 9.87 0 0 1-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 0 1-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 0 1 2.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0 0 12.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 0 0 5.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 0 0-3.48-8.413" />
                                        </svg>
                                    </a>
                                </div>
                            </td>
                            <td class="db-table-body-td">{{ row.last_purchase_at ?? '-' }}</td>
                            <td class="db-table-body-td">{{ row.days_since ?? '-' }}</td>
                            <td class="db-table-body-td">{{ row.purchase_count }}</td>
                            <td class="db-table-body-td">{{ row.purchase_total }}</td>
                            <td class="db-table-body-td">
                                <span v-if="row.last_note">
                                    {{ textShortener(row.last_note.note, 30) }}
                                    <span class="block text-xs text-gray-500">{{ $t(channelLabel(row.last_note.channel)) }} &middot; {{ row.last_note.created_at }}</span>
                                </span>
                                <span v-else class="text-gray-400">{{ $t('label.no_notes_yet') }}</span>
                            </td>
                            <td class="db-table-body-td">{{ row.last_sms_at ?? '-' }}</td>
                            <td class="db-table-body-td hidden-print">
                                <button type="button" class="db-table-action edit" @click="openNote(row)">
                                    <i class="lab lab-line-edit"></i>
                                    <span class="db-tooltip">{{ $t('button.add_note') }}</span>
                                </button>
                            </td>
                        </tr>
                    </tbody>
                    <tbody class="db-table-body" v-else>
                        <tr class="db-table-body-tr">
                            <td class="db-table-body-td text-center" colspan="9">
                                <div class="p-4">
                                    <div class="max-w-[300px] mx-auto mt-2">
                                        <img class="w-full h-full" :src="ENV.API_URL + '/images/default/not-found/not_found.png'" alt="Not Found">
                                    </div>
                                    <span class="block mt-3 text-lg">{{ $t('message.no_data_found') }}</span>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="flex items-center justify-between border-t border-gray-200 bg-white px-4 py-6" v-if="rows.length > 0">
                <PaginationSMBox :pagination="pagination" :method="list" />
                <div class="hidden sm:flex sm:flex-1 sm:items-center sm:justify-between">
                    <PaginationTextComponent :props="{ page: paginationPage }" />
                    <PaginationBox :pagination="pagination" :method="list" />
                </div>
            </div>
        </div>
    </div>

    <FollowUpNoteModal v-if="noteModalActive" :customer="activeCustomer" :show="noteModalActive" @close="closeNote" @saved="onNoteSaved" />
</template>
<script>
import LoadingComponent from "../components/LoadingComponent";
import PaginationTextComponent from "../components/pagination/PaginationTextComponent";
import PaginationBox from "../components/pagination/PaginationBox";
import PaginationSMBox from "../components/pagination/PaginationSMBox";
import TableLimitComponent from "../components/TableLimitComponent";
import ExportComponent from "../components/buttons/export/ExportComponent";
import PrintComponent from "../components/buttons/export/PrintComponent";
import ExcelComponent from "../components/buttons/export/ExcelComponent";
import FollowUpNoteModal from "./FollowUpNoteModal";
import appService from "../../../services/appService";
import alertService from "../../../services/alertService";
import askEnum from "../../../enums/modules/askEnum";
import ENV from "../../../config/env";

export default {
    name: "CustomerFollowUpComponent",
    components: {
        LoadingComponent,
        TableLimitComponent,
        PaginationSMBox,
        PaginationBox,
        PaginationTextComponent,
        ExportComponent,
        PrintComponent,
        ExcelComponent,
        FollowUpNoteModal,
    },
    data() {
        return {
            loading: {
                isActive: false,
            },
            printObj: {
                id: "print",
                popTitle: this.$t("menu.customer_follow_up"),
            },
            props: {
                search: {
                    paginate: 1,
                    page: 1,
                    per_page: 10,
                    group: "lapsed_7",
                    search: "",
                    sort: "",
                },
            },
            // label.follow_up_* keys already exist in en.json (Task 3).
            tabs: [
                { group: "lapsed_7", label: "label.follow_up_lapsed_7" },
                { group: "lapsed_14", label: "label.follow_up_lapsed_14" },
                { group: "lapsed_30", label: "label.follow_up_lapsed_30" },
                { group: "regular", label: "label.follow_up_regular" },
            ],
            channels: [
                { id: 1, label: "label.channel_call" },
                { id: 2, label: "label.channel_whatsapp" },
                { id: 3, label: "label.channel_sms" },
                { id: 4, label: "label.channel_other" },
            ],
            noteModalActive: false,
            activeCustomer: null,
            enums: {
                askEnum: askEnum,
            },
            ENV: ENV,
        };
    },
    mounted() {
        // Summary loads once; it does not change when a note is saved, only
        // when the group membership itself changes (a purchase, a new day).
        this.$store.dispatch("customerFollowUp/summary").then().catch();
        this.list();
    },
    computed: {
        rows: function () {
            return this.$store.getters["customerFollowUp/lists"];
        },
        pagination: function () {
            return this.$store.getters["customerFollowUp/pagination"];
        },
        paginationPage: function () {
            return this.$store.getters["customerFollowUp/page"];
        },
        summary: function () {
            return this.$store.getters["customerFollowUp/summary"];
        },
    },
    methods: {
        textShortener: function (text, number = 30) {
            return appService.textShortener(text, number);
        },
        channelLabel(channel) {
            const found = this.channels.find((item) => item.id === channel);
            return found ? found.label : "label.channel_other";
        },
        selectGroup: function (group) {
            this.props.search.group = group;
            this.list();
        },
        search: function () {
            this.list();
        },
        clear: function () {
            // Back to the tab's own order on page one, as the other lists' Clear does.
            this.props.search.search = "";
            this.props.search.sort = "";
            this.list();
        },
        list: function (page = 1) {
            this.loading.isActive = true;
            this.props.search.page = page;
            this.$store
                .dispatch("customerFollowUp/lists", this.props.search)
                .then((res) => {
                    this.loading.isActive = false;
                })
                .catch((err) => {
                    this.loading.isActive = false;
                    // Said out loud: a silent failure leaves an empty table
                    // that reads as "nobody to call today".
                    alertService.downloadError(err);
                });
        },
        xls: function () {
            this.loading.isActive = true;
            this.$store
                .dispatch("customerFollowUp/export", this.props.search)
                .then((res) => {
                    this.loading.isActive = false;
                    const blob = new Blob([res.data], {
                        type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
                    });
                    const link = document.createElement("a");
                    link.href = URL.createObjectURL(blob);
                    link.download = this.$t("menu.customer_follow_up") + ".xlsx";
                    link.click();
                    URL.revokeObjectURL(link.href);
                })
                .catch((err) => {
                    this.loading.isActive = false;
                    alertService.downloadError(err);
                });
        },
        openNote: function (row) {
            this.activeCustomer = row;
            this.noteModalActive = true;
        },
        closeNote: function () {
            this.noteModalActive = false;
            this.activeCustomer = null;
        },
        onNoteSaved: function (note) {
            // Updates the row in place; saving a note never changes group
            // membership, so there is nothing to reload.
            const row = this.rows.find((item) => item.id === this.activeCustomer.id);
            if (row) {
                row.last_note = note;
            }
        },
    },
};
</script>
<style scoped>
@media print {
    .hidden-print {
        display: none !important;
    }
}

.follow-up-wa-icon {
    display: inline-block;
}
</style>
