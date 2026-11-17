<template>
    <LoadingComponent :props="loading" />
    <div class="col-12">
        <div class="db-card">
            <div class="db-card-header border-none">
                <h3 class="db-card-title">{{ $t('menu.wishlist_box') }}</h3>
                <div class="db-card-filter">
                    <button type="button" id="wishlistAdd" class="db-btn py-2 text-white bg-primary" @click="adding = true">
                        <i class="lab lab-line-add-circle"></i>
                        <span>{{ $t('wishlist_box.add') }}</span>
                    </button>
                    <TableLimitComponent :method="list" :search="search" :page="paginationPage" />
                </div>
            </div>

            <p class="px-4 sm:px-5 pt-1 text-xs text-gray-500">{{ $t('wishlist_box.hint') }}</p>

            <div class="p-4 sm:p-5 flex flex-wrap items-center gap-3 border-b border-gray-100">
                <div class="flex items-center h-10 px-3 rounded-md border border-[#EFF0F6] bg-white flex-1 min-w-[14rem] max-w-md">
                    <i class="lab lab-line-search ltr:mr-2 rtl:ml-2"></i>
                    <input id="wishlistSearch" v-model="search.search" type="search" autocomplete="off"
                        :placeholder="$t('wishlist_box.search_placeholder')" class="w-full px-1 text-sm"
                        @input="searchSoon" @keyup.enter="filter" />
                </div>
                <div class="db-field-down-arrow">
                    <select id="wishlistSource" v-model="search.source" @change="filter"
                        :aria-label="$t('wishlist_box.source_all')" class="db-card-filter-select">
                        <option value="all">{{ $t('wishlist_box.source_all') }}</option>
                        <option value="website">{{ $t('wishlist_box.source_website') }}</option>
                        <option value="staff">{{ $t('wishlist_box.source_staff') }}</option>
                    </select>
                </div>
            </div>

            <div class="db-table-responsive">
                <table class="db-table stripe" id="wishlistTable">
                    <thead class="db-table-head">
                        <tr class="db-table-head-tr">
                            <th class="db-table-head-th">{{ $t('wishlist_box.customer') }}</th>
                            <th class="db-table-head-th">{{ $t('wishlist_box.product') }}</th>
                            <th class="db-table-head-th">{{ $t('wishlist_box.note') }}</th>
                            <th class="db-table-head-th">{{ $t('wishlist_box.added') }}</th>
                            <th class="db-table-head-th">{{ $t('label.action') }}</th>
                        </tr>
                    </thead>
                    <tbody class="db-table-body" v-if="rows.length > 0">
                        <tr class="db-table-body-tr" v-for="row in rows" :key="row.key">
                            <td class="db-table-body-td">
                                <p class="font-medium text-heading">{{ row.customer_name }}</p>
                                <!-- A number to ring: on a phone the link dials it. -->
                                <a v-if="row.customer_phone" :href="'tel:' + row.customer_phone" dir="ltr"
                                    class="text-xs text-primary hover:underline">{{ row.customer_phone }}</a>
                            </td>
                            <td class="db-table-body-td">
                                <router-link v-if="productLink(row)" :to="productLink(row)" class="font-medium text-heading hover:text-primary">
                                    {{ row.product_name }}
                                </router-link>
                                <template v-else>
                                    <p class="font-medium text-heading">{{ row.product_name }}</p>
                                    <!-- Typed by hand: something the shop does not list. -->
                                    <p v-if="!row.product_id" class="text-xs text-gray-400">{{ $t('wishlist_box.not_in_list') }}</p>
                                </template>
                            </td>
                            <td class="db-table-body-td">
                                <span class="whitespace-pre-line">{{ row.note || '-' }}</span>
                            </td>
                            <td class="db-table-body-td">
                                <span class="db-table-badge" :class="row.source === 'staff' ? 'bg-blue-100 text-blue-600' : 'bg-pink-100 text-pink-600'">
                                    {{ row.source === 'staff' ? $t('wishlist_box.by_staff') : $t('wishlist_box.from_website') }}
                                </span>
                                <p class="mt-1 text-xs text-gray-500">
                                    {{ row.date }}<span v-if="row.added_by"> · {{ row.added_by }}</span>
                                </p>
                            </td>
                            <td class="db-table-body-td">
                                <!-- A heart a customer pressed is theirs; only
                                     the notes staff typed can be removed here. -->
                                <SmIconDeleteComponent v-if="row.can_delete" @click="destroy(row)" />
                            </td>
                        </tr>
                    </tbody>
                    <tbody class="db-table-body" v-else>
                        <tr class="db-table-body-tr">
                            <td class="db-table-body-td text-center" colspan="5">
                                <div class="p-4 text-lg">{{ $t('wishlist_box.empty') }}</div>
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

    <WishlistAddModalComponent v-if="adding" @close="adding = false" @saved="added" />
