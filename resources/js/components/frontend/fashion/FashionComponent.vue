<template>
    <!-- /fashion: the fashion department's front page - a shop inside the
         shop. The banner, one picture button per department (Women, Men,
         Bags), one tile per category the owner has added under each, then the
         newest, best-selling and discounted fashion products.

         Everything comes from two answers: GET frontend/fashion
         (App\Support\FashionPage - the same words the server already rendered
         for crawlers and put in the page's markup) and GET
         frontend/fashion/products (the product rows, which carry the
         shopper's own wishlist flags). On a first visit both are already in
         the page (RootController::fashionBootApi), so nothing waits. -->
    <section v-if="page" class="mb-8 sm:mb-12">
        <div class="container">
            <nav class="text-sm mb-4 text-heading" aria-label="Breadcrumb">
                <router-link :to="{ name: 'frontend.home' }" class="text-primary-dark hover:underline">{{ $t('label.home') }}</router-link>
                <span class="mx-1" aria-hidden="true">›</span>
                <span>{{ page.name }}</span>
            </nav>

            <!-- The owner's banner (the Fashion category's "banner" picture),
                 shown whole like the home page's wide banner. The page's
                 largest paint, so it is not lazy. -->
            <img v-if="page.banner" :src="page.banner" :alt="page.heading" width="1689" height="600"
                fetchpriority="high" decoding="async" class="w-full h-auto block rounded-2xl mb-5 sm:mb-8">

            <div class="storefront-welcome mb-6 sm:mb-10">
                <div>
                    <p class="storefront-eyebrow">{{ page.eyebrow }}</p>
                    <h1 id="fashion-heading">{{ page.heading }}</h1>
                    <p v-if="lead" class="storefront-intro">{{ lead }}</p>
                </div>
            </div>

            <!-- One picture button per department, in the order the owner
                 keeps them: Women, Men, Bags. A department without a picture
                 yet gets a tinted block with its name - never the grey
                 placeholder. -->
            <div v-if="departments.length" class="grid gap-3 sm:gap-6 mb-8 sm:mb-12" :class="departmentColumns">
                <router-link v-for="(department, index) in departments" :key="department.id"
                    :to="categoryRoute(department.slug)"
                    class="group relative block overflow-hidden rounded-2xl aspect-[3/4] sm:aspect-[4/3]"
                    :class="department.image ? 'bg-cream' : tints[index % tints.length]">
                    <img v-if="department.image" :src="department.image" alt="" width="720" height="720"
                        :loading="page.banner ? 'lazy' : 'eager'" decoding="async"
                        class="absolute inset-0 w-full h-full object-cover transition-transform duration-500 group-hover:scale-105">
                    <span v-if="department.image" class="absolute inset-0 bg-gradient-to-t from-black/70 via-black/10 to-transparent" aria-hidden="true"></span>
                    <span class="absolute inset-x-0 bottom-0 p-3 sm:p-5 flex flex-col gap-0.5"
                        :class="department.image ? 'text-white' : 'text-heading'">
                        <span class="text-base sm:text-2xl font-bold uppercase tracking-wide leading-tight">{{ department.label }}</span>
                        <span class="text-xs sm:text-sm font-medium">{{ countLabel(department.count) }}</span>
                    </span>
                </router-link>
            </div>

            <!-- "Shop Women", "Shop Men", "Shop Bags": one tile per category
                 under the department. A category with nothing in it yet is
                 shown too, marked - the owner sees a new category the moment
                 it is saved. -->
            <section v-for="department in shelves" :key="'shelf-' + department.id" class="mb-8 sm:mb-12"
                :aria-labelledby="'fashion-shelf-' + department.id">
                <div class="flex items-center justify-between gap-4 mb-4 sm:mb-6">
                    <h2 :id="'fashion-shelf-' + department.id" class="text-2xl sm:text-4xl font-bold capitalize">
                        {{ $t('label.shop') }} {{ department.label }}
                    </h2>
                    <router-link :to="categoryRoute(department.slug)"
                        class="py-2 px-4 text-sm sm:py-3 sm:px-6 rounded-3xl capitalize sm:text-base font-semibold whitespace-nowrap bg-primary-slate text-primary-dark transition-all duration-300 hover:bg-primary hover:text-white">
                        {{ $t('label.view_all') }}
                    </router-link>
                </div>
                <div class="grid grid-cols-3 sm:grid-cols-4 lg:grid-cols-6 gap-3 sm:gap-6">
                    <router-link v-for="category in department.categories" :key="category.id"
                        :to="categoryRoute(category.slug)" class="storefront-category-card w-full rounded-2xl group">
                        <!-- alt="": the name is printed right under the
                             picture, in the same link. -->
                        <img v-if="category.image" :src="category.image" alt="" loading="lazy" decoding="async"
                            width="400" height="400" class="w-full aspect-square object-cover block rounded-xl">
                        <span v-else aria-hidden="true"
                            class="w-full aspect-square rounded-xl flex items-center justify-center text-2xl sm:text-3xl font-bold uppercase bg-primary-light text-primary-dark">
                            {{ initial(category.name) }}
                        </span>
                        <span class="text-sm sm:text-base font-semibold capitalize text-center pt-3 pb-1 px-1 overflow-hidden whitespace-nowrap text-ellipsis block group-hover:text-primary">
                            {{ category.name }}
                        </span>
                        <span v-if="category.count === 0" class="block text-center text-xs font-medium text-text pb-1">
                            {{ comingSoon }}
                        </span>
                    </router-link>
                </div>
            </section>

            <!-- New arrivals, best sellers, offers: the shop's own product
                 cards. A row with nothing in it is not drawn. -->
            <div v-if="products === null" class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-4 sm:gap-6 mb-8 sm:mb-12">
                <ProductCardSkeleton :count="4" />
            </div>
            <section v-for="row in rows" :key="'row-' + row.key" class="mb-8 sm:mb-12" :aria-labelledby="'fashion-row-' + row.key">
                <h2 :id="'fashion-row-' + row.key" class="text-2xl sm:text-4xl font-bold capitalize mb-5 sm:mb-7">{{ row.heading }}</h2>
                <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-4 sm:gap-6">
                    <ProductListComponent :products="row.products" />
                </div>
            </section>

            <!-- Nothing on sale yet: say so, and point somewhere useful. -->
            <div v-if="products !== null && rows.length === 0" class="py-10 px-4 mb-8 sm:mb-12 rounded-2xl bg-primary-light text-center">
                <h2 class="text-xl font-bold mb-2">New styles are on the way</h2>
                <p class="text-heading mb-6">The first {{ page.name.toLowerCase() }} products are being added. Until then, the whole shop is open.</p>
                <router-link :to="{ name: 'frontend.product' }"
                    class="h-11 px-6 inline-flex items-center rounded-full bg-primary text-white font-bold text-sm transition-all duration-300 hover:bg-primary-dark">
                    {{ $t('label.explore_all_products') }}
                </router-link>
            </div>
        </div>

        <!-- Cash on delivery, delivery, returns: the shop's own promises
             (Admin > Benefits), the same strip as the home page. -->
        <BenefitComponent />

        <div class="container">
            <section v-if="about.length || faqs.length" class="max-w-3xl mt-2" aria-labelledby="fashion-about">
                <h2 id="fashion-about" class="text-xl sm:text-2xl font-bold mb-3">About {{ page.eyebrow }}</h2>
                <p v-for="(paragraph, index) in about" :key="index" class="text-base leading-7 text-heading mb-3">{{ paragraph }}</p>

                <template v-if="faqs.length">
                    <h2 class="text-xl sm:text-2xl font-bold mt-8 mb-3">Frequently asked questions</h2>
                    <details v-for="(faq, index) in faqs" :key="faq.question" class="border-b border-gray-100" :open="index === 0">
                        <summary class="cursor-pointer py-3 font-medium">{{ faq.question }}</summary>
                        <p class="pb-4 leading-7 text-heading">{{ faq.answer }}</p>
                    </details>
                </template>
            </section>
        </div>
    </section>

    <!-- No fashion department (the category was switched off): the server
         answers this address with a 404; inside the app, say the same. -->
    <section v-else-if="missing" class="container py-16 text-center">
        <h1 class="text-2xl font-bold mb-4">Page not found</h1>
        <router-link :to="{ name: 'frontend.home' }" class="font-semibold text-primary-dark underline">{{ $t('label.home') }}</router-link>
    </section>
</template>

<script>
import axios from "axios";
import { useHead } from "@vueuse/head";
import { ref } from "vue";
import ProductListComponent from "../components/ProductListComponent.vue";
import ProductCardSkeleton from "../components/ProductCardSkeleton.vue";
import BenefitComponent from "../home/BenefitComponent.vue";

export default {
    name: "FashionComponent",
    components: { ProductListComponent, ProductCardSkeleton, BenefitComponent },
    // The tab title and description follow the page, as the server-rendered
    // HTML already does (RootController::fashion).
    setup() {
        const seoHead = ref({});
        useHead(seoHead);
        return { seoHead };
    },
    data() {
        return {
            page: null,
            // null until the rows have answered: only then is "nothing on
            // sale yet" something the page may say.
            products: null,
            missing: false,
            comingSoon: "Coming soon",
            // A department without a picture: one of the palette's soft
            // tones, a different one for each button.
            tints: ["bg-primary-light", "bg-cream-deep", "bg-blush"],
        };
    },
    computed: {
        departments: function () {
            return this.page && Array.isArray(this.page.departments) ? this.page.departments : [];
        },
        // The departments that have categories to show as tiles.
        shelves: function () {
            return this.departments.filter(department => Array.isArray(department.categories) && department.categories.length > 0);
        },
        // Three buttons side by side even on a phone, as the owner drew them;
        // four or more wrap two to a row there.
        departmentColumns: function () {
            const count = this.departments.length;

            if (count <= 1) {
                return "grid-cols-1";
            }
            if (count === 2) {
                return "grid-cols-2";
            }
            if (count === 3) {
                return "grid-cols-3";
            }

            return "grid-cols-2 lg:grid-cols-4";
        },
        intro: function () {
            return this.page && Array.isArray(this.page.intro) ? this.page.intro : [];
        },
        // The first paragraph sits under the heading; the rest with the questions.
        lead: function () {
            return this.intro.length > 0 ? this.intro[0] : "";
        },
        about: function () {
            return this.intro.slice(1);
        },
        faqs: function () {
            return this.page && Array.isArray(this.page.faqs) ? this.page.faqs : [];
        },
        rows: function () {
            const products = this.products || {};
            const name = this.page && this.page.name ? this.page.name : "";

            return [
                { key: "new", heading: this.$t("label.new_arrivals"), products: products.new_arrivals },
                { key: "best", heading: this.$t("label.best_selling"), products: products.best_sellers },
                { key: "offers", heading: (name + " " + this.$t("label.offers")).trim(), products: products.offers },
            ].filter(row => Array.isArray(row.products) && row.products.length > 0);
        },
    },
    mounted() {
        this.load();
    },
    methods: {
        load: function () {
            axios.get("frontend/fashion").then((res) => {
                this.page = res.data.data;
                this.setHead(this.page);
            }).catch((err) => {
                this.missing = true;
                console.error(err);
            });

            axios.get("frontend/fashion/products").then((res) => {
                this.products = res.data.data || {};
            }).catch(() => {
                // The rows did not answer: the page still has its
                // departments and categories, so it shows those.
                this.products = {};
            });
        },
        setHead: function (page) {
            if (!page || !page.title) {
                return;
            }
            this.seoHead = {
                title: page.title,
                meta: [{ name: "description", content: page.description || "" }],
            };
        },
        categoryRoute: function (slug) {
            return { name: "frontend.productCategory", params: { slug: slug } };
        },
        countLabel: function (count) {
            if (!count) {
                return this.comingSoon;
            }

            return count + " " + (count === 1 ? "item" : "items");
        },
        initial: function (name) {
            return (name || "").trim().charAt(0);
        },
    },
};
</script>
