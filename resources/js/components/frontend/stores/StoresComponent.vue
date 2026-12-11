<template>
    <!-- /stores: the Rangpur store page. Everything here comes from
         GET frontend/stores (App\Support\StoresPage) - the same words the
         server already rendered for crawlers and put in the FAQPage markup,
         so what the shopper sees is what the assistants quote. -->
    <section class="mb-10 sm:mb-20">
        <div class="container">
            <nav class="text-sm mb-4 text-heading" aria-label="Breadcrumb">
                <router-link :to="{ name: 'frontend.home' }" class="text-primary hover:underline">Home</router-link>
                <span class="mx-1" aria-hidden="true">›</span>
                <span>{{ crumb }}</span>
            </nav>

            <h1 class="text-3xl font-bold max-sm:text-xl mb-4">{{ heading }}</h1>
            <p v-for="(paragraph, index) in intro" :key="index" class="text-base leading-7 text-heading mb-3">{{ paragraph }}</p>

            <!-- One outlet per row, so its live map is wide: in a wide frame
                 Google draws the listing's own card (name, rating, reviews)
                 and pin; in a narrow one only the streets around it. -->
            <div class="grid gap-6 my-8">
                <article v-for="store in stores" :key="store.id" :id="store.id"
                    class="grid gap-5 rounded-2xl border border-gray-100 bg-white p-5 shadow-sm md:grid-cols-5">
                    <div class="md:col-span-2">
                        <h2 class="text-xl font-semibold mb-2">{{ store.name }}</h2>
                        <p class="text-heading mb-1">{{ store.street }}, {{ store.locality }} {{ store.postal_code }}</p>
                        <p class="text-sm text-gray-600 mb-3">{{ store.landmark }}</p>
                        <p v-if="store.hours_text" class="text-heading mb-1">
                            <span class="font-medium">Opening hours:</span> {{ store.hours_text }}
                        </p>
                        <p v-if="store.hours_bn" lang="bn" class="text-sm text-gray-600 mb-3">{{ store.hours_bn }}</p>
                        <p class="mb-4">
                            <a :href="'tel:' + store.phone" dir="ltr" class="font-medium text-primary hover:underline">{{ store.phone_text }}</a>
                            <span class="text-sm text-gray-600"> · 24/7</span>
                        </p>
                        <div class="flex flex-wrap gap-3">
                            <a :href="store.directions_url || store.maps_url" target="_blank" rel="noopener"
                                class="inline-flex items-center rounded-full bg-primary px-5 py-2.5 text-sm font-semibold text-white">
                                Get directions
                            </a>
                            <a :href="store.maps_url" target="_blank" rel="noopener"
                                class="inline-flex items-center rounded-full border border-primary px-5 py-2.5 text-sm font-semibold text-primary">
                                Open in Google Maps
                            </a>
                            <router-link :to="{ name: 'frontend.product' }"
                                class="inline-flex items-center rounded-full border border-primary px-5 py-2.5 text-sm font-semibold text-primary">
                                Order online
                            </router-link>
                        </div>
                        <p v-if="store.review_url" class="mt-4 text-sm">
                            <a :href="store.review_url" target="_blank" rel="noopener nofollow" class="font-medium text-primary hover:underline">
                                Visited this store? Review it on Google →
                            </a>
                        </p>
                    </div>
                    <!-- The outlet's Google listing, live. Fixed height, so
                         nothing moves when it arrives; loaded only as the
                         shopper scrolls near it. -->
                    <div v-if="store.embed_url" class="md:col-span-3 overflow-hidden rounded-xl bg-gray-100 h-[320px] md:h-[380px]">
                        <iframe :src="store.embed_url" :title="'Google map: ' + store.name" loading="lazy"
                            referrerpolicy="no-referrer-when-downgrade" allowfullscreen
                            class="block h-full w-full border-0"></iframe>
                    </div>
                </article>
            </div>

            <section v-if="brands.length" class="mb-8">
                <h2 class="text-xl font-semibold mb-3">{{ page.brands_heading }}</h2>
                <div class="flex flex-wrap gap-2">
                    <router-link v-for="brand in brands" :key="brand.path" :to="brand.path"
                        class="inline-flex items-center gap-1.5 rounded-full border border-gray-200 px-4 py-1.5 text-sm hover:border-primary hover:text-primary">
                        {{ brand.name }}<span class="text-xs text-gray-500">{{ brand.count }}</span>
                    </router-link>
                </div>
            </section>

            <p v-if="page && page.korean_path" class="mb-8">
                <router-link :to="page.korean_path" class="font-medium text-primary hover:underline">
                    Every Korean skincare and cosmetics product at Suglow, with current prices →
                </router-link>
            </p>

            <section v-if="japaneseBrands.length" class="mb-8">
                <h2 class="text-xl font-semibold mb-3">{{ page.japanese_heading }}</h2>
                <div class="flex flex-wrap gap-2">
                    <router-link v-for="brand in japaneseBrands" :key="brand.path" :to="brand.path"
                        class="inline-flex items-center gap-1.5 rounded-full border border-gray-200 px-4 py-1.5 text-sm hover:border-primary hover:text-primary">
                        {{ brand.name }}<span class="text-xs text-gray-500">{{ brand.count }}</span>
                    </router-link>
                </div>
                <p v-if="page.japanese_path" class="mt-3">
                    <router-link :to="page.japanese_path" class="font-medium text-primary hover:underline">
                        Every Japanese skincare and cosmetics product at Suglow, with current prices →
                    </router-link>
                </p>
            </section>

            <section v-if="categories.length" class="mb-8">
                <h2 class="text-xl font-semibold mb-3">What you will find in store</h2>
                <div class="flex flex-wrap gap-2">
                    <router-link v-for="category in categories" :key="category.path" :to="category.path"
                        class="inline-flex items-center rounded-full border border-gray-200 px-4 py-1.5 text-sm hover:border-primary hover:text-primary">
                        {{ category.name }}
                    </router-link>
                </div>
            </section>

            <section v-if="faqs.length" class="mb-8">
                <h2 class="text-xl font-semibold mb-3">Frequently asked questions</h2>
                <details v-for="(faq, index) in faqs" :key="faq.question" class="border-b border-gray-100" :open="index === 0">
                    <summary class="cursor-pointer py-3 font-medium">{{ faq.question }}</summary>
                    <p class="pb-4 leading-7 text-heading">{{ faq.answer }}</p>
                </details>
            </section>

            <!-- The same answers in Bangla (StoresPage::bangla). -->
            <section v-if="bangla" lang="bn" class="mb-8">
                <h2 class="text-xl font-semibold mb-3">{{ bangla.heading }}</h2>
                <p class="text-base leading-7 text-heading mb-3">{{ bangla.intro }}</p>
                <details v-for="faq in banglaFaqs" :key="faq.question" class="border-b border-gray-100">
                    <summary class="cursor-pointer py-3 font-medium">{{ faq.question }}</summary>
                    <p class="pb-4 leading-7 text-heading">{{ faq.answer }}</p>
                </details>
            </section>
        </div>
    </section>
