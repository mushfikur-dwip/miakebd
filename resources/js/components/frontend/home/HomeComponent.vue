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

    <HomeBannerComponent />

    <MobileSectionComponent />

    <CategoryComponent />

    <!-- Below-the-fold sections render (and fetch) only as they approach the
         viewport — see LazyRenderComponent. -->
    <LazyRenderComponent>
        <PromotionComponent />
    </LazyRenderComponent>

    <LazyRenderComponent>
        <ProductSectionComponent />
    </LazyRenderComponent>

    <LazyRenderComponent>
        <MostPopularComponent />
    </LazyRenderComponent>

    <LazyRenderComponent>
        <FlashSaleComponent />
    </LazyRenderComponent>

    <LazyRenderComponent>
        <ProductBrandComponent />
    </LazyRenderComponent>

    <LazyRenderComponent>
        <BenefitComponent />
    </LazyRenderComponent>

    <HomepageFaqComponent :faqs="setting.homepage_faqs" />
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
    computed: {
        setting() {
            return this.$store.getters['frontendSetting/lists'];
        },
    },
};
</script>
