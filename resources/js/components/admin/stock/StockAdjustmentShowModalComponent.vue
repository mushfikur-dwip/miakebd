<template>
    <div class="fixed inset-0 z-50 p-3 w-screen h-dvh overflow-y-auto bg-black/50 transition-all duration-300"
        :class="{ 'modal-active': modal.isShowModal }">
        <div class="w-full rounded-xl mx-auto bg-white transition-all duration-300 max-w-3xl mt-10">
            <div class="flex items-center justify-between gap-2 py-4 px-4 border-b border-slate-100">
                <div>
                    <h3 class="text-lg font-bold">
                        {{ typeLabel(adjustment.type) }}
                        <span v-if="adjustment.reference_no" class="text-gray-400 font-normal">· {{ adjustment.reference_no }}</span>
                    </h3>
                    <p class="text-xs text-gray-500 mt-0.5">
                        {{ adjustment.converted_date }}
                        <template v-if="adjustment.creator"> · {{ $t('label.created_by') }}: {{ adjustment.creator }}</template>
                    </p>
                </div>
                <button @click="close" type="button" class="lab-line-circle-cross text-lg text-danger" :aria-label="$t('button.close')"></button>
            </div>

            <div class="p-4">
                <!-- Where the goods came from and went to. A blank side is the
                     unassigned pool, not missing data. -->
                <div class="flex flex-wrap items-center gap-2 text-sm mb-3">
                    <template v-if="hasSource(adjustment.type)">
                        <span class="db-table-badge bg-gray-100 text-gray-700">{{ adjustment.from_outlet || $t('label.unassigned') }}</span>
                        <i class="fa-solid fa-arrow-right text-gray-400 text-xs" aria-hidden="true"></i>
                    </template>
                    <span v-if="adjustment.type !== enums.typeEnum.REMOVE" class="db-table-badge bg-primary/10 text-primary">
                        {{ adjustment.to_outlet || $t('label.unassigned') }}
                    </span>
                </div>
                <p v-if="adjustment.note" class="text-sm text-gray-600 mb-3 whitespace-pre-line">{{ adjustment.note }}</p>

                <div class="db-table-responsive border rounded-md">
                    <table class="db-table">
                        <thead class="db-table-head border-t-0">
                            <tr class="db-table-head-tr">
                                <th class="db-table-head-th">{{ $t('label.product') }}</th>
                                <th class="db-table-head-th">{{ $t('label.sku') }}</th>
                                <th class="db-table-head-th text-right">{{ $t('label.quantity') }}</th>
                            </tr>
                        </thead>
                        <tbody class="db-table-body">
                            <tr v-for="row in rows" :key="row.id" class="db-table-body-tr">
                                <td class="db-table-body-td font-medium whitespace-normal">
                                    {{ row.product_name || '-' }}
                                    <span v-if="row.variation_names" class="text-gray-500 font-normal"> ({{ row.variation_names }})</span>
                                </td>
                                <td class="db-table-body-td">{{ row.sku || '-' }}</td>
                                <td class="db-table-body-td text-right font-semibold tabular-nums">{{ row.quantity }}</td>
                            </tr>
                            <tr v-if="!loading && rows.length === 0" class="db-table-body-tr">
                                <td class="db-table-body-td text-center text-gray-500" colspan="3">
                                    {{ error || $t('message.no_data_found') }}
                                </td>
                            </tr>
                            <tr v-if="loading" class="db-table-body-tr">
                                <td class="db-table-body-td text-center text-gray-400" colspan="3">…</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="flex items-center justify-between mt-4">
                    <span class="text-sm text-gray-600">{{ $t('label.total_items') }}: <b>{{ rows.length }}</b></span>
                    <button type="button" class="modal-btn-outline" @click="close">
                        <i class="fa-solid fa-circle-xmark"></i>
                        <span>{{ $t('button.close') }}</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>

<script>
import stockAdjustmentTypeEnum from "../../../enums/modules/stockAdjustmentTypeEnum";

/**
 * One adjustment opened from the history: the products it moved and where.
 * The list only says "3 items"; before this the owner had no way to see
 * which three, though the API has answered that all along.
 */
export default {
    name: "StockAdjustmentShowModalComponent",
    props: ["adjustment", "modal"],
    data() {
        return {
            enums: { typeEnum: stockAdjustmentTypeEnum },
            loading: false,
            error: "",
            detail: null,
        };
    },
    computed: {
        /**
         * A transfer writes two rows per item - one out of the source branch,
         * one into the destination - and the API hands both back with the
         * sign dropped. One line per item is what the owner wants to read,
         * so only the destination's rows are kept for a transfer.
         */
        rows: function () {
            const products = (this.detail && this.detail.products) || [];
            if (Number(this.adjustment.type) !== stockAdjustmentTypeEnum.TRANSFER) {
                return products;
            }
            const destination = this.adjustment.to_outlet_id ?? null;
            return products.filter((row) => (row.outlet_id ?? null) === destination);
        },
    },
    mounted() {
        this.load();
    },
    methods: {
        hasSource: function (type) {
            return Number(type) !== stockAdjustmentTypeEnum.ADD && Number(type) !== stockAdjustmentTypeEnum.RECALCULATE;
        },
        typeLabel: function (type) {
            switch (Number(type)) {
                case stockAdjustmentTypeEnum.ADD: return this.$t('label.add_stock');
                case stockAdjustmentTypeEnum.REMOVE: return this.$t('label.remove_stock');
                case stockAdjustmentTypeEnum.RECALCULATE: return this.$t('label.force_total_correction');
                default: return this.$t('label.transfer_stock');
            }
        },
        load: function () {
            this.loading = true;
            this.error = "";
            this.$store.dispatch('stockAdjustment/show', this.adjustment.id).then((res) => {
                this.detail = res.data.data;
                this.loading = false;
            }).catch((err) => {
                this.loading = false;
                this.error = err?.response?.data?.message || this.$t('message.something_wrong');
            });
        },
        close: function () {
            this.modal.isShowModal = false;
        },
    },
};
</script>
