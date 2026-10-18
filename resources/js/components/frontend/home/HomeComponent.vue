<template>
    <section class="storefront-welcome container" aria-labelledby="storefront-heading">
        <div>
            <p class="storefront-eyebrow">{{ setting.site_homepage_label || 'Suglow · Beauty & everyday care' }}</p>
            <h1 id="storefront-heading">{{ setting.site_homepage_title || 'Find your everyday glow.' }}</h1>
            <p class="storefront-intro">{{ setting.site_homepage_description || 'Explore skincare, makeup and beauty essentials in Bangladesh.' }}</p>
        </div>
        <router-link :to="{ name: 'frontend.product' }" class="storefront-shop-link">
            {{ $t('label.explore_all_products') }}
            <i class="lab-line-arrow-right rtl:rotate-180" aria-hidden="true"></i>
        </router-link>
    </section>

    <SliderComponent />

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
    },
    computed: {
        setting() {
            return this.$store.getters['frontendSetting/lists'];
        },
    },
};
</script>
