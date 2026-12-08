<template>
    <!-- The banner block under the hero: a row of small tiles, then the wide
         strip. Both come from sliders, filtered by position, so they reuse the
         slider admin instead of needing a module of their own. -->
    <section v-if="grid.length > 0 || wide.length > 0" class="mb-10 sm:mb-20">
        <div class="container">
            <div v-if="grid.length > 0" class="grid grid-cols-2 lg:grid-cols-4 gap-4 sm:gap-6">
                <BannerLinkComponent v-for="banner in grid" :key="banner.id" :link="banner.link">
                    <img class="w-full h-full object-cover rounded-2xl aspect-[540/336]" :src="banner.tile"
                        :alt="banner.title || 'Suglow'" loading="lazy" decoding="async">
                </BannerLinkComponent>
            </div>

            <div v-if="wide.length > 0" class="flex flex-col gap-4 sm:gap-6"
                :class="grid.length > 0 ? 'mt-4 sm:mt-6' : ''">
                <!-- The whole banner, on every screen (2026-11-03). From
                     2026-10-23 it was a 300px strip with a centre crop, which
                     cut the top and bottom off the artwork: the pre-winter
                     banner lost its badge and its 80% seal, and the owner
                     asked for it to fit. The admin asks for 1689x600 and the
                     cover conversion pads every upload to exactly that
                     (Fit::Fill), so width/height hold its box before the lazy
                     image arrives and the page below does not jump. -->
                <BannerLinkComponent v-for="banner in wide" :key="banner.id" :link="banner.link">
                    <img class="w-full h-auto rounded-2xl" :src="banner.image" width="1689" height="600"
                        :alt="banner.title || 'Suglow'" loading="lazy" decoding="async">
                </BannerLinkComponent>
            </div>
        </div>
    </section>
</template>

<script>
import statusEnum from "../../../enums/modules/statusEnum";
import sliderPositionEnum from "../../../enums/modules/sliderPositionEnum";
import BannerLinkComponent from "./BannerLinkComponent.vue";

export default {
    name: "HomeBannerComponent",
    components: {
        BannerLinkComponent
    },
    // Said once, when both rows are in: the home page keeps this block and
    // everything under it back until then (HomeComponent, held()).
    emits: ['settled'],
    data() {
        return {
            grid: [],
            wide: [],
        }
    },
    mounted() {
        // The two rows are asked for together and shown together. Shown one
        // by one, the block would open with its tiles and grow by the wide
        // strip a moment later - pushing down what the page had put under it.
        Promise.all([this.fetch(sliderPositionEnum.GRID), this.fetch(sliderPositionEnum.WIDE)]).then(([grid, wide]) => {
            this.grid = grid;
            this.wide = wide;
            this.$emit('settled');
        });
    },
    methods: {
        /**
         * vuex: false is the point here - the hero carousel reads
         * frontendSlider/lists out of the store, and committing a filtered
         * response would empty it. These rows stay local to this component.
         */
        fetch: function (position) {
            return this.$store.dispatch("frontendSlider/lists", {
                paginate: 0,
                order_column: "id",
                order_type: "asc",
                status: statusEnum.ACTIVE,
                position: position,
                vuex: false
            }).then(res => res.data.data).catch(() => []);
        }
    }
}
</script>
