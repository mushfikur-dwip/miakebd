<template>
    <div
        class="grid gap-3 sm:gap-[18px] grid-cols-[repeat(auto-fill,_minmax(140px,_1fr))] sm:grid-cols-[repeat(auto-fill,_minmax(185px,_1fr))] mb-8 md:mb-0">
        <div v-for="product in visibleProducts" :key="product.id" @click.prevent="handleProductModal(product)"
            data-modal="#modal"
            class="sm:p-2 rounded-2xl sm:shadow-card transition-all duration-300 sm:hover:shadow-hover group bg-white cursor-pointer">
            <div class="relative overflow-hidden rounded-xl isolate">
                <label
                    class="capitalize text-xs font-semibold rounded-xl py-1 px-2 shadow-badge absolute top-3 left-3 z-10 bg-secondary text-white"
                    v-if="product.is_offer && product.flash_sale">{{ $t('label.flash_sale') }}</label>

                <!-- Stock held by the branch selected in the till, so the
                     cashier sees what is on this shelf, not company-wide.
                     Red "Stock Out" only when the till refuses the product;
                     an amber 0 still sells (switch off, or stock not counted). -->
                <label class="capitalize text-xs font-semibold rounded-xl py-1 px-2 shadow-badge absolute top-3 right-3 z-10"
                    :class="{ count: 'bg-white text-heading', out: 'bg-[#E93C3C] text-white', zero: 'bg-amber-100 text-amber-800' }[tileBadge(product).tone]">
                    {{ tileBadge(product).tone === 'out' ? $t('label.stock_out') : tileBadge(product).count }}
                </label>

                <!-- Lazy, because the grid holds the whole catalogue and every
                     cover was otherwise requested the moment the page opened.
                     width/height give the tile its box before the image
                     arrives: a zero-height image counts as in view, so without
                     them lazy loading would defer nothing. -->
                <img :src="product.cover" alt="product" loading="lazy" decoding="async" width="372" height="372"
                    class="w-full rounded-xl transition-all duration-300 group-hover:scale-105 group-hover:rotate-3">
            </div>

            <div class="px-1 sm:px-0 pt-4 pb-2">
                <h3
                    class="capitalize text-base font-semibold whitespace-nowrap mb-1.5 transition-all duration-300 hover:text-primary overflow-hidden">
                    {{ product.name }}
                </h3>

                <div class="flex flex-wrap items-center gap-2 mb-5">
                    <div class="flex items-center gap-1">
                        <starRating border-color="#FFBC1F" :rounded-corners="true" :padding="2.5" :border-width="2.5"
                            :star-size="9" class="mt-[2px]" inactive-color="#FFFFFF" active-color="#FFBC1F"
                            :round-start-rating="false" :show-rating="false" :read-only="true" :max-rating="5"
                            :rating="(product.rating_star / product.rating_star_count)" />
                    </div>
                    <div v-if="product.rating_star_count > 0" class="flex items-center gap-1 mt-[5px]">
                        <span class="text-xs font-medium whitespace-nowrap text-text">{{ (product.rating_star /
                            product.rating_star_count).toFixed(1) }}</span>
                        <span class="text-xs font-medium whitespace-nowrap text-text hover:text-primary">({{
                            product.rating_star_count }} {{ product.rating_star_count > 1 ? $t('label.reviews') :
                                $t('label.review') }})</span>
                    </div>
                </div>

                <div class="flex flex-wrap-reverse items-center gap-x-3 gap-y-1" v-if="product.is_offer">
                    <h3 class="text-xl sm:text-[22px] font-bold">
                        <span>{{ product.discounted_price }}</span>
                    </h3>
                    <h4 class="text-sm sm:text-base font-semibold text-shopperz-red">
                        <del>{{ product.currency_price }}</del>
                    </h4>
                </div>
                <h4 class="text-xl sm:text-[22px] font-bold" v-else>
                    <span>{{ product.currency_price }}</span>
                </h4>
            </div>
        </div>
    </div>
    <!-- Coming into view adds the next batch of tiles. See BATCH below. -->
    <div v-if="visibleCount < products.length" ref="loadMore" class="h-px"></div>


    <div id="variation-modal"
        class="fixed inset-0 z-50 p-3 w-screen h-dvh overflow-y-auto bg-black/50 transition-all duration-500 opacity-0 invisible">
        <div class="w-full rounded-xl mx-auto bg-white transition-all duration-500 max-w-4xl">
            <div class="flex items-center justify-between gap-2 py-4 px-4 border-b border-slate-100">
                <h3 class="text-lg font-bold capitalize">{{ $t('label.product_variation') }}</h3>
                <button @click="reset" type="button" class="lab-line-circle-cross text-lg text-[#E93C3C]"></button>
            </div>
            <!-- Keyed by each opening, so tapping the same product again opens it afresh. -->
            <ProductDetailsComponent v-if="productId" :key="openCount" :method="reset" :productId="productId" />
        </div>
    </div>
