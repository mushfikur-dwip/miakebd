<template>
    <SliderComponent />

    <!-- The shop's introduction as a slim strip card under the hero (the
         owner asked for it there, like the thin promo strips other shops run,
         2026-10-23): the carousel opens the page, then this low band - words
         left, button right. Still the page's h1, still the three admin-written
         lines (Settings -> Site -> Homepage introduction). The card is inside
         the container, not the container itself, so on phones it keeps the
         page's side margins. -->
    <section class="container mb-6 sm:mb-10" aria-labelledby="storefront-heading">
        <div class="storefront-welcome">
            <div>
                <p class="storefront-eyebrow">{{ setting.site_homepage_label || 'Suglow · Beauty & everyday care' }}</p>
                <h1 id="storefront-heading">{{ setting.site_homepage_title || 'Find your everyday glow.' }}</h1>
                <p class="storefront-intro">{{ setting.site_homepage_description || 'Explore skincare, makeup and beauty essentials in Bangladesh.' }}</p>
            </div>
            <router-link :to="{ name: 'frontend.product' }" class="storefront-shop-link">
                {{ $t('label.explore_all_products') }}
                <i class="lab-line-chevron-right rtl:rotate-180" aria-hidden="true"></i>
            </router-link>
        </div>
    </section>

    <!-- From here down the page fills in from the top (2026-11-11). Every
         section asks the shop for its rows and used to appear the moment its
         own answer came, wherever that was on the page: the questions block
         was painted right under the welcome strip and then pushed 3,200px
         down as the banner, the categories and the product rows arrived
         above it (measured on a phone: layout shift 0.2 to 0.7, the only
         reason PageSpeed's "Agentic Browsing" stood at 2/3). Now a section
         takes its place only once it and every section above it have their
         answers - see held() - so nothing that is on the screen moves. The
         sections still ask at the same moment as before; only the showing
         waits. -->
    <div :class="hold('banner')">
        <HomeBannerComponent @settled="settle('banner')" />
    </div>

    <div :class="hold('mobile')">
        <MobileSectionComponent @settled="settle('mobile')" />
    </div>

    <div :class="hold('category')">
        <CategoryComponent @settled="settle('category')" />
    </div>

    <!-- Below-the-fold sections render (and fetch) only as they approach the
         viewport — see LazyRenderComponent. -->
    <LazyRenderComponent :class="hold('promotion')">
        <PromotionComponent @settled="settle('promotion')" />
    </LazyRenderComponent>

    <LazyRenderComponent :class="hold('productSection')">
        <ProductSectionComponent @settled="settle('productSection')" />
    </LazyRenderComponent>

    <LazyRenderComponent :class="hold('mostPopular')">
        <MostPopularComponent @settled="settle('mostPopular')" />
    </LazyRenderComponent>

    <LazyRenderComponent :class="hold('flashSale')">
        <FlashSaleComponent @settled="settle('flashSale')" />
    </LazyRenderComponent>

    <LazyRenderComponent :class="hold('brand')">
        <ProductBrandComponent @settled="settle('brand')" />
    </LazyRenderComponent>

    <LazyRenderComponent :class="hold('benefit')">
        <BenefitComponent @settled="settle('benefit')" />
    </LazyRenderComponent>

    <!-- The questions come with the page itself and ask the shop nothing, so
         they have no answer of their own to wait for: they show together
         with the last section above them. -->
    <div :class="hold('benefit')">
        <HomepageFaqComponent :faqs="setting.homepage_faqs" />
    </div>
</template>

<script>
import SliderComponent from "./SliderComponent.vue";
import HomeBannerComponent from "./HomeBannerComponent.vue";
import MobileSectionComponent from "./MobileSectionComponent.vue";
import CategoryComponent from "./CategoryComponent.vue";
import PromotionComponent from "./PromotionComponent.vue";
import BenefitComponent from "./BenefitComponent.vue";
import ProductSectionComponent from "./ProductSectionComponent.vue";
import FlashSaleComponent from "./FlashSaleComponent.vue";
import ProductBrandComponent from "./ProductBrandComponent.vue";
import MostPopularComponent from "./MostPopularComponent.vue";
import LazyRenderComponent from "../components/LazyRenderComponent.vue";
import HomepageFaqComponent from "./HomepageFaqComponent.vue";

// The sections that ask the shop for something, in the order they sit on the
// page. The names are the ones the template passes to hold() and settle().
const SECTIONS = ['banner', 'mobile', 'category', 'promotion', 'productSection', 'mostPopular', 'flashSale', 'brand', 'benefit'];

// A waiting section takes no room and shows nothing, but it is still laid
// out: the category carousel works out its slides while it waits, which
// display:none would not let it do.
const HELD = 'h-0 overflow-hidden invisible';

// How long the page waits for a section that does not answer before it shows
// what it has. A cold API cache was measured at 4.4s for the slowest answers.
const PATIENCE = 10000;

export default {
    name: "HomeComponent",
    components: {
        MostPopularComponent,
        FlashSaleComponent,
        BenefitComponent,
        SliderComponent,
        HomeBannerComponent,
        MobileSectionComponent,
        CategoryComponent,
        PromotionComponent,
        ProductSectionComponent,
        ProductBrandComponent,
        LazyRenderComponent,
        HomepageFaqComponent,
    },
    data() {
        return {
            // The sections whose answers are in, by name.
            settled: {},
        };
    },
    computed: {
        setting() {
            return this.$store.getters['frontendSetting/lists'];
        },
    },
    mounted() {
        this.patience = setTimeout(() => this.release(), PATIENCE);
    },
    beforeUnmount() {
        clearTimeout(this.patience);
    },
    methods: {
        // A section says this once, when its first answers are in - or have failed.
        settle(name) {
            this.settled[name] = true;
        },
        // Stops waiting: a section that never answers must not keep the rest of the page back.
        release() {
            SECTIONS.forEach(name => this.settle(name));
        },
        // A section waits for itself and for every section above it.
        held(name) {
            return SECTIONS.slice(0, SECTIONS.indexOf(name) + 1).some(section => !this.settled[section]);
        },
        hold(name) {
            return this.held(name) ? HELD : '';
        },
    },
};
</script>
