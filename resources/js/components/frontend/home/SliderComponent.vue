<template>
    <LoadingComponent :props="loading" />
    <!-- No v-reveal: the hero is on screen at load and is the page's largest
         paint. The fade held it at opacity 0 until the observer fired, so the
         banner - preloaded by master.blade.php and already downloaded - was
         counted as painted 0.6-1s late. -->
    <section class="mb-4 sm:mb-20">
        <div class="container">
            <Swiper
                v-if="sliders.length > 0"
                dir="rtl"
                :slides-per-view="1"
                :speed="1000"
                :loop="sliders.length > 1"
                :navigation="sliders.length > 1"
                :pagination="sliders.length > 1 ? { clickable: true } : false"
                :autoplay="sliders.length > 1 ? { delay: 2500 } : false"
                :modules="modules"
                class="banner-swiper"
            >
                <!-- Desktop: the slides' real shape, 1689x600 (Slider's
                     `cover` conversion), so nothing is cut. Phones: 2:1
                     (~183px tall) - the whole desktop banner fits only at
                     ~130px, too small to read. A slide's phone image (a 2:1
                     design uploaded in Admin -> Slider) is shown whole there;
                     without one the desktop banner is cropped from the left,
                     where hero banners carry their offer text. -->
                <!-- Keyed by the slide's own id. Without a key Vue reused the
                     slide nodes when the list arrived, and Swiper - which has
                     its own copies of them while looping - was left showing
                     blank slides. -->
                <SwiperSlide v-for="(slider, index) in sliders" :key="slider.id">
                    <div class="relative overflow-hidden rounded-2xl sm:rounded-3xl aspect-[2/1] sm:aspect-[1689/600] isolate">
                        <component :is="safeLink(slider.link) ? 'a' : 'div'" :href="safeLink(slider.link) || null"
                            class="block w-full h-full">
                            <picture class="block w-full h-full">
                                <source v-if="slider.mobile_image" media="(max-width: 639px)" :srcset="slider.mobile_image">
                                <img class="w-full h-full object-cover"
                                    :class="slider.mobile_image ? '' : 'object-left sm:object-center'"
                                    :src="slider.image" :alt="slider.title || 'Suglow'"
                                    :loading="index === 0 ? 'eager' : 'lazy'"
                                    :fetchpriority="index === 0 ? 'high' : 'auto'" decoding="async">
                            </picture>
                        </component>

                        <div v-if="slider.title"
                            class="absolute inset-0 z-10 flex flex-col items-start justify-end gap-2 sm:gap-3 p-3 sm:p-10 bg-gradient-to-t from-black/60 via-black/20 to-transparent pointer-events-none">
                            <h2 class="max-w-xl text-lg sm:text-4xl font-bold text-white capitalize leading-snug sm:leading-11 line-clamp-2">
                                {{ slider.title }}
                            </h2>
                            <p v-if="slider.description"
                                class="hidden sm:block max-w-lg text-sm font-medium text-white/80 line-clamp-2">
                                {{ slider.description }}
                            </p>
                            <a v-if="safeLink(slider.link)" :href="safeLink(slider.link)"
                                class="pointer-events-auto mt-1 inline-flex items-center gap-2 py-2 px-5 sm:py-2.5 sm:px-7 rounded-full bg-primary text-white text-sm font-bold capitalize shadow-btn-primary transition-all duration-300 hover:bg-primary/90 active:scale-95">
                                {{ $t('label.shop_now') }}
                                <i class="lab-line-arrow-right text-xs rtl:rotate-180"></i>
                            </a>
                        </div>
                    </div>
                </SwiperSlide>
            </Swiper>
            <!-- Holds the hero's place until the slides arrive. An empty
                 section let its margin collapse through, and everything below
                 jumped when the banner appeared. -->
            <div v-else-if="!fetched" aria-hidden="true"
                class="aspect-[2/1] sm:aspect-[1689/600] rounded-2xl sm:rounded-3xl bg-gray-100 animate-pulse"></div>
        </div>
    </section>
</template>

<script>
import 'swiper/css';
import {Navigation, Pagination, Autoplay} from 'swiper/modules';
import {Swiper, SwiperSlide} from 'swiper/vue';
import statusEnum from "../../../enums/modules/statusEnum";
import sliderPositionEnum from "../../../enums/modules/sliderPositionEnum";
import LoadingComponent from "../components/LoadingComponent";
import linkService from "../../../services/linkService";

export default {
    name: "SliderComponent",
    components: {
        Swiper,
        SwiperSlide,
        LoadingComponent
    },
    setup() {
        return {
            modules: [Navigation, Pagination, Autoplay],
        }
    },
    data() {
        return {
            loading: {
                isActive: false
            },
            // False until the slider request settles; drives the placeholder.
            fetched: false,
            sliderProps: {
                search: {
                    paginate: 0,
                    order_column: 'id',
                    order_type: 'desc',
                    status: statusEnum.ACTIVE,
                    position: sliderPositionEnum.HERO
                }
            }
        }
    },
    computed: {
        sliders: function () {
            return this.$store.getters['frontendSlider/lists'];
        }
    },
    methods: {
        /**
         * The slide's link, or null when it is not safe to render.
         *
         * Same resolver the banner block uses, so a "javascript:" scheme saved
         * before App\Rules\SafeLink existed cannot execute here either.
         */
        safeLink: function (link) {
            const target = linkService.resolve(link);

            if (target.type === 'internal') {
                return target.path;
            }

            return target.type === 'external' ? target.href : null;
        }
    },
    mounted() {
        this.loading.isActive = true;
        this.$store.dispatch("frontendSlider/lists", this.sliderProps.search).then((res) => {
            this.loading.isActive = false;
            this.fetched = true;
        }).catch((err) => {
            this.loading.isActive = false;
            this.fetched = true;
        });
    }
}
</script>