</template>

<script>

import starRating from "vue-star-rating";
import ProductDetailsComponent from "./ProductDetailsComponent";
import targetService from "../../../services/targetService";
import alertService from "../../../services/alertService";
import { refusalText, tileBadge } from "../../../services/posStockRule";

// The till loads the whole catalogue so search and the category and brand
// filters answer instantly. Mounting a tile and a star-rating widget for every
// product in one go is a lot of DOM for one frame, so tiles are rendered a
// batch at a time as the cashier scrolls.
const BATCH = 60;

export default {
    name: "ProductListComponent",
    components: {
        starRating,
        ProductDetailsComponent
    },
    props: {
        "products": "object",
    },
    data() {
        return {
            rating: [],
            productId: "",
            openCount: 0,
            closeTimer: null,
            visibleCount: BATCH,
            observer: null
        }
    },
    computed: {
        visibleProducts: function () {
            return this.products.slice(0, this.visibleCount);
        }
    },
    watch: {
        // A new search, filter or branch is a new list, so start from the top.
        // The same products coming back is not: the till reloads the grid
        // after every sale to refresh stock, and resetting then would unmount
        // the tiles the cashier had scrolled to and throw them back to the top.
        products: function (next, previous) {
            const sameProducts = previous && next.length === previous.length
                && next.every((product, index) => product.id === previous[index].id);
            if (!sameProducts) {
                this.visibleCount = BATCH;
            }
            this.$nextTick(this.observe);
        }
    },
    mounted() {
        this.observe();
    },
    beforeUnmount() {
        if (this.observer) {
            this.observer.disconnect();
        }
    },
    methods: {
        tileBadge: function (product) {
            return tileBadge(product);
        },
        // Re-observed after every batch because an observer only reports
        // changes: a sentinel still in view once a batch lands (a tall screen)
        // would never fire again. A fresh observe() reports the current state
        // at once, so batches keep coming until the view is full.
        observe: function () {
            if (this.observer) {
                this.observer.disconnect();
            }
            if (!this.$refs.loadMore) {
                return;
            }
            this.observer = new IntersectionObserver((entries) => {
                if (entries[0].isIntersecting) {
                    this.visibleCount += BATCH;
                    this.$nextTick(this.observe);
                }
            }, { rootMargin: "400px" });
            this.observer.observe(this.$refs.loadMore);
        },
        handleProductModal: function (product) {
            // Switch on and nothing on this branch's shelf: refused at once,
            // as checkout would refuse it.
            if (product.stock_out) {
                alertService.error(refusalText((key, values) => this.$t(key, values), { name: product.name, stock: product.stock }));
                return;
            }
            // A tap right after closing the last popup cancels its pending clear.
            clearTimeout(this.closeTimer);
            this.openCount++;
            this.productId = product.id;
        },
        reset: function () {
            targetService.hideTarget("variation-modal", 'modal-active');
            // Cleared once the close has faded, unless a product is tapped first.
            clearTimeout(this.closeTimer);
            this.closeTimer = setTimeout(() => {
                this.productId = "";
            }, 500);
        },
    }
}
</script>