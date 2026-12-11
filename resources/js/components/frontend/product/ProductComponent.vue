<template>
    <LoadingComponent :props="loading" />
    <section class="mb-10 sm:mb-20">
        <div class="container">
            <router-link v-if="$route.params.brandSlug" :to="{ name: 'frontend.brands' }"
                class="inline-flex items-center gap-2 mb-4 font-medium text-primary hover:underline">
                <!-- lab-line-arrow-left has no glyph in iconly.css: it drew an
                     empty box on every brand page. The chevron family exists. -->
                <i class="lab-line-chevron-left rtl:rotate-180" aria-hidden="true"></i>
                {{ $t('label.all_brands') }}
            </router-link>
            <!-- Height held for the breadcrumb: it arrives after the products
                 and pushed the whole listing down 24px when it did. -->
            <div v-if="categorySlug" class="min-h-[24px]">
                <CategoryBreadcrumbComponent :categories="ancestorsAndSelfCategories" />
            </div>

            <!-- The category's own wide banner (Admin > Product Categories >
                 Banner), shown whole. Most categories have none. -->
            <img v-if="categoryBanner" :src="categoryBanner" :alt="currentCategoryName || ''" width="1689" height="600"
                decoding="async" class="w-full h-auto block rounded-2xl mb-5">

            <div class="flex items-center justify-between gap-5 mb-6 max-md:mb-8">
                <div class="flex flex-wrap items-end gap-3 max-md:flex-col max-md:items-start max-md:gap-1.5">
                    <!-- h1: the brand on /brand/:brandSlug, the category on
                         /product-category/:slug - the one heading Google reads
                         the page by. Every category page used to be headed
                         "Explore All Products". -->
                    <h1 class="text-3xl font-bold capitalize max-sm:text-lg">
                        {{ pageBrand ? pageBrand.name : (collectionName || currentCategoryName || $t('label.explore_all_products')) }}
                    </h1>
                    <span v-if="!(loadingContent.isActive && categoryWiseProducts.length === 0)"
                          class="text-xl font-medium capitalize max-sm:text-sm">
                        ({{
                            resultTotal
                        }} {{
                            resultTotal === 1 ? $t('label.product_found') : $t('label.products_found')
                        }})
                    </span>
                </div>
                <button @click.prevent="showTarget('filter-canvas', 'canvas-active')" type="button" :aria-label="$t('button.filter')"
                    class="lab-line-filter md:invisible flex-shrink-0 !text-xl w-11 h-11 leading-[44px] text-center rounded-full border border-primary text-primary md:hidden"></button>
            </div>

            <!-- A category with categories under it (Women's Fashion > Saree,
                 Kurti ...): one tile each, so the shopper narrows down
                 without opening the menu. From the tree the menus already
                 hold - no request of its own. -->
            <nav v-if="subCategories.length > 0" :aria-label="currentCategoryName || ''"
                class="grid grid-cols-3 sm:grid-cols-4 lg:grid-cols-6 gap-3 sm:gap-6 mb-6">
                <router-link v-for="child in subCategories" :key="child.id"
                    :to="{ name: 'frontend.productCategory', params: { slug: child.slug } }"
                    class="storefront-category-card w-full rounded-2xl group">
                    <img v-if="hasOwnPicture(child)" :src="child.cover" alt="" loading="lazy" decoding="async"
                        width="400" height="400" class="w-full aspect-square object-cover block rounded-xl">
                    <span v-else aria-hidden="true"
                        class="w-full aspect-square rounded-xl flex items-center justify-center text-2xl sm:text-3xl font-bold uppercase bg-primary-light text-primary-dark">
                        {{ (child.name || '').trim().charAt(0) }}
                    </span>
                    <span class="text-sm sm:text-base font-semibold capitalize text-center pt-3 pb-1 px-1 overflow-hidden whitespace-nowrap text-ellipsis block group-hover:text-primary">
                        {{ child.name }}
                    </span>
                </router-link>
            </nav>

            <div class="flex items-start border-t border-gray-100 max-md:border-none">
                <div id="filter-canvas"
                    class="max-md:fixed max-md:inset-0 max-md:z-30 max-md:bg-black/50 max-md:transition-all max-md:duration-500 max-md:opacity-0 max-md:invisible">
                    <div
                        class="w-[270px] ltr:md:border-r rtl:md:border-l md:border-gray-100 bg-white max-md:w-full max-md:max-w-xs max-md:transition-all max-md:duration-500 max-md:-translate-x-full">
                        <div class="max-md:h-dvh max-md:overflow-y-auto">
                            <div
                                class="md:hidden flex items-center justify-between py-5 px-4 border-b border-slate-100">
                                <h3 class="text-[22px] font-bold capitalize">{{ $t('label.filter_and_sorting') }}</h3>
                                <button @click.prevent="hideTarget('filter-canvas', 'canvas-active')" type="button"
                                    class="lab-line-circle-cross text-lg text-[#E93C3C] w-10 h-10 -m-2.5 inline-flex items-center justify-center rounded-full" aria-label="Close"></button>
                            </div>

                            <div class="filter-group border-b border-gray-100">
                                <button :key="'eventSortBy'" @click.prevent="colspanHideShow($event, 'sortBy')"
                                    type="button"
                                    class="filter-btn active group flex items-center justify-between w-full py-5 px-4 ltr:md:pl-0 rtl:pr-0">
                                    <span
                                        class="text-lg font-semibold capitalize transition-all duration-500 group-hover:text-primary">{{
                                            $t('label.sort_by')
                                        }}</span>
                                    <i
                                        class="lab-line-chevron-up text-base font-semibold transition-all duration-500 group-hover:text-primary"></i>
                                </button>
                                <div :key="'eventSortById'" id="sortBy"
                                    class="h-auto overflow-hidden transition-all duration-500">
                                    <div class="w-full mb-6 flex flex-col gap-4 px-6 md:px-0">
                                        <label for="sortByNewest" class="flex items-center gap-3 cursor-pointer group">
                                            <input @click="sortByOption($event, 'newest')" v-model="productSortBy"
                                                value="newest" type="radio" id="sortByNewest" class="cs-custom-radio">
                                            <span
                                                class="font-medium capitalize transition-all duration-500 group-hover:text-primary">
                                                {{ $t('label.newest') }}
                                            </span>
                                        </label>

                                        <label for="priceLowToHigh"
                                            class="flex items-center gap-3 cursor-pointer group">
                                            <input @click="sortByOption($event, 'price_low_to_high')"
                                                v-model="productSortBy" value="price_low_to_high" type="radio"
                                                id="priceLowToHigh" class="cs-custom-radio">
                                            <span
                                                class="font-medium capitalize transition-all duration-500 group-hover:text-primary">
                                                {{ $t('label.price_low_to_high') }}
                                            </span>
                                        </label>

                                        <label for="priceHighToLow"
                                            class="flex items-center gap-3 cursor-pointer group">
                                            <input @click="sortByOption($event, 'price_high_to_low')"
                                                v-model="productSortBy" value="price_high_to_low" type="radio"
                                                id="priceHighToLow" class="cs-custom-radio">
                                            <span
                                                class="font-medium capitalize transition-all duration-500 group-hover:text-primary">
                                                {{ $t('label.price_high_to_low') }}
                                            </span>
                                        </label>

                                        <label for="topRated" class="flex items-center gap-3 cursor-pointer group">
                                            <input @click="sortByOption($event, 'top_rated')" v-model="productSortBy"
                                                value="top_rated" type="radio" id="topRated" class="cs-custom-radio">
                                            <span
                                                class="font-medium capitalize transition-all duration-500 group-hover:text-primary">
                                                {{ $t('label.top_rated') }}
                                            </span>
                                        </label>
                                    </div>
                                </div>
                            </div>

                            <div class="filter-group border-b border-gray-100">
                                <button :key="'eventFilterPrice'"
                                    @click.prevent="colspanHideShow($event, 'filterPrice')" type="button"
                                    class="filter-btn active group flex items-center justify-between w-full py-5 px-4 ltr:md:pl-0 rtl:pr-0">
                                    <span
                                        class="text-lg font-semibold capitalize transition-all duration-500 group-hover:text-primary">{{
                                            $t('label.price')
                                        }}</span>
                                    <i
                                        class="lab-line-chevron-up text-base font-semibold transition-all duration-500 group-hover:text-primary"></i>
                                </button>
                                <div :key="'eventFilterPriceId'" id="filterPrice"
                                    class="h-auto overflow-hidden transition-all duration-500">
                                    <div class="w-full mb-6 flex flex-col gap-4 px-6 md:px-0">
                                        <div class="form-row sm:p-1">
                                            <!-- Two bare number boxes: nothing said
                                                 which one was the minimum. -->
                                            <div class="form-col-12 sm:form-col-6">
                                                <input @keyup="priceOptionUpdate" v-on:keypress="onlyNumber($event)"
                                                    class="db-field-control" type="number" inputmode="numeric"
                                                    :aria-label="$t('label.minimum_price')" :placeholder="$t('label.minimum_price')"
                                                    v-model="productPrice.range[0]">
                                            </div>
                                            <div class="form-col-12 sm:form-col-6">
                                                <input @keyup="priceOptionUpdate" v-on:keypress="onlyNumber($event)"
                                                    class="db-field-control" type="number" inputmode="numeric"
                                                    :aria-label="$t('label.maximum_price')" :placeholder="$t('label.maximum_price')"
                                                    v-model="productPrice.range[1]">
                                            </div>
                                        </div>
                                        <VueSimpleRangeSlider @mouseup="priceOptionRange" @touchend="priceOptionRange"
                                            :keepJustSignificantFigures="true" popover-content-editable="false"
                                            significant-figures="1" active-bar-color="rgb(var(--primary))" bar-color="rgb(var(--line))"
                                            class="p-1 w-full" :min="0" :max="maxRange" v-model="productPrice.range" />
                                    </div>
                                </div>
                            </div>

                            <div v-if="categoryWiseBands.length > 0 && !pageBrand" class="filter-group border-b border-gray-100">
                                <button :key="'eventBrand'" @click.prevent="colspanHideShow($event, 'brand')"
                                    type="button"
                                    class="filter-btn active group flex items-center justify-between w-full py-5 px-4 ltr:md:pl-0 rtl:pr-0">
                                    <span
                                        class="text-lg font-semibold capitalize transition-all duration-500 group-hover:text-primary">
                                        {{ $t('label.brand') }}
                                    </span>
                                    <i
                                        class="lab-line-chevron-up text-base font-semibold transition-all duration-500 group-hover:text-primary"></i>
                                </button>

                                <div :key="'eventBrandId'" id="brand"
                                    class="h-auto overflow-hidden transition-all duration-500">
                                    <div class="w-full mb-6 flex flex-col gap-4 px-6 md:px-0">
                                        <label :for="'brand_' + categoryWiseBand.id"
                                            v-for="categoryWiseBand in categoryWiseBands"
                                            class="flex items-center gap-3 cursor-pointer group">
                                            <!-- :checked so "Clear all" really
                                                 unticks the boxes. -->
                                            <input @click="brandOption($event, categoryWiseBand.id)" type="checkbox"
                                                :checked="productBrands.indexOf(categoryWiseBand.id) !== -1"
                                                :id="'brand_' + categoryWiseBand.id" class="cs-custom-checkbox">
                                            <span
                                                class="font-medium capitalize transition-all duration-500 group-hover:text-primary">
                                                {{ categoryWiseBand.name }}
                                            </span>
                                        </label>
                                    </div>
                                </div>
                            </div>

                            <div v-if="Object.keys(categoryWiseVariations).length > 0"
                                v-for="(categoryWiseVariation, categoryWiseVariationKey) in categoryWiseVariations"
                                class="filter-group border-b border-gray-100">
                                <button :key="'variation_' + categoryWiseVariationKey"
                                    @click.prevent="colspanHideShow($event, 'variation_' + categoryWiseVariationKey)"
                                    type="button"
                                    class="filter-btn active group flex items-center justify-between w-full py-5 px-4 ltr:md:pl-0 rtl:pr-0">
                                    <span
                                        class="text-lg font-semibold capitalize transition-all duration-500 group-hover:text-primary">
                                        {{ underscoreToSpace(categoryWiseVariationKey) }}
                                    </span>
                                    <i
                                        class="lab-line-chevron-up text-base font-semibold transition-all duration-500 group-hover:text-primary"></i>
                                </button>

                                <div :key="'variation_' + categoryWiseVariationKey + 'Id'"
                                    :id="'variation_' + categoryWiseVariationKey"
                                    class="h-auto overflow-hidden transition-all duration-500">
                                    <div class="w-full mb-6 flex flex-col gap-4 px-6 md:px-0">
                                        <label
                                            :for="variation.product_attribute_id + '_' + variation.product_attribute_option_id"
                                            v-for="variation in categoryWiseVariation"
                                            class="flex items-center gap-3 cursor-pointer group">
                                            <input type="checkbox"
                                                @click="variationOption($event, variation.product_attribute_id, variation.product_attribute_option_id)"
                                                :checked="variationPicked(variation.product_attribute_id, variation.product_attribute_option_id)"
                                                :id="variation.product_attribute_id + '_' + variation.product_attribute_option_id"
                                                class="cs-custom-checkbox">
                                            <span
                                                class="font-medium capitalize transition-all duration-500 group-hover:text-primary">
                                                {{ variation.attribute_option_name }}
                                            </span>
                                        </label>
                                    </div>
                                </div>
                            </div>

                            <!-- Phone only: every tick re-queries behind the
                                 drawer, which covers the whole viewport, so the
                                 shopper could not see what her filters did and
                                 had to hunt for the close cross. -->
                            <div class="md:hidden sticky bottom-0 flex items-center gap-3 py-3 px-4 bg-white border-t border-slate-100">
                                <button @click.prevent="hideTarget('filter-canvas', 'canvas-active')" type="button"
                                    class="flex-1 h-11 px-4 rounded-full bg-primary text-white font-bold text-sm transition-all duration-300 hover:bg-primary-dark">
                                    {{ $t('button.show_n_products', { count: resultTotal }, resultTotal) }}
                                </button>
                                <button @click.prevent="clearFilters" type="button"
                                    class="h-11 px-3 font-semibold text-sm text-primary underline">
                                    {{ $t('button.clear_all') }}
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="w-full p-4 max-md:p-0">
                    <div class="grid grid-cols-2 lg:grid-cols-3 gap-6 mb-12 componentLoading">
                        <!-- First load: card-shaped placeholders. Paging through
                             an already-shown list keeps the content spinner. -->
                        <ProductCardSkeleton v-if="loadingContent.isActive && categoryWiseProducts.length === 0" :count="6" />
                        <LoadingContentComponent v-else :props="loadingContent" />
                        <ProductListComponent v-if="categoryWiseProducts.length > 0" :products="categoryWiseProducts" />
                        <!-- The request never answered. Saying "no products
                             found" here would state something the shop does not
                             know, and its "Clear all filters" only re-runs the
                             same failing request. -->
                        <div v-else-if="loadFailed && !loading.isActive && !loadingContent.isActive"
                            class="col-span-2 lg:col-span-3 py-10 px-4 rounded-2xl bg-primary-light text-center">
                            <p class="text-text mb-6">{{ $t('message.could_not_load_products') }}</p>
                            <button @click.prevent="retryProducts" type="button"
                                class="h-11 px-6 rounded-full bg-primary text-white font-bold text-sm transition-colors duration-ui ease-out-soft hover:bg-primary-dark">
                                {{ $t('button.try_again') }}
                            </button>
                        </div>
                        <!-- Nothing matched: the grid used to render blank white
                             space, with no message and no way on. -->
                        <div v-else-if="resultsLoaded && !loadFailed && !loading.isActive && !loadingContent.isActive"
                            class="col-span-2 lg:col-span-3 py-10 px-4 rounded-2xl bg-primary-light text-center">
                            <h2 class="text-xl font-bold capitalize mb-2">{{ $t('label.no_products_found') }}</h2>
                            <p class="text-text mb-6">
                                <template v-if="searchedName">{{ $t('message.no_match_for_query', { query: searchedName }) }}</template>
                                <template v-else>{{ $t('message.no_match_for_filters') }}</template>
                            </p>
                            <div class="flex flex-wrap items-center justify-center gap-3">
                                <button @click.prevent="clearFilters" type="button"
                                    class="h-11 px-6 rounded-full bg-primary text-white font-bold text-sm transition-all duration-300 hover:bg-primary-dark">
                                    {{ $t('button.clear_filters') }}
                                </button>
                                <router-link :to="{ name: 'frontend.mostPopular.products' }"
                                    class="h-11 px-6 inline-flex items-center rounded-full border border-primary text-primary font-bold text-sm transition-all duration-300 hover:bg-primary hover:text-white">
                                    {{ $t('label.most_popular') }}
                                </router-link>
                            </div>
                        </div>
                    </div>

                    <PaginationComponent @pagination-change-page="products" :data="pagination" :limit="1"
                        :keep-length="false" />
                </div>
            </div>

            <CollectionSeoComponent :type="seoType" :slug="seoSlug" @loaded="onCollectionLoaded" />
        </div>
    </section>
