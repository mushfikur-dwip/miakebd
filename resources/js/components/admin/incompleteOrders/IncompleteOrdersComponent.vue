<template>
    <LoadingComponent :props="loading" />
    <div class="col-12">
        <div class="db-card">
            <div class="db-card-header border-none">
                <h3 class="db-card-title">{{ $t("menu.incomplete_orders") }}</h3>
            </div>

            <!-- Tab bar with live counts; switching tabs always restarts at page 1,
                 the same as the follow-up page's group buttons. -->
            <div class="p-4 sm:p-5 flex flex-wrap items-center gap-3 border-b border-gray-100">
                <button type="button" v-for="tab in tabs" :key="tab.id"
                    class="incomplete-orders-tab db-table-badge"
                    :class="search.tab === tab.id ? 'bg-primary text-white' : 'bg-gray-100 text-gray-600'"
                    @click="selectTab(tab.id)">
                    {{ $t(tab.label) }} &middot; {{ summary[tab.id] || 0 }}
                </button>
            </div>

            <!-- What the automatic reminder texts of the last weeks brought
                 back. Nothing until the first one has gone out. -->
            <p class="incomplete-orders-sms-summary px-4 sm:px-5 pt-4 text-sm text-gray-600" v-if="smsSummaryText">
                {{ smsSummaryText }}
            </p>

            <form class="p-4 sm:p-5 flex flex-wrap items-end gap-3" @submit.prevent="runSearch">
                <div class="col-12 sm:col-6 md:col-4 xl:col-3">
                    <label for="incompleteOrdersSearch" class="db-field-title after:hidden">{{ $t("label.search") }}</label>
                    <input id="incompleteOrdersSearch" class="db-field-control" type="text" :value="search.search"
                        @input="onSearchInput($event.target.value)" />
                </div>
            </form>

            <div class="p-4 sm:p-5 grid grid-cols-1 gap-4" v-if="leads.length > 0">
                <div class="incomplete-orders-card rounded-lg border border-gray-200 p-4" v-for="lead in leads" :key="lead.id">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-semibold">{{ lead.name }}</span>
                                <span class="db-table-badge bg-gray-100 text-gray-600" v-if="lead.is_guest === true">{{ $t('label.guest') }}</span>
                                <span class="db-table-badge bg-gray-100 text-gray-600" v-else-if="lead.is_guest === false">{{ $t('label.customer') }}</span>
                                <router-link v-if="lead.order" :to="orderLink(lead.order)"
                                    class="db-table-badge bg-green-100 text-green-700">
                                    {{ $t('label.lead_tab_ordered') }} &middot; {{ lead.order.serial }}
                                </router-link>
                            </div>
                            <span class="text-xs text-gray-500" v-if="agoText(lead.last_seen_at)">{{ agoText(lead.last_seen_at) }}</span>
                        </div>
                        <span class="incomplete-orders-step db-table-badge bg-amber-100 text-amber-700">{{ $t(stepLabel(lead.step)) }}</span>
                    </div>

                    <!-- The automatic reminder text: sent and when, link
                         opened, or not sent and why. -->
                    <div class="mt-2 flex flex-wrap items-center gap-2" v-if="lead.sms">
                        <span v-for="tag in smsTags(lead.sms)" :key="tag.key"
                            class="incomplete-orders-sms db-table-badge inline-flex items-center gap-1" :class="tag.tone">
                            <i :class="tag.icon" aria-hidden="true"></i>
                            <span>{{ tag.text }}</span>
                        </span>
                    </div>

                    <div class="mt-3 flex items-center gap-2" dir="ltr">
                        <span>{{ lead.phone }}</span>
                        <a v-if="lead.dial" :href="lead.dial" class="db-table-action">
                            <i class="fa-solid fa-phone" aria-hidden="true"></i>
                        </a>
                        <a v-if="lead.whatsapp" :href="lead.whatsapp" target="_blank" rel="noopener" class="db-table-action inline-flex items-center gap-1">
                            <i class="fa-brands fa-whatsapp" aria-hidden="true"></i>
                            <span class="text-xs">{{ $t('label.whatsapp') }}</span>
                        </a>
                    </div>

                    <p class="mt-2 text-sm text-gray-600" v-if="lead.city || lead.state || lead.address">
                        <span class="text-gray-400">{{ $t('label.address') }}:</span>
                        {{ [lead.city, lead.state].filter(Boolean).join(', ') }}
                        <span v-if="lead.address"> - {{ lead.address }}</span>
                    </p>

                    <div class="mt-3">
                        <div class="text-sm font-medium text-gray-600">{{ $t('label.basket') }}</div>
                        <ul class="text-sm text-gray-700" v-if="lead.items && lead.items.length > 0">
                            <li v-for="(item, index) in lead.items" :key="index">{{ basketLine(item) }}</li>
                        </ul>
                        <p class="text-sm text-gray-400" v-else>{{ $t('label.no_items') }}</p>
                        <p class="text-sm font-semibold mt-1">{{ $t('label.total') }}: {{ lead.total }}</p>
                    </div>

                    <div class="mt-4 grid gap-3 sm:grid-cols-2">
                        <div>
                            <label class="db-field-title after:hidden">{{ $t('label.status') }}</label>
                            <select class="db-field-control" v-model.number="lead.status" @change="saveStatus(lead)">
                                <option v-for="status in statusOptions" :key="status" :value="status">{{ $t(statusLabel(status)) }}</option>
                            </select>
                        </div>
                        <div>
                            <label class="db-field-title after:hidden">{{ $t('label.note') }}</label>
                            <textarea class="db-field-control" rows="2" v-model="lead.note" @blur="saveNote(lead)"></textarea>
                        </div>
                    </div>
                </div>
            </div>
            <div class="p-4 sm:p-5" v-else>
                <span class="text-gray-500">{{ $t('message.no_data_found') }}</span>
            </div>

            <div class="flex items-center justify-between border-t border-gray-200 bg-white px-4 py-6" v-if="leads.length > 0">
                <PaginationSMBox :pagination="pagination" :method="load" />
                <div class="hidden sm:flex sm:flex-1 sm:items-center sm:justify-between">
                    <PaginationTextComponent :props="{ page: page }" />
                    <PaginationBox :pagination="pagination" :method="load" />
                </div>
            </div>
        </div>
    </div>