</template>

<script>
import LoadingComponent from "../components/LoadingComponent";
import TableLimitComponent from "../components/TableLimitComponent";
import PaginationTextComponent from "../components/pagination/PaginationTextComponent";
import PaginationBox from "../components/pagination/PaginationBox";
import PaginationSMBox from "../components/pagination/PaginationSMBox";
import SmIconDeleteComponent from "../components/buttons/SmIconDeleteComponent";
import WishlistAddModalComponent from "./WishlistAddModalComponent";
import appService from "../../../services/appService";
import alertService from "../../../services/alertService";

// The Wishlist Box (2026-11-16): "make wishlist box where can see customer
// wishlist and manual wishlist can be add". One list of what customers want:
// the hearts they pressed on the website, and the wishes staff note down by
// hand for someone at the counter or on the phone.
export default {
    name: "WishlistBoxComponent",
    components: {
        LoadingComponent,
        TableLimitComponent,
        PaginationTextComponent,
        PaginationBox,
        PaginationSMBox,
        SmIconDeleteComponent,
        WishlistAddModalComponent,
    },
    data() {
        return {
            loading: {
                isActive: false,
            },
            search: {
                paginate: 1,
                page: 1,
                per_page: 10,
                search: "",
                // all | website | staff
                source: "all",
            },
            // The add form is open.
            adding: false,
            searchTimer: null,
        };
    },
    computed: {
        rows: function () {
            return this.$store.getters["wishlistBox/lists"];
        },
        pagination: function () {
            return this.$store.getters["wishlistBox/pagination"];
        },
        paginationPage: function () {
            return this.$store.getters["wishlistBox/page"];
        },
    },
    mounted() {
        this.list();
    },
    methods: {
        list: function (page = 1) {
            this.loading.isActive = true;
            this.search.page = page;

            return this.$store
                .dispatch("wishlistBox/lists", this.search)
                .then(() => {
                    this.loading.isActive = false;
                })
                .catch((err) => {
                    this.loading.isActive = false;
                    // Said out loud: a silent failure leaves an empty table
                    // that reads as "nobody wants anything".
                    alertService.downloadError(err);
                });
        },
        // A new search or source starts again from the first page.
        filter: function () {
            clearTimeout(this.searchTimer);

            return this.list(1);
        },
        searchSoon: function () {
            clearTimeout(this.searchTimer);
            this.searchTimer = setTimeout(() => this.list(1), 400);
        },
        // The product's own page, for a wish about something on the list -
        // for someone who may open product pages. This box is given to every
        // staff role and the Products pages are not: a cashier who followed
        // the link was turned away by the route guard, so they get the name.
        productLink: function (row) {
            return row.product_id && appService.permissionChecker("products")
                ? { name: "admin.product.show", params: { id: row.product_id } }
                : null;
        },
        destroy: function (row) {
            if (!row.can_delete) {
                return;
            }

            appService.destroyConfirmation().then(() => {
                this.loading.isActive = true;
                this.$store.dispatch("wishlistBox/destroy", { id: row.id, search: this.search }).then(() => {
                    this.loading.isActive = false;
                    alertService.success(this.$t("wishlist_box.deleted"));
                }).catch((err) => {
                    this.loading.isActive = false;
                    alertService.downloadError(err);
                });
            }).catch(() => {
                this.loading.isActive = false;
            });
        },
        added: function () {
            this.adding = false;
            alertService.success(this.$t("wishlist_box.saved"));
            this.list(1);
        },
    },
};
</script>
