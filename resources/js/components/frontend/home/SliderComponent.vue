<template>
    <LoadingComponent :props="loading" />
    <!-- No v-reveal: the hero is on screen at load and is the page's largest
         paint. The fade held it at opacity 0 until the observer fired, so the
         banner - preloaded by master.blade.php and already downloaded - was
         counted as painted 0.6-1s late. -->
    <!-- mb-8, not the old mb-20: the introduction band now sits right under
         the hero (HomeComponent) and brings its own breathing room. -->
    <section v-if="sliders.length > 0 || !fetched" class="mb-4 sm:mb-8">
        <div class="container">
            <!-- Plain Swiper markup, turned into the carousel one frame after
                 the first slide has been painted (initHero). swiper/vue
                 started Swiper inside the render, and Swiper's setup and
                 measuring then sat in front of the banner - the page's
                 largest paint. swiper.css lays this out as Swiper will: the
                 first slide in the box, the rest beside it out of view. -->
            <div v-if="sliders.length > 0" ref="hero" dir="rtl" class="swiper banner-swiper">
                <div class="swiper-wrapper">
                <!-- Every width shows the whole banner, in its own 1689x600
                     shape (Slider's `cover` conversion). Phones used to crop
                     it to 2:1 from the left, which cut off the right third -
                     the products - of every banner. The 2:1 phone images
                     (Admin -> Slider -> Mobile image) are used only once every
                     slide has one: the slides must share one shape, and a
                     banner squeezed into the other shape would be cut again. -->
                <!-- Keyed by the slide's own id. Without a key Vue reused the
                     slide nodes when the list arrived, and Swiper - which has
                     its own copies of them while looping - was left showing
                     blank slides. -->
                <div v-for="(slider, index) in sliders" :key="slider.id" class="swiper-slide">
                    <!-- Reserve the banner's shape before image decode and
                         carousel setup. Scoped media rules below also keep
                         older product-image CSS from making it square. -->
                    <div class="hero-box relative overflow-hidden rounded-2xl sm:rounded-3xl isolate"
                        :class="phoneImages ? 'hero-box--phone' : ''">
                        <component :is="safeLink(slider.link) ? 'a' : 'div'" :href="safeLink(slider.link) || null"
                            class="hero-media absolute inset-0 block">
                            <picture class="hero-picture block w-full h-full">
                                <source v-if="phoneImages" media="(max-width: 639px)" :srcset="slider.mobile_image">
                                <img class="hero-image block w-full h-full object-cover" width="1689" height="600"
                                    :src="slider.image" :alt="slideName(slider)"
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
                                <i class="lab-line-chevron-right text-xs rtl:rotate-180"></i>
                            </a>
                        </div>
                    </div>
                </div>
                </div>
                <template v-if="sliders.length > 1">
                    <button ref="heroPrev" type="button" :aria-label="$t('label.previous')" class="swiper-button-prev"></button>
                    <button ref="heroNext" type="button" :aria-label="$t('label.next')" class="swiper-button-next"></button>
                    <div ref="heroPagination" class="swiper-pagination"></div>
                </template>
            </div>
            <!-- Holds the hero's place until the slides arrive. An empty
                 section let its margin collapse through, and everything below
                 jumped when the banner appeared. -->
            <div v-else-if="!fetched" aria-hidden="true"
                class="hero-box rounded-2xl sm:rounded-3xl bg-gray-100 animate-pulse"></div>
        </div>
    </section>
</template>

<script>
import 'swiper/css';
import 'swiper/css/navigation';
import 'swiper/css/pagination';
import Swiper from 'swiper';
import {Navigation, Pagination, Autoplay} from 'swiper/modules';
import afterPaint from "../../../services/afterPaint";
import whenVisitorIsHere from "../../../services/visitorHere";
import statusEnum from "../../../enums/modules/statusEnum";
import sliderPositionEnum from "../../../enums/modules/sliderPositionEnum";
import LoadingComponent from "../components/LoadingComponent";
import linkService from "../../../services/linkService";

export default {
    name: "SliderComponent",
    components: {
        LoadingComponent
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
        },
        // RootController::heroPreloads() applies the same rule, so the phone
        // image is preloaded only when it is the one shown.
        phoneImages: function () {
            return this.sliders.length > 0 && this.sliders.every(slider => !!slider.mobile_image);
        }
    },
    watch: {
        // Before Vue redraws the slides: in loop mode Swiper has reordered
        // them in the DOM, and destroy() puts them back. Rebuilt after.
        sliders: function () {
            this.destroyHero();
            this.$nextTick(() => this.scheduleHero());
        }
    },
    methods: {
        /** Starts the carousel after the slides on screen have been painted. */
        scheduleHero: function () {
            this.destroyHero();
            if (this.sliders.length > 0) {
                this.cancelHero = afterPaint(() => this.initHero());
            }
        },
        initHero: function () {
            const { hero, heroPrev, heroNext, heroPagination } = this.$refs;
            if (!hero) {
                return;
            }
            const many = this.sliders.length > 1;
            this.heroSwiper = new Swiper(hero, {
                modules: [Navigation, Pagination, Autoplay],
                slidesPerView: 1,
                speed: 1000,
                loop: many,
                // The theme supplies one arrow through ::after. Swiper 12
                // otherwise injects a second SVG into each button.
                navigation: many ? { prevEl: heroPrev, nextEl: heroNext, addIcons: false } : false,
                pagination: many ? { el: heroPagination, clickable: true } : false,
                autoplay: many ? { delay: 2500 } : false,
            });
            // Still until the visitor is here (services/visitorHere): a
            // banner that turned while the page was loading kept the screen
            // changing for PageSpeed's whole recording, and that was most of
            // the home page's Speed Index. The arrows and dots work at once.
            if (many && !this.visitorHere) {
                const swiper = this.heroSwiper;
                swiper.autoplay.stop();
                this.cancelVisitor = whenVisitorIsHere(() => {
                    this.visitorHere = true;
                    if (!swiper.destroyed) {
                        swiper.autoplay.start();
                    }
                });
            }
        },
        destroyHero: function () {
            if (this.cancelHero) {
                this.cancelHero();
                this.cancelHero = null;
            }
            if (this.cancelVisitor) {
                this.cancelVisitor();
                this.cancelVisitor = null;
            }
            if (this.heroSwiper && !this.heroSwiper.destroyed) {
                this.heroSwiper.destroy(true, true);
            }
            this.heroSwiper = null;
        },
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
        },
        /**
         * What a slide is called. Its picture is the whole link, so this alt
         * text is the link's name: the title when the slide has one, otherwise
         * where it leads - ".../product-category/baby-care" reads "Baby care".
         *
         * Every untitled slide used to be "Suglow", the name of the two logo
         * links, which lead to the home page (PageSpeed: links with one name
         * and different destinations).
         */
        slideName: function (slider) {
            if (slider.title) {
                return slider.title;
            }

            const link = this.safeLink(slider.link) || '';
            let last = '';

            try {
                const path = link.startsWith('/') ? link : new URL(link).pathname;
                last = path.split(/[?#]/)[0].split('/').filter(Boolean).pop() || '';
            } catch (e) {
                // No link, or not one with a path: the shop's name will do.
            }

            try {
                last = decodeURIComponent(last);
            } catch (e) {
                // A stray "%": keep the words as they were typed.
            }

            const words = last.replace(/[-_+]+/g, ' ').trim();

            return words ? words.charAt(0).toUpperCase() + words.slice(1) : 'Suglow';
        }
    },
    beforeUnmount() {
        this.destroyHero();
    },
    mounted() {
        // Slides the store already holds (back on the home page).
        this.scheduleHero();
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

<style scoped>
.banner-swiper {
    min-height: 0;
}

.banner-swiper > .swiper-wrapper,
.banner-swiper > .swiper-wrapper > .swiper-slide {
    height: auto;
}

/* The hero's shape, from a padding spacer rather than aspect-ratio: padding
   works in every browser, and the slide's link, picture and caption are all
   pinned to this box, so none of them depends on a percentage height
   resolving. 600 / 1689 = 35.524%, the banners' own shape. */
.hero-box::before {
    content: "";
    display: block;
    padding-top: 35.524%;
}

/* Own the whole media box rather than relying on low-specificity utility
   classes. A cached legacy `.swiper-slide img` rule forced banners into a
   square with object-fit:contain: at 1120px wide, its 398px image started
   361px below the top and only a bottom strip survived the hero's clipping. */
.banner-swiper .hero-media,
.banner-swiper .hero-picture,
.banner-swiper .hero-image {
    position: absolute;
    inset: 0;
    display: block;
    width: 100%;
    height: 100%;
}

.banner-swiper .hero-image {
    aspect-ratio: auto;
    object-fit: cover;
    object-position: center;
}

/* Every slide has a 2:1 phone image: phones show those instead. */
@media (max-width: 639px) {
    .hero-box--phone::before {
        padding-top: 50%;
    }
}
</style>
