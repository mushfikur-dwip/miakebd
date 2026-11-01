<template>
    <LoadingComponent :props="loading" />
    <div class="col-12">
        <div class="db-card">
            <div class="db-card-header border-none">
                <h3 class="db-card-title">{{ $t('label.sold_beyond_stock') }}</h3>
                <div class="db-card-filter">
                    <MonthFilterComponent :search="search" :method="load" />
                    <div class="db-field-down-arrow">
                        <select id="soldBeyondBranch" v-model="search.outlet_id" @change="load" class="db-card-filter-select"
                            :aria-label="$t('label.branch')">
                            <option value="">{{ $t('label.all_branch') }}</option>
                            <option :value="0">{{ $t('label.online') }}</option>
                            <option v-for="outlet in outlets" :key="outlet.id" :value="outlet.id">{{ outlet.name }}</option>
                        </select>
                    </div>
                </div>
            </div>
            <!-- What this page counts, in one line under the title. -->
            <p class="px-5 -mt-2 mb-4 text-sm text-gray-500">{{ $t('message.sold_beyond_stock_help') }}</p>

            <div class="db-table-responsive">
                <table class="db-table stripe">
                    <thead class="db-table-head">
                        <tr class="db-table-head-tr">
                            <th class="db-table-head-th">{{ $t('label.product') }}</th>
                            <th class="db-table-head-th">{{ $t('label.sku') }}</th>
                            <th class="db-table-head-th">{{ $t('label.units_beyond_stock') }}</th>
                            <th class="db-table-head-th">{{ $t('label.orders') }}</th>
                        </tr>
                    </thead>
                    <tbody class="db-table-body" v-if="items.length > 0">
                        <template v-for="item in items" :key="key(item)">
                            <tr class="db-table-body-tr cursor-pointer" @click="toggle(item)" :aria-expanded="open === key(item)">
                                <td class="db-table-body-td">
                                    <i class="fa-solid text-xs text-gray-400 ltr:mr-1.5 rtl:ml-1.5" aria-hidden="true"
                                        :class="open === key(item) ? 'fa-chevron-down' : 'fa-chevron-right'"></i>
                                    {{ item.product_name }}
                                    <span v-if="item.variation_names" class="text-gray-500"> ({{ item.variation_names }})</span>
                                    <!-- Stock never entered: sold beyond stock on almost every sale. -->
                                    <span v-if="!item.counted"
                                        class="ltr:ml-1.5 rtl:mr-1.5 inline-block whitespace-nowrap rounded px-1.5 py-0.5 text-[10px] font-medium text-gray-600 bg-gray-100">
                                        {{ $t('label.stock_not_counted') }}
                                    </span>
                                </td>
                                <td class="db-table-body-td">{{ item.sku || '-' }}</td>
                                <td class="db-table-body-td font-semibold text-red-600">{{ item.units }}</td>
                                <td class="db-table-body-td">{{ item.orders }}</td>
                            </tr>
                            <!-- The item's orders: each opens its own order page. -->
                            <tr v-if="open === key(item)" class="db-table-body-tr">
                                <td class="db-table-body-td bg-gray-50" colspan="4">
                                    <p v-if="ordersLoading" class="text-sm text-gray-500">{{ $t('label.loading') }}…</p>
                                    <p v-else-if="orders.length === 0" class="text-sm text-gray-500">{{ $t('message.no_data_found') }}</p>
                                    <ul v-else class="flex flex-col gap-1.5 text-sm">
                                        <li v-for="order in orders" :key="order.order_id" class="flex flex-wrap items-center gap-x-3 gap-y-1">
                                            <router-link :to="orderLink(order)" class="font-medium text-primary">
                                                #{{ order.order_serial_no }}
                                            </router-link>
                                            <span class="text-gray-500">{{ order.order_datetime }}</span>
                                            <span>{{ order.branch_name || $t('label.online') }}</span>
                                            <span class="font-semibold text-red-600">
                                                {{ $t('message.order_sold_beyond_stock', { n: order.units }) }}
                                            </span>
                                        </li>
                                    </ul>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                    <tbody class="db-table-body" v-else>
                        <tr class="db-table-body-tr">
                            <td class="db-table-body-td text-center" colspan="4">{{ $t('message.no_data_found') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</template>

<script>
import LoadingComponent from "../components/LoadingComponent";
import MonthFilterComponent from "../components/MonthFilterComponent";
import alertService from "../../../services/alertService";
import monthService from "../../../services/monthService";
import statusEnum from "../../../enums/modules/statusEnum";

/**
 * Sold beyond stock (2026-10-31): which items were sold past recorded stock -
 * at the till and on the website - how many units, in how many orders. A row
 * opens its orders, each linking to its own order page. Opens on the current
 * month, like the admin's other report pages.
 */
export default {
    name: "SoldBeyondStockComponent",
    components: { LoadingComponent, MonthFilterComponent },
    data() {
        return {
            loading: { isActive: false },
            // outlet_id: '' for every place, 0 for the website, else one branch.
            search: { ...monthService.monthOf(), outlet_id: "" },
            items: [],
            orders: [],
            ordersLoading: false,
            open: null,
        };
    },
    computed: {
        outlets: function () {
            return this.$store.getters["outlet/lists"];
        },
    },
    mounted() {
        this.$store.dispatch("outlet/lists", {
            paginate: 0, order_column: "id", order_type: "asc", status: statusEnum.ACTIVE,
        }).catch(() => {});

        return this.load();
    },
    methods: {
        key: function (item) {
            return item.item_type + "|" + item.item_id;
        },
        filters: function () {
            return { from_date: this.search.from_date, to_date: this.search.to_date, outlet_id: this.search.outlet_id };
        },
        failed: function (err) {
            alertService.error(err?.response?.data?.message || this.$t("message.something_wrong"));
        },
        load: function () {
            this.loading.isActive = true;
            this.open = null;
            this.ordersLoading = false;
            return this.$store.dispatch("stock/soldBeyondStock", this.filters()).then((res) => {
                this.items = res.data.data;
                this.loading.isActive = false;
            }).catch((err) => {
                this.loading.isActive = false;
                this.failed(err);
            });
        },
        toggle: function (item) {
            const key = this.key(item);
            if (this.open === key) {
                this.open = null;
                this.ordersLoading = false;
                return Promise.resolve();
            }
            this.open = key;
            this.orders = [];
            this.ordersLoading = true;
            // A row closed or replaced before its answer came keeps nothing of it.
            return this.$store.dispatch("stock/soldBeyondStockOrders", {
                ...this.filters(), item_type: item.item_type, item_id: item.item_id,
            }).then((res) => {
                if (this.open === key) {
                    this.orders = res.data.data;
                }
            }).catch((err) => {
                if (this.open === key) {
                    this.failed(err);
                }
            }).finally(() => {
                if (this.open === key) {
                    this.ordersLoading = false;
                }
            });
        },
        orderLink: function (order) {
            return order.source === "pos"
                ? { name: "admin.pos.orders.show", params: { id: order.order_id } }
                : { name: "admin.order.show", params: { id: order.order_id } };
        },
    },
};
</script>
