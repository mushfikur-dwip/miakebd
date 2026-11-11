<template>
    <LoadingComponent :props="loading" />
    <section v-reveal v-if="categories.length > 0" class="storefront-categories mb-8 sm:mb-12" aria-labelledby="category-heading">
        <div class="container">
            <p class="storefront-eyebrow">A little inspiration</p>
            <h2 id="category-heading" class="text-2xl sm:text-4xl font-bold -mb-10">{{ $t('label.browse_by_categories') }}</h2>
            <Swiper :dir="direction" :speed="500" :loop="false" :watch-overflow="true" :navigation="true" :modules="modules" class="navigate-swiper" :breakpoints="breakpoints">
                <SwiperSlide v-for="category in categories" :key="category.id" class="mobile:!w-28">
                    <router-link :to="{name: 'frontend.productCategory', params: { slug: category.slug }}"
                                 class="storefront-category-card w-full rounded-2xl group">
                        <!-- alt="": the name is printed right under the picture,
                             in the same link. With the name as alt text too a
                             screen reader said it twice. -->
                        <img class="w-full aspect-square object-cover block rounded-xl" :src="category.thumb" alt="" loading="lazy" decoding="async">
                        <span class="text-sm sm:text-base font-semibold capitalize text-center pt-3 pb-1 px-1 overflow-hidden whitespace-nowrap text-ellipsis block group-hover:text-primary">
                            {{ category.name }}
                        </span>
                    </router-link>
                </SwiperSlide>
            </Swiper>
        </div>
    </section>
</template>

<script>

import {Navigation, Pagination, Autoplay} from 'swiper/modules';
import {Swiper, SwiperSlide} from 'swiper/vue';
import 'swiper/css';
import 'swiper/css/navigation';
import 'swiper/css/pagination';
import statusEnum from "../../../enums/modules/statusEnum";
import displayModeEnum from "../../../enums/modules/displayModeEnum";
import LoadingComponent from "../components/LoadingComponent";


export default {
    name: "CategoryComponent",
    components: {
        Swiper,
        SwiperSlide,
        LoadingComponent
    },
    // Said once, when the categories are in or the shop did not answer: the
    // home page keeps this block and everything under it back until then
    // (HomeComponent, held()).
    emits: ['settled'],
    setup() {
        return {
            modules: [Navigation, Pagination, Autoplay],
        }
    },
    data() {
        return {
            loading: {
                isActive: false,
            },
            settings: {
                itemsToShow: 6,
                wrapAround: false,
                snapAlign: "start"
            },
            breakpoints: {
                0: {slidesPerView: 'auto', spaceBetween: 16},
                640: {slidesPerView: 4, spaceBetween: 24},
                768: {slidesPerView: 5, spaceBetween: 24},
                1024: {slidesPerView: 6, spaceBetween: 24}
            },
        }
    },
    computed: {
        direction() {
            return this.$store.getters['globalState/lists']?.display_mode === displayModeEnum.RTL ? 'rtl' : 'ltr';
        },
        categories: function () {
            return this.$store.getters["frontendProductCategory/lists"];
        },
    },
    mounted() {
        this.loading.isActive = true;
        this.$store.dispatch("frontendProductCategory/lists", {
            paginate: 0,
            order_column: "id",
            order_type: "asc",
            parent_id: null,
            status: statusEnum.ACTIVE,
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