</template>
<script>
import axios from "axios";
import LoadingComponent from "../components/LoadingComponent";
import PaginationTextComponent from "../components/pagination/PaginationTextComponent";
import PaginationBox from "../components/pagination/PaginationBox";
import PaginationSMBox from "../components/pagination/PaginationSMBox";
import alertService from "../../../services/alertService";
import { timeAgo } from "../../../services/steadfastCourier";
import { smsBadges, clockText } from "../../../services/leadSms";

// The Incomplete Orders worklist (Task 5 of 2026-11-23-incomplete-orders).
// Reads the Task 4 API directly through axios - no Vuex module - so this
// page stays out of store/index.js, which another session is editing.
export default {
    name: "IncompleteOrdersComponent",
    components: {
        LoadingComponent,
        PaginationSMBox,
        PaginationBox,
        PaginationTextComponent,
    },
    data() {
        return {
            loading: {
                isActive: false,
            },
            search: {
                tab: "open",
                search: "",
                page: 1,
                per_page: 20,
            },
            leads: [],
            pagination: {},
            page: {},
            summary: {
                open: 0,
                ordered: 0,
                closed: 0,
                all: 0,
                sms: { days: 30, sent: 0, opened: 0, ordered: 0 },
            },
            tabs: [
                { id: "open", label: "label.lead_tab_open" },
                { id: "ordered", label: "label.lead_tab_ordered" },
                { id: "closed", label: "label.lead_tab_closed" },
                { id: "all", label: "label.lead_tab_all" },
            ],
            statusOptions: [1, 2, 3, 4],
            // A plain debounce timer for the search box - about the same wait as
            // the storefront autosave uses, long enough that fast typing does not
            // send a request per keystroke.
            searchTimer: null,
        };
    },
    mounted() {
        this.loadSummary();
        this.load();
    },
    computed: {
        // "Reminder SMS, last 30 days: 34 sent · 12 opened the link · 5 ordered
        // afterwards" - blank until one has gone out, so a shop with the
        // reminder switched off sees no line of zeros.
        smsSummaryText() {
            const sms = this.summary ? this.summary.sms : null;
            if (!sms || !(Number(sms.sent) > 0)) {
                return "";
            }
            return this.$t("label.lead_sms_summary", {
                days: sms.days,
                sent: sms.sent,
                opened: sms.opened,
                ordered: sms.ordered,
            });
        },
    },
    methods: {
        // The reminder text's tags for one card (services/leadSms.js decides
        // which; this adds the words, the colour and the icon).
        smsTags(sms) {
            const looks = {
                info: { tone: "bg-blue-100 text-blue-700", icon: "fa-solid fa-circle-check" },
                good: { tone: "bg-green-100 text-green-700", icon: "fa-solid fa-user-check" },
                bad: { tone: "bg-red-100 text-red-700", icon: "fa-solid fa-triangle-exclamation" },
            };
            return smsBadges(sms).map((badge) => ({
                key: badge.key,
                text: this.$t(badge.key, { time: clockText(badge.at), reason: badge.detail || "" }),
                tone: looks[badge.tone].tone,
                icon: looks[badge.tone].icon,
            }));
        },
        stepLabel(step) {
            return "label.lead_step_" + step;
        },
        statusLabel(status) {
            return "label.lead_status_" + status;
        },
        // "name (variation) × qty" - no translation, it is the shopper's own
        // basket text, not UI copy.
        basketLine(item) {
            const variation = item.variation ? ` (${item.variation})` : "";
            return `${item.name}${variation} × ${item.quantity}`;
        },
        // Same decision as SoldBeyondStockComponent's orderLink(): a matched
        // POS till sale opens in the till's own order view, never the online one.
        orderLink(order) {
            return order.type === "pos"
                ? { name: "admin.pos.orders.show", params: { id: order.id } }
                : { name: "admin.order.show", params: { id: order.id } };
        },
        agoText(iso) {
            const ago = timeAgo(iso);
            return ago ? this.$t(ago[0], ago[1]) : "";
        },
        load(page = 1) {
            this.loading.isActive = true;
            this.search.page = page;
            axios
                .get("admin/incomplete-orders", { params: this.search })
                .then((res) => {
                    // Each lead keeps its own note baseline, so a blur that
                    // never touched the textarea saves nothing.
                    this.leads = (res.data.data || []).map((lead) => ({ ...lead, _noteOriginal: lead.note }));
                    this.pagination = res.data;
                    this.page = {
                        from: res.data.meta ? res.data.meta.from : null,
                        to: res.data.meta ? res.data.meta.to : null,
                        total: res.data.meta ? res.data.meta.total : null,
                    };
                    this.loading.isActive = false;
                })
                .catch((err) => {
                    this.loading.isActive = false;
                    // A silent failure here reads as "nobody abandoned a cart
                    // today", which is never true.
                    alertService.downloadError(err);
                });
        },
        loadSummary() {
            axios
                .get("admin/incomplete-orders/summary")
                .then((res) => {
                    this.summary = res.data.data;
                })
                .catch((err) => {
                    alertService.downloadError(err);
                });
        },
        selectTab(tab) {
            this.search.tab = tab;
            this.load(1);
        },
        onSearchInput(value) {
            this.search.search = value;
            clearTimeout(this.searchTimer);
            this.searchTimer = setTimeout(() => this.load(1), 400);
        },
        runSearch() {
            clearTimeout(this.searchTimer);
            this.load(1);
        },
        saved() {
            this.loadSummary();
            alertService.success(this.$t("label.lead_saved"));
        },
        saveStatus(lead) {
            axios
                .patch("admin/incomplete-orders/" + lead.id, { status: lead.status })
                .then((res) => {
                    // Merge only what this request changed. The two saves can be in
                    // flight together (status picked, then the note blurred before
                    // the status PATCH returns, or the other way round) - merging
                    // the whole response here would let a stale status or note from
                    // one request silently overwrite what the other just saved.
                    const data = res.data.data || {};
                    lead.status = data.status;
                    lead.handled_by_name = data.handled_by_name;
                    this.saved();
                })
                .catch((err) => {
                    alertService.downloadError(err);
                });
        },
        saveNote(lead) {
            if (lead.note === lead._noteOriginal) {
                return;
            }
            axios
                .patch("admin/incomplete-orders/" + lead.id, { note: lead.note })
                .then((res) => {
                    // Mirrors saveStatus: merge only the note and who handled it.
                    const data = res.data.data || {};
                    lead.note = data.note;
                    lead.handled_by_name = data.handled_by_name;
                    lead._noteOriginal = lead.note;
                    this.saved();
                })
                .catch((err) => {
                    alertService.downloadError(err);
                });
        },
    },
};
</script>
