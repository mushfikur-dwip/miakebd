<template>
    <LoadingComponent :props="loading" />

    <div class="db-card mb-6">
        <div class="db-card-header border-none flex-wrap gap-3">
            <div>
                <h3 class="db-card-title">{{ $t('label.wallet_balance') }}</h3>
                <p class="text-xs text-gray-500 mt-0.5">{{ $t('label.current_available_balance') }}</p>
            </div>
            <div class="text-3xl font-bold text-primary tabular-nums">{{ currencyBalance }}</div>
        </div>
        <!-- Moving money needs the edit permission on the server; someone who
             can only look at the customer is not shown buttons that would fail. -->
        <div class="px-5 pb-5 flex flex-wrap gap-2" v-if="canEdit">
            <button type="button" class="db-btn py-2 text-white bg-primary" @click="openMove('add')">
                <i class="fa-solid fa-circle-plus"></i>
                <span>{{ $t('button.add_credit') }}</span>
            </button>
            <button type="button" class="db-btn py-2 text-white bg-[#FB4E4E]" @click="openMove('deduct')">
                <i class="fa-solid fa-circle-minus"></i>
                <span>{{ $t('button.deduct_credit') }}</span>
            </button>
        </div>
    </div>

    <div class="db-card">
        <div class="db-card-header border-none">
            <h3 class="db-card-title">{{ $t('label.transaction_history') }}</h3>
        </div>

        <div class="db-table-responsive">
            <table class="db-table stripe">
                <thead class="db-table-head">
                    <tr class="db-table-head-tr">
                        <th class="db-table-head-th">{{ $t('label.transaction_no') }}</th>
                        <th class="db-table-head-th">{{ $t('label.date') }}</th>
                        <th class="db-table-head-th">{{ $t('label.type') }}</th>
                        <th class="db-table-head-th text-right">{{ $t('label.amount') }}</th>
                        <th class="db-table-head-th text-right">{{ $t('label.balance') }}</th>
                        <th class="db-table-head-th">{{ $t('label.note') }}</th>
                        <th class="db-table-head-th">{{ $t('label.admin') }}</th>
                    </tr>
                </thead>
                <tbody class="db-table-body" v-if="transactions.length > 0">
                    <tr class="db-table-body-tr" v-for="transaction in transactions" :key="transaction.id">
                        <td class="db-table-body-td font-medium">{{ transaction.transaction_no }}</td>
                        <td class="db-table-body-td whitespace-nowrap">{{ transaction.date }}</td>
                        <td class="db-table-body-td">
                            <span class="db-table-badge text-xs font-medium" :class="getTypeClass(transaction.type)">
                                {{ String(transaction.type || '').replace(/_/g, ' ') }}
                            </span>
                        </td>
                        <td class="db-table-body-td text-right font-semibold tabular-nums"
                            :class="transaction.sign === '+' ? 'text-green-600' : 'text-red-600'">
                            {{ transaction.sign }}{{ transaction.amount }}
                        </td>
                        <td class="db-table-body-td text-right tabular-nums">{{ transaction.balance_after }}</td>
                        <td class="db-table-body-td whitespace-normal max-w-xs text-xs text-gray-600">{{ transaction.note || '-' }}</td>
                        <td class="db-table-body-td text-xs">{{ transaction.admin_name || '-' }}</td>
                    </tr>
                </tbody>
                <tbody class="db-table-body" v-else>
                    <tr class="db-table-body-tr">
                        <td class="db-table-body-td text-center text-gray-500 py-8" colspan="7">
                            {{ $t('message.no_data_found') }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="flex items-center justify-between border-t border-gray-200 bg-white px-4 py-6"
            v-if="transactions.length > 0 && pagination && pagination.total > pagination.per_page">
            <PaginationSMBox :pagination="pagination" :method="getTransactions" />
            <div class="hidden sm:flex sm:flex-1 sm:items-center sm:justify-between">
                <!-- The text wants from/to/total - the page's meta, not the page number. -->
                <PaginationTextComponent :props="{ page: pagination }" />
                <PaginationBox :pagination="pagination" :method="getTransactions" />
            </div>
        </div>
    </div>

    <WalletCreditModal v-if="move" :customer-id="customerId" :mode="move" :balance="currencyBalance"
        @close="move = null" @success="moved" />
</template>

<script>
import LoadingComponent from "../components/LoadingComponent.vue";
import PaginationTextComponent from "../components/pagination/PaginationTextComponent.vue";
import PaginationBox from "../components/pagination/PaginationBox.vue";
import PaginationSMBox from "../components/pagination/PaginationSMBox.vue";
import WalletCreditModal from "./WalletCreditModal.vue";
import alertService from "../../../services/alertService";
import appService from "../../../services/appService";

export default {
    name: "CustomerWalletComponent",
    components: { LoadingComponent, PaginationTextComponent, PaginationBox, PaginationSMBox, WalletCreditModal },
    props: {
        customerId: {
            type: Number,
            required: true
        }
    },
    data() {
        return {
            loading: {
                isActive: false
            },
            search: {
                paginate: 1,
                page: 1,
                per_page: 10,
                order_column: 'id',
                order_type: 'desc'
            },
            // 'add' or 'deduct' while the dialog is open.
            move: null,
        }
    },
    computed: {
        currencyBalance() {
            return this.$store.getters['customerWallet/currencyBalance'];
        },
        transactions() {
            return this.$store.getters['customerWallet/transactions'];
        },
        pagination() {
            return this.$store.getters['customerWallet/pagination'];
        },
        canEdit() {
            return !!appService.permissionChecker('customers_edit');
        },
    },
    mounted() {
        this.loadWalletData();
    },
    methods: {
        loadWalletData() {
            this.loading.isActive = true;
            this.$store.dispatch('customerWallet/getBalance', this.customerId).then(() => {
                this.getTransactions();
            }).catch((err) => {
                this.loading.isActive = false;
                alertService.downloadError(err);
            });
        },
        getTransactions(page = 1) {
            this.loading.isActive = true;
            this.search.page = page;
            this.$store.dispatch('customerWallet/getTransactions', {
                customerId: this.customerId,
                search: this.search
            }).then(() => {
                this.loading.isActive = false;
            }).catch((err) => {
                this.loading.isActive = false;
                alertService.downloadError(err);
            });
        },
        openMove(mode) {
            this.move = mode;
        },
        moved() {
            this.move = null;
            this.loadWalletData();
        },
        getTypeClass(type) {
            const classes = {
                'payment': 'bg-blue-100 text-blue-600',
                'cash_back': 'bg-green-100 text-green-600',
                'manual_credit': 'bg-emerald-100 text-emerald-600',
                'manual_debit': 'bg-red-100 text-red-600'
            };
            return classes[type] || 'bg-gray-100 text-gray-600';
        }
    }
}
</script>