</template>


<script>

import targetService from "../../../services/targetService";
import ProductListComponent from "../components/ProductListComponent";
import StatusEnum from "../../../enums/modules/statusEnum";
import appService from "../../../services/appService";
import VueSimpleRangeSlider from "vue-simple-range-slider";
import "vue-simple-range-slider/css";
import LoadingComponent from "../components/LoadingComponent";
import PaginationComponent from "../components/PaginationComponent";
import LoadingContentComponent from "../components/LoadingContentComponent.vue";
import ProductCardSkeleton from "../components/ProductCardSkeleton.vue";
import CategoryBreadcrumbComponent from "../components/CategoryBreadcrumbComponent.vue";
import CollectionSeoComponent from "./CollectionSeoComponent.vue";

export default {
    name: "ProductComponent",
    components: {
        CategoryBreadcrumbComponent,
        CollectionSeoComponent,
        LoadingContentComponent,
        ProductCardSkeleton,
        LoadingComponent,
        ProductListComponent,
        VueSimpleRangeSlider,
        PaginationComponent
    },
    data() {
        return {
            loading: {
                isActive: false,
            },
            loadingContent: {
                isActive: false
            },
            // One answer from the server has landed: only then can an empty
            // grid honestly say "nothing found" (it must not flash on arrival).
            resultsLoaded: false,
            // The last request did not answer (dropped mobile data, a CDN
            // challenge). "No products found" would be a claim the shop cannot
            // make, so the grid offers a retry instead.
            loadFailed: false,
            productSortBy: null,
            productBrands: [],
            productVariations: [],
            productPrice: {
                range: [0, 0]
            },
            maxRange: 0,
            // The heading of a /product-type or /concern page, from the
            // collection's own intro request (CollectionSeoComponent).
            collectionName: null,
            productSearchForm: {
                page: 1,
                status: StatusEnum.ACTIVE,
                sort_by: null,
                category: null,
                name: null,
                brand: [],
                // /brand/:brandSlug - the server resolves it to the brand.
                brand_slug: null,
                // /product-type/:typeSlug and /concern/:concernSlug - the
                // columns seo:generate derives from each product name.
                type: null,
                concern: null,
                // /korean-skincare - the origin page's slug (route meta).
                origin: null,
                variation: [],
                min_price: null,
                max_price: null
            }
        }
    },
    computed: {
        // /product-category/:slug is the canonical form; ?category= is still
        // read so old links, bookmarks and any cached SERP entry keep working.
        categorySlug: function () {
            const fromPath = this.$route.params.slug;

            if (typeof fromPath === "string" && fromPath !== "") {
                return fromPath;
            }

            const fromQuery = this.$route.query.category;

            return typeof fromQuery === "string" && fromQuery !== "" ? fromQuery : null;
        },
        pagination: function () {
            return this.$store.getters["frontendProduct/categoryWiseProductPagination"];
        },
        // How many products the whole result holds, not how many this page
        // shows: the heading used to call a one-row last page "1 product found".
        resultTotal: function () {
            const meta = this.pagination ? this.pagination.meta : null;

            return meta && typeof meta.total !== "undefined" ? Number(meta.total) : 0;
        },
        // The words the shopper typed, to repeat back when nothing matched.
        searchedName: function () {
            const name = this.$route.query.name;

            return typeof name === "string" && name !== "" ? name : null;
        },
        // The category this page is for: the last of its ancestors-and-self.
        currentCategoryName: function () {
            const list = this.categorySlug ? (this.ancestorsAndSelfCategories || []) : [];

            return list.length > 0 ? list[list.length - 1].name : null;
        },
        ancestorsAndSelfCategories: function () {
            return this.$store.getters["frontendProductCategory/ancestorsAndSelf"];
        },
        // The categories directly under this one, from the tree the menus
        // hold (the breadcrumb's answer carries no children).
        subCategories: function () {
            const slug = this.categorySlug;

            if (!slug) {
                return [];
            }

            const find = (nodes) => {
                for (const node of nodes || []) {
                    if (node.slug === slug) {
                        return node;
                    }
                    const below = find(node.children);
                    if (below) {
                        return below;
                    }
                }
                return null;
            };
            const node = find(this.$store.getters["frontendProductCategory/trees"]);

            return node && Array.isArray(node.children)
                ? node.children.filter(child => child.status === StatusEnum.ACTIVE && child.slug)
                : [];
        },
        // This category's wide banner, when the owner uploaded one.
        categoryBanner: function () {
            const list = this.categorySlug ? (this.ancestorsAndSelfCategories || []) : [];
            const current = list.length > 0 ? list[list.length - 1] : null;

            return current && current.slug === this.categorySlug && current.banner ? current.banner : null;
        },
        categoryWiseProducts: function () {
            return this.$store.getters["frontendProduct/categoryWiseProducts"];
        },
        categoryWiseBands: function () {
            return this.$store.getters["frontendProduct/categoryWiseBands"];
        },
        categoryWiseVariations: function () {
            return this.$store.getters["frontendProduct/categoryWiseVariations"];
        },
        // The brand this listing is for, on /brand/:brandSlug only.
        pageBrand: function () {
            return this.$route.params.brandSlug ? this.$store.getters["frontendProduct/categoryWiseBrand"] : null;
        },
        // Which page's intro and questions to show under the products: a
        // brand or category page only, never the plain /product listing (a
        // ?category= link canonicalises to the clean path, so it gets none).
        seoType: function () {
            if (this.$route.params.brandSlug) {
                return "brand";
            }
            if (this.$route.params.typeSlug) {
                return "type";
            }
            if (this.$route.params.concernSlug) {
                return "concern";
            }
            if (this.originSlug) {
                return "origin";
            }
            // /best/{type}-for-{concern}: without this the page had no intro
            // and was headed "Explore All Products".
            if (this.bestPair) {
                return "best";
            }
            return this.$route.params.slug ? "category" : null;
        },
        seoSlug: function () {
            return this.$route.params.brandSlug || this.$route.params.typeSlug || this.$route.params.concernSlug || this.originSlug
                || (this.bestPair ? this.$route.params.bestSlug : null) || this.$route.params.slug || null;
        },
        // /korean-skincare and /japanese-skincare share this component; the
        // route's meta says which origin page this is.
        originSlug: function () {
            const slug = this.$route.meta ? this.$route.meta.originSlug : null;
            return typeof slug === "string" && slug !== "" ? slug : null;
        },
        // /best/{type}-for-{concern}: the two halves of the one slug, or null
        // when this is not a /best page (or the slug is malformed - the
        // server answers 404 for those, so the listing simply stays unfiltered).
        bestPair: function () {
            const slug = this.$route.params.bestSlug;
            if (typeof slug !== "string" || slug === "") {
                return null;
            }
            const parts = slug.split("-for-");
            return parts.length === 2 && parts[0] !== "" && parts[1] !== "" ? parts : null;
        }
    },
    mounted() {
        this.ancestorsAndSelf();
    },
    methods: {
        onlyNumber: function (e) {
            return appService.onlyNumber(e);
        },
        underscoreToSpace: function (s) {
            return appService.underscoreToSpace(s);
        },
        // A category that was given a picture, not the shop's grey default.
        hasOwnPicture: function (category) {
            return typeof category.cover === "string" && category.cover !== "" && category.cover.indexOf("/images/default/") === -1;
        },
        colspanHideShow: function (event, id) {
            targetService.colspanHideShow(event, id);
        },
        showTarget: function (id, cClass) {
            targetService.showTarget(id, cClass);
        },
        hideTarget: function (id, cClass) {
            targetService.hideTarget(id, cClass);
        },
        // A type, concern or /best page is headed by the collection's name
        // ("Best Sunscreen for Oil Control"); brand and category pages
        // already have theirs.
        onCollectionLoaded: function (seo) {
            const headed = this.seoType === "type" || this.seoType === "concern" || this.seoType === "best";
            this.collectionName = headed && seo && seo.name ? seo.name : null;
        },
        ancestorsAndSelf: function () {
            // A new listing starts clean. The page number, price range and
            // ticked brands and variations of the previous category, brand or
            // search were sent along to the new one, which gave it wrong or
            // empty results (page 3 of a category with one page, say).
            this.productSearchForm.page = 1;
            this.productSearchForm.min_price = null;
            this.productSearchForm.max_price = null;
            this.productSearchForm.variation = [];
            this.productVariations = [];
            this.productBrands = [];

            // ?sort= from the mobile menu's quick links ("New Arrivals").
            const sort = this.$route.query.sort;
            const sorts = ["newest", "price_low_to_high", "price_high_to_low", "top_rated"];
            this.productSearchForm.sort_by = typeof sort === "string" && sorts.includes(sort) ? sort : null;
            this.productSortBy = this.productSearchForm.sort_by;

            const categorySlug = this.categorySlug;

            if (categorySlug) {
                this.loading.isActive = true;
                this.productSearchForm.category = categorySlug;
                this.$store.dispatch("frontendProductCategory/ancestorsAndSelf", categorySlug).then(res => {
                    this.loading.isActive = false;
                }).catch((err) => {
                    this.loading.isActive = false;
                });
            } else {
                this.productSearchForm.category = null;
            }

            if (typeof this.$route.query.name !== "undefined" && this.$route.query.name !== "") {
                this.productSearchForm.name = this.$route.query.name;
            } else {
                this.productSearchForm.name = null;
            }

            const brandSlug = this.$route.params.brandSlug;
            this.productSearchForm.brand_slug = typeof brandSlug === "string" && brandSlug !== "" ? brandSlug : null;

            // /best/{type}-for-{concern} carries both halves in one slug; no
            // type or concern slug contains "-for-", so the split is safe.
            const bestPair = this.bestPair;
            const typeSlug = this.$route.params.typeSlug || (bestPair ? bestPair[0] : null);
            this.productSearchForm.type = typeof typeSlug === "string" && typeSlug !== "" ? typeSlug : null;
            const concernSlug = this.$route.params.concernSlug || (bestPair ? bestPair[1] : null);
            this.productSearchForm.concern = typeof concernSlug === "string" && concernSlug !== "" ? concernSlug : null;
            this.productSearchForm.origin = this.originSlug;
            this.collectionName = null;

            if (typeof this.$route.query.brand !== "undefined" && this.$route.query.brand !== "") {
                this.productSearchForm.brand = JSON.stringify([this.$route.query.brand]);
            } else {
                this.productSearchForm.brand = [];
            }

            this.loading.isActive = true;
            this.resultsLoaded = false;
            this.loadFailed = false;
            this.$store.dispatch("frontendProduct/categoryWiseProducts", this.productSearchForm).then(res => {
                this.productPrice.range = [0, res.data.data.max_price];
                this.maxRange = res.data.data.max_price;
                this.loading.isActive = false;
                this.resultsLoaded = true;
            }).catch((err) => {
                this.loading.isActive = false;
                // Not "nothing found": the shelf was never read.
                this.loadFailed = true;
            });
        },
        async products(page = 1) {
            this.loadingContent.isActive = true;
            this.loadFailed = false;
            this.productSearchForm.page = page;
            await this.$store.dispatch("frontendProduct/categoryWiseProducts", this.productSearchForm).then(res => {
                this.loadingContent.isActive = false;
                this.resultsLoaded = true;
            }).catch((err) => {
                this.loadingContent.isActive = false;
                this.loadFailed = true;
            });
        },
        // The retry of the failure state: the same query, the same page.
        retryProducts() {
            return this.products(this.productSearchForm.page || 1);
        },
        sortByOption: function (event, sortBy) {
            this.productSearchForm.sort_by = sortBy;
            this.products();
        },
        priceOptionRange() {
            this.productSearchForm.min_price = this.productPrice.range[0];
            this.productSearchForm.max_price = this.productPrice.range[1];
            this.products();
        },
        priceOptionUpdate() {
            this.productPrice.range = [this.productPrice.range[0], this.productPrice.range[1]];
            this.productSearchForm.min_price = this.productPrice.range[0];
            this.productSearchForm.max_price = this.productPrice.range[1];
            this.products();
        },
        brandOption: function (event, brand) {
            if (event.target.checked) {
                this.productBrands.push(brand);
            } else {
                for (let i = 0; i < this.productBrands.length; i++) {
                    if (this.productBrands[i] === brand) {
                        this.productBrands.splice(i, 1);
                    }
                }
            }
            this.productSearchForm.brand = JSON.stringify(this.productBrands);
            this.products();
        },
        variationPicked: function (attribute, option) {
            return this.productVariations.some(picked => picked.attribute === attribute && picked.option === option);
        },
        // The only way out of an empty result was the browser's back button.
        // Drops every tick, the price range and the typed search; a search is
        // dropped through the URL so the $route watcher reloads the listing.
        clearFilters: function () {
            this.productBrands = [];
            this.productVariations = [];
            this.productSearchForm.brand = [];
            this.productSearchForm.variation = [];
            this.productSearchForm.min_price = null;
            this.productSearchForm.max_price = null;
            this.productSearchForm.sort_by = null;
            this.productSortBy = null;
            this.productPrice.range = [0, this.maxRange];

            if (this.searchedName) {
                const query = Object.assign({}, this.$route.query);
                delete query.name;
                this.$router.push({ name: this.$route.name, params: this.$route.params, query: query });

                return;
            }

            this.products();
        },
        variationOption: function (event, attribute, option) {
            if (event.target.checked) {
                this.productVariations.push({
                    attribute: attribute,
                    option: option
                });
            } else {
                for (let i = 0; i < this.productVariations.length; i++) {
                    if (this.productVariations[i].attribute === attribute && this.productVariations[i].option === option) {
                        this.productVariations.splice(i, 1);
                    }
                }
            }
            this.productSearchForm.variation = JSON.stringify(this.productVariations);
            this.products();
        },
    },
    watch: {
        $route() {
            this.ancestorsAndSelf();
        }
    }
}
</script>
