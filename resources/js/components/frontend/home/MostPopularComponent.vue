<template>
    <LoadingComponent :props="loading"/>
    <section v-reveal v-if="products.length > 0" class="cv-auto mb-7 sm:mb-12">
        <div class="container">
            <div class="flex items-center justify-between gap-4 mb-5 sm:mb-7">
                <h2 class="text-2xl sm:text-4xl font-bold capitalize">
                    {{ $t('label.most_popular') }}
                </h2>
                <router-link v-if="products.length === 8" :to="{name: 'frontend.mostPopular.products'}" class="py-2 px-4 text-sm sm:py-3 sm:px-6 rounded-3xl capitalize sm:text-base font-semibold whitespace-nowrap bg-primary-slate text-primary-dark transition-all duration-300 hover:bg-primary hover:text-white">
                    {{ $t('label.show_more') }}
                </router-link>
            </div>
            <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-4 sm:gap-6">
                <ProductListComponent v-if="products.length > 0" :products="products"/>
            </div>
        </div>
    </section>
</template>

<script>
import ProductListComponent from "../components/ProductListComponent.vue";
import LoadingComponent from "../components/LoadingComponent.vue";

export default {
    name: "MostPopularComponent",
    components: {
        ProductListComponent,
        LoadingComponent
    },
    // Said once, when the products are in or the shop did not answer: the
    // home page keeps this block and everything under it back until then
    // (HomeComponent, held()).
    emits: ['settled'],
    data() {
        return {
            loading: {
                isActive: false,
            }
        }
    },
    computed: {
        products: function () {
            return this.$store.getters["frontendProduct/popularProducts"];
        },
    },
    mounted() {
        this.loading.isActive = true;
        // paginate:1 + per_page, NOT rand. The service sorts by
        // order_countable_count desc, but scopeRandAndLimitOrOrderBy() replaces
        // that with inRandomOrder() whenever rand > 0 — so this block was
        // showing 8 RANDOM products under a "Most Popular" heading. Paginating
        // keeps the best-selling sort and still returns only 8 rows.
        this.$store.dispatch("frontendProduct/popularProducts", {
            paginate: 1,
            per_page: 8
        }).then(res => {
            this.loading.isActive = false;
        }).catch((err) => {
            this.loading.isActive = false;
        }).finally(() => {
            this.$emit('settled');
        });
    },
}
</script>