</template>

<script>
import axios from "axios";
import { useHead } from "@vueuse/head";
import { ref } from "vue";

export default {
    name: "StoresComponent",
    // The tab title and description follow the page, as the server-rendered
    // HTML already does (RootController::stores).
    setup() {
        const seoHead = ref({});
        useHead(seoHead);
        return { seoHead };
    },
    data() {
        return {
            page: null,
        };
    },
    computed: {
        heading: function () {
            return this.page && this.page.heading ? this.page.heading : "";
        },
        // The short name for the trail ("Stores in Rangpur"); the heading
        // itself is a sentence.
        crumb: function () {
            return this.page && this.page.crumb ? this.page.crumb : this.heading;
        },
        intro: function () {
            return this.page && Array.isArray(this.page.intro) ? this.page.intro : [];
        },
        bangla: function () {
            return this.page && this.page.bangla && this.page.bangla.heading ? this.page.bangla : null;
        },
        banglaFaqs: function () {
            return this.bangla && Array.isArray(this.bangla.faqs) ? this.bangla.faqs : [];
        },
        stores: function () {
            return this.page && Array.isArray(this.page.stores) ? this.page.stores : [];
        },
        brands: function () {
            return this.page && Array.isArray(this.page.brands) ? this.page.brands : [];
        },
        japaneseBrands: function () {
            return this.page && Array.isArray(this.page.japanese_brands) ? this.page.japanese_brands : [];
        },
        categories: function () {
            return this.page && Array.isArray(this.page.categories) ? this.page.categories : [];
        },
        faqs: function () {
            return this.page && Array.isArray(this.page.faqs) ? this.page.faqs : [];
        },
    },
    mounted() {
        this.load();
    },
    methods: {
        load: function () {
            axios.get("frontend/stores").then((res) => {
                this.page = res.data.data;
                this.setHead(this.page);
            }).catch((err) => {
                console.error(err);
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
    },
};
</script>
