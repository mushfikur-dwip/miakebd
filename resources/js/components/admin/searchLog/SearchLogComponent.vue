<template>
    <LoadingComponent :props="loading" />
    <div class="col-12">
        <div class="db-card">
            <div class="db-card-header border-none">
                <h3 class="db-card-title">{{ $t("menu.customer_searches") }}</h3>
                <div class="db-card-filter">
                    <TableLimitComponent :method="list" :search="props.search" :page="paginationPage" />
                </div>
            </div>

            <p class="px-4 sm:px-5 pt-3 text-xs text-gray-500">{{ $t('message.customer_searches_hint') }}</p>

            <div class="p-4 sm:p-5 flex flex-wrap items-center gap-3 border-b border-gray-100">
                <label class="flex items-center gap-2 text-sm cursor-pointer">
                    <input type="checkbox" :checked="props.search.guessed === 1" @change="toggleGuessed($event)" />
                    <span>{{ $t('label.only_guessed') }}</span>
                </label>
            </div>

            <div class="db-table-responsive">
                <table class="db-table stripe" id="print">
                    <thead class="db-table-head">
                        <tr class="db-table-head-tr">
                            <th class="db-table-head-th">{{ $t("label.search_term") }}</th>
                            <th class="db-table-head-th">{{ $t("label.times_searched") }}</th>
                            <th class="db-table-head-th">{{ $t("label.results_count") }}</th>
                            <th class="db-table-head-th">{{ $t("label.matched") }}</th>
                            <th class="db-table-head-th">{{ $t("label.last_searched") }}</th>
                            <th class="db-table-head-th hidden-print">{{ $t("label.action") }}</th>
                        </tr>
                    </thead>
                    <tbody class="db-table-body" v-if="rows.length > 0">
                        <tr class="db-table-body-tr" v-for="row in rows" :key="row.id">
                            <td class="db-table-body-td">{{ row.term }}</td>
                            <td class="db-table-body-td">{{ row.searches }}</td>
                            <td class="db-table-body-td">{{ row.results }}</td>
                            <td class="db-table-body-td">
                                <span class="db-table-badge" :class="matchClass(row.match)">{{ $t(matchLabel(row.match)) }}</span>
                            </td>
                            <td class="db-table-body-td">{{ row.last_searched_at ?? '-' }}</td>
                            <td class="db-table-body-td hidden-print">
                                <div class="flex justify-start items-center gap-1.5">
                                    <a :href="tryUrl(row)" target="_blank" rel="noopener" class="db-table-action">
                                        <i class="lab lab-line-search lab-font-size-14"></i>
                                        <span class="db-tooltip">{{ $t('button.try_search') }}</span>
                                    </a>
                                    <SmIconDeleteComponent @click="destroy(row.id)" />
                                </div>
                            </td>
                        </tr>
                    </tbody>
                    <tbody class="db-table-body" v-else>
                        <tr class="db-table-body-tr">
                            <td class="db-table-body-td text-center" colspan="6">
                                <div class="p-4">
                                    <div class="max-w-[300px] mx-auto mt-2">
                                        <img class="w-full h-full" :src="ENV.API_URL + '/images/default/not-found/not_found.png'" alt="Not Found">
                                    </div>
                                    <span class="d-block mt-3 text-lg">{{ $t('message.no_data_found') }}</span>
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
</template>
<script>
import LoadingComponent from "../components/LoadingComponent";
import PaginationTextComponent from "../components/pagination/PaginationTextComponent";
import PaginationBox from "../components/pagination/PaginationBox";
import PaginationSMBox from "../components/pagination/PaginationSMBox";
import TableLimitComponent from "../components/TableLimitComponent";
import SmIconDeleteComponent from "../components/buttons/SmIconDeleteComponent";
import appService from "../../../services/appService";
import alertService from "../../../services/alertService";
import ENV from "../../../config/env";

export default {
    name: "SearchLogComponent",
    components: {
        LoadingComponent,
        TableLimitComponent,
        PaginationSMBox,
        PaginationBox,
        PaginationTextComponent,
        SmIconDeleteComponent,
    },
    data() {
        return {
            loading: {
                isActive: false,
            },
            props: {
                search: {
                    paginate: 1,
                    page: 1,
                    per_page: 10,
                    guessed: 1,
                },
            },
            ENV: ENV,
        };
    },
    mounted() {
        this.list();
    },
    computed: {
        rows: function () {
            return this.$store.getters["searchLog/lists"];
        },
        pagination: function () {
            return this.$store.getters["searchLog/pagination"];
        },
        paginationPage: function () {
            return this.$store.getters["searchLog/page"];
        },
    },
    methods: {
        // SearchMatch::EXACT / LOOSE / NONE (App\Enums\SearchMatch), as
        // strings on the wire - see SearchLogResource.
        matchLabel: function (match) {
            if (match === "exact") {
                return "label.match_exact";
            }
            if (match === "loose") {
                return "label.match_loose";
            }
            return "label.match_none";
        },
        matchClass: function (match) {
            if (match === "exact") {
                return "bg-green-100 text-green-600";
            }
            if (match === "loose") {
                return "bg-yellow-100 text-yellow-600";
            }
            return "bg-red-100 text-red-600";
        },
        tryUrl: function (row) {
            return ENV.API_URL + "/product?name=" + encodeURIComponent(row.term);
        },
        toggleGuessed: function (event) {
            this.props.search.guessed = event.target.checked ? 1 : 0;
            this.list();
        },
        list: function (page = 1) {
            this.loading.isActive = true;
            this.props.search.page = page;
            this.$store
                .dispatch("searchLog/lists", this.props.search)
                .then((res) => {
                    this.loading.isActive = false;
                })
                .catch((err) => {
                    this.loading.isActive = false;
                    // Said out loud: a silent failure leaves an empty table
                    // that reads as "nobody searched for anything".
                    alertService.downloadError(err);
                });
        },
        destroy: function (id) {
            appService.destroyConfirmation().then((res) => {
                try {
                    this.loading.isActive = true;
                    this.$store.dispatch('searchLog/destroy', { id: id, search: this.props.search }).then((res) => {
                        this.loading.isActive = false;
                        alertService.successFlip(null, this.$t('menu.customer_searches'));
                    }).catch((err) => {
                        this.loading.isActive = false;
                        alertService.downloadError(err);
                    })
                } catch (err) {
                    this.loading.isActive = false;
                    alertService.downloadError(err);
                }
            }).catch((err) => {
                this.loading.isActive = false;
            })
        },
    },
};
</script>
