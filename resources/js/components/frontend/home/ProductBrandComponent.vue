<template>
    <LoadingComponent :props="loading" />

    <section v-reveal class="mb-10 sm:mb-20" v-if="showAll || brands.length > 1">
        <div class="container">
            <div class="flex items-center justify-between gap-4 mb-5 sm:mb-7">
                <component :is="showAll ? 'h1' : 'h2'" class="capitalize text-2xl sm:text-4xl font-bold">
                    {{ $t(showAll ? 'label.all_brands' : 'label.shop_by_brand') }}
                </component>
                <router-link v-if="!showAll && brands.length > visibleLimit" :to="{ name: 'frontend.brands' }"
                    class="py-2 px-4 text-sm sm:py-3 sm:px-6 rounded-3xl capitalize sm:text-base font-semibold whitespace-nowrap bg-primary-slate text-primary-dark transition-all duration-300 hover:bg-primary hover:text-white">
                    {{ $t('label.show_more') }}
                </router-link>
            </div>

            <div v-if="showAll" class="mb-6 max-w-md">
                <label for="brand-search" class="sr-only">{{ $t('label.search_brand') }}</label>
                <input id="brand-search" v-model="search" type="search" autocomplete="off"
                    :placeholder="$t('label.search_brand')"
                    class="w-full rounded-xl border border-gray-200 bg-white px-4 py-3 focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20" />
            </div>

            <div v-if="showAll && failed" role="alert" class="rounded-xl border border-gray-100 p-6">
                <p class="mb-3">{{ $t('message.brand_list_load_error') }}</p>
                <button type="button" @click="loadBrands" class="font-semibold text-primary underline">
                    {{ $t('button.try_again') }}
                </button>
            </div>
            <p v-else-if="showAll && !loading.isActive && visibleBrands.length === 0" role="status" class="py-8 text-center text-text">
                {{ $t(search.trim() ? 'message.no_brands_found' : 'message.no_brands_available') }}
            </p>

            <!-- The homepage previews two rows; /brands lists every brand. -->
            <div v-else class="grid grid-cols-3 sm:grid-cols-4 lg:grid-cols-6 xl:grid-cols-8 gap-3 sm:gap-4">
                <!-- The brand's own page, which Google can index; the
                     ?brand= filter only for a brand saved without a slug. -->
                <router-link v-for="brand in visibleBrands" :key="brand.id"
                    :to="brand.slug ? { name: 'frontend.brand', params: { brandSlug: brand.slug } } : { name: 'frontend.product', query: { brand: brand.id } }"
                    class="group rounded-2xl border border-gray-100 bg-white shadow-xs transition-all duration-300 hover:border-primary hover:shadow-card">
                    <figure class="w-full h-20 sm:h-24 flex items-center justify-center p-3">
                        <!-- A brand without a logo gets the server's grey "No Image
                             Available"; its initials read far better. -->
                        <span v-if="!hasLogo(brand)" aria-hidden="true"
                            class="w-14 h-14 sm:w-16 sm:h-16 rounded-full flex items-center justify-center text-lg sm:text-xl font-bold uppercase tracking-wide bg-primary-slate text-primary-dark transition-all duration-300 group-hover:bg-primary group-hover:text-white">
                            {{ initials(brand.name) }}
                        </span>
                        <!-- alt="": the brand's name is printed under its logo,
                             in the same link, and names it once. -->
                        <img v-else :src="brand.cover" alt="" loading="lazy" decoding="async"
                            class="max-h-full max-w-full object-contain">
                    </figure>
                    <span :title="brand.name" :class="showAll ? 'break-words' : 'truncate'"
                        class="block text-xs sm:text-sm font-medium capitalize text-center px-2 pb-3 group-hover:text-primary">
                        {{ brand.name }}
                    </span>
                </router-link>
            </div>
        </div>
    </section>
</template>

<script>
import statusEnum from "../../../enums/modules/statusEnum";
import LoadingComponent from "../components/LoadingComponent";

export default {
    name: "ProductBrandComponent",
    components: {
        LoadingComponent
    },
    // Said once, when the first load is over - the brands are in or the shop
    // did not answer: the home page keeps this block and everything under it
    // back until then (HomeComponent, held()). Nobody listens on /brands,
    // where this is the whole page.
    emits: ['settled'],
    props: {
        showAll: {
            type: Boolean,
            default: false,
        },
    },
    data() {
        return {
            loading: {
                isActive: false,
            },
            // Two full rows at the widest breakpoint.
            visibleLimit: 16,
            search: '',
            failed: false,
        }
    },
    computed: {
        brands: function () {
            return this.$store.getters["frontendProductBrand/lists"];
        },
        visibleBrands: function () {
            if (!this.showAll) {
                return this.brands.slice(0, this.visibleLimit);
            }

            const query = this.search.trim().toLocaleLowerCase();
            return query ? this.brands.filter(brand => brand.name.toLocaleLowerCase().includes(query)) : this.brands;
        },
    },
    methods: {
        async loadBrands() {
            this.loading.isActive = true;
            this.failed = false;
            try {
                await this.$store.dispatch('frontendProductBrand/lists', {
                    paginate: 0,
                    order_column: this.showAll ? 'name' : 'id',
                    order_type: 'asc',
                    status: statusEnum.ACTIVE,
                });
            } catch (err) {
                this.failed = true;
            } finally {
                this.loading.isActive = false;
            }
        },
        hasLogo: function (brand) {
            return !!brand.cover && !brand.cover.includes("/images/default/");
        },
        // "Dot & Key" -> "DK", "CeraVe" -> "CE", "L.A. GIRL" -> "LG".
        initials: function (name) {
            const words = String(name || "").replace(/[^\p{L}\p{N}\s]/gu, " ").trim().split(/\s+/).filter(Boolean);
            if (words.length === 0) {
                return "?";
            }
            if (words.length === 1) {
                return words[0].slice(0, 2);
            }
            return words[0][0] + words[1][0];
        },
    },
    mounted() {
        // loadBrands() does not reject - a failure ends up in `failed` - so
        // the page hears "settled" either way.
        this.loadBrands().then(() => {
            this.$emit('settled');
        });
    }
}
</script>
