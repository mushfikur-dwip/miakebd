<template>
    <div id="mobile-category-canvas"
        class="fixed inset-0 z-50 bg-black/50 duration-300 transition-all invisible opacity-0">
        <div class="w-full h-dvh bg-white flex flex-col">
            <!-- Contents only from the first open, or once the page is idle after loading: see lazyPanel. -->
            <template v-if="panelReady">
                <!-- Header -->
                <div class="flex items-center justify-between p-4 border-b border-gray-200">
                    <h2 class="text-lg font-semibold text-gray-900">{{ $t('label.shop') }}</h2>
                    <button type="button" @click.prevent="hideTarget('mobile-category-canvas', 'canvas-active')"
                        :aria-label="$t('button.close')"
                        class="w-11 h-11 -m-1.5 flex items-center justify-center rounded-full bg-gray-100">
                        <i class="lab-line-circle-cross text-gray-600"></i>
                    </button>
                </div>

                <!-- Quick Actions -->
                <div class="px-4 py-4 bg-gray-50">
                    <div class="grid grid-cols-2 gap-3">
                        <router-link v-for="action in quickActions" 
                                    :key="action.name"
                                    :to="action.route"
                                    @click="hideTarget('mobile-category-canvas', 'canvas-active')"
                                    class="flex items-center justify-center gap-2 p-3 bg-white rounded-lg text-sm font-medium transition-all duration-200 hover:bg-gray-50 active:scale-95 border border-gray-100">
                            <!-- <i :class="action.icon"></i> -->
                            <span>{{ $t(action.label) }}</span>
                        </router-link>
                    </div>
                </div>

                <!-- Categories Grid -->
                <div class="flex-1 overflow-y-auto p-4">
                    <h3 class="text-sm font-medium text-gray-700 mb-3">{{ $t('label.categories') }}</h3>
                    <div v-if="categories.length > 0" class="grid grid-cols-3 gap-4">
                        <router-link v-for="category in limitedCategories" 
                                    :key="category.id"
                                    :to="{ name: 'frontend.productCategory', params: { slug: category.slug } }"
                                    @click="hideTarget('mobile-category-canvas', 'canvas-active')"
                                    class="flex flex-col items-center p-3 bg-white rounded-lg border border-gray-100 transition-all duration-200 hover:shadow-md active:scale-95">
                            <div class="w-12 h-12 mb-2 rounded-full bg-primary/10 flex items-center justify-center">
                                <img v-if="category.image" 
                                    :src="category.image" 
                                    :alt="category.name" 
                                    class="w-8 h-8 rounded-full object-cover">
                                <i v-else 
                                :class="getCategoryIcon(category.name)" 
                                class="text-lg text-primary"></i>
                            </div>
                            <span class="text-xs text-center text-gray-700 capitalize leading-tight">
                                {{ category.name }}
                            </span>
                        </router-link>
                    </div>

                    <!-- View All Button -->
                    <div class="mt-6 text-center" v-if="categories.length > 12 && !showAll">
                        <button @click="showAllCategories" type="button"
                                class="h-11 px-6 text-sm font-medium text-primary border border-primary rounded-lg hover:bg-primary/5">
                            {{ $t('button.view_all_categories') }}
                        </button>
                    </div>
                </div>
            </template>
        </div>
    </div>
</template>
<script>
import targetService from "../../../services/targetService";
import lazyPanel from "../../../composables/lazyPanel";

export default {
    name: "FrontendMobileCategoryComponent",
    mixins: [lazyPanel],
    data() {
        return {
            showAll: false,
            // Each opens a listing that really filters: the product listing
            // reads ?sort= (newest / price / rating) and nothing else, so the
            // old ?sort=best-selling and ?discount=true showed the plain
            // catalogue. Best sellers and offers have pages of their own.
            // `label` is the translation key the sheet prints; `name` stays the
            // stable identifier (it keys the v-for and the route test).
            quickActions: [
                {
                    name: 'Best Selling',
                    label: 'label.best_selling',
                    icon: 'lab-line-star text-yellow-500',
                    route: { name: 'frontend.mostPopular.products' }
                },
                {
                    name: 'New Arrivals',
                    label: 'label.new_arrivals',
                    icon: 'lab-line-sparkles text-green-500',
                    route: { name: 'frontend.product', query: { sort: 'newest' } }
                },
                {
                    name: 'My Wishlist',
                    label: 'label.wishlist',
                    icon: 'lab-line-heart text-red-500',
                    route: { name: 'frontend.wishlist' }
                },
                {
                    name: 'Special Offers',
                    label: 'label.offers',
                    icon: 'lab-line-tag text-blue-500',
                    route: { name: 'frontend.offers' }
                }
            ]
        };
    },
    computed: {
        setting: function () {
            return this.$store.getters['frontendSetting/lists'];
        },
        categories: function () {
            return this.$store.getters['frontendProductCategory/trees'];
        },
        limitedCategories: function () {
            return this.showAll ? this.categories : this.categories.slice(0, 12);
        }
    },
    methods: {
        showTarget: function (id, cClass) {
            targetService.showTarget(id, cClass);
        },
        hideTarget: function (id, cClass) {
            targetService.hideTarget(id, cClass);
        },
        // Only glyphs iconly.css really defines. The old map was mostly names
        // the font does not have (tshirt, palette, utensils, book, gamepad,
        // star, tag, phone, car, diamond, football), and every one of them
        // drew an empty circle - including "beauty" and "cosmetics", which is
        // most of this shop.
        getCategoryIcon: function (categoryName) {
            const iconMap = {
                'home': 'lab-line-home',
                'furniture': 'lab-line-home',
                'health': 'lab-line-cross',
                'medicine': 'lab-line-cross'
            };
            const key = categoryName.toLowerCase().trim();
            return iconMap[key] || 'lab-line-category';
        },
        showAllCategories: function () {
            this.showAll = true;
        }
    }
}
</script>