<template>
    <LoadingComponent :props="loading" />

    <footer class="site-footer">
        <div class="container">
            <!-- Brand + newsletter band. Splitting these off the link grid is
                 what stops the columns fighting for width — the old layout put
                 seven .col-2 blocks (117% of one row) into a single flex-wrap,
                 so "Our Stores" was pushed onto a line of its own. -->
            <div class="flex flex-wrap items-center justify-between gap-8 py-12">
                <router-link :to="{ name: 'frontend.home' }" class="flex-shrink-0">
                    <img class="w-32 h-auto object-contain" :src="footerLogo" @error="onLogoError" alt="Suglow">
                </router-link>

                <form @submit.prevent="saveSubscription" class="w-full max-w-sm">
                    <label for="footer-newsletter-email" class="footer-heading block">
                        {{ $t('message.subscribe_to_our_newsletter') }}
                    </label>
                    <div class="flex w-full h-12 rounded-full p-1 bg-white/95 ring-1 ring-white/15">
                        <input id="footer-newsletter-email" type="email" autocomplete="email" required v-model="subscriptionProps.post.email"
                            :placeholder="$t('label.your_email_address')"
                            class="w-full min-w-0 h-full pl-5 pr-2 bg-transparent rounded-l-full text-sm">
                        <button type="submit" :disabled="loading.isActive"
                            class="text-sm font-semibold capitalize flex-shrink-0 px-6 h-full rounded-full bg-primary text-white whitespace-nowrap transition-all duration-300 hover:brightness-110 disabled:opacity-60 disabled:cursor-wait">
                            {{ $t('button.subscribe') }}
                        </button>
                    </div>
                </form>
            </div>

            <!-- auto-fit rather than a fixed column count: Top Categories and
                 Help are admin-driven and hidden when empty, so the number of
                 tracks varies. auto-fit redistributes the free space instead of
                 leaving a hole or overflowing onto a second row. -->
            <div class="footer-grid border-t border-white/10 py-12">
                <div v-if="featuredCategories.length > 0">
                    <h4 class="footer-heading">{{ $t('label.top_categories') }}</h4>
                    <nav class="flex flex-col gap-3.5">
                        <router-link v-for="category in featuredCategories" :key="category.id" class="footer-link"
                            :to="{ name: 'frontend.productCategory', params: { slug: category.slug } }">
                            {{ category.name }}
                        </router-link>
                    </nav>
                </div>

                <!-- The biggest product-type pages (/product-type/serum ...):
                     footer links are how every page hands them to Google. -->
                <div v-if="shopByTypes.length > 0">
                    <h4 class="footer-heading">{{ $t('label.shop_by_type') }}</h4>
                    <nav class="flex flex-col gap-3.5">
                        <router-link v-for="type in shopByTypes" :key="type.path" class="footer-link" :to="type.path">
                            {{ type.name }}
                        </router-link>
                    </nav>
                </div>

                <div>
                    <h4 class="footer-heading">Quick Links</h4>
                    <nav class="flex flex-col gap-3.5">
                        <!-- Blog sits in Quick Links so every page links to it.
                             Internal links from the footer are what let Google
                             discover and keep re-crawling the articles. -->
                        <router-link class="footer-link" :to="{ name: 'frontend.blog' }">
                            {{ $t('label.blog') }}
                        </router-link>
                        <router-link v-for="supportPage in supportPages" :key="supportPage.id" class="footer-link"
                            :to="{ name: 'frontend.page', params: { slug: supportPage.slug } }">
                            {{ supportPage.title }}
                        </router-link>
                    </nav>
                </div>

                <div v-if="legalPages.length > 0">
                    <h4 class="footer-heading">{{ $t('label.legal') }}</h4>
                    <nav class="flex flex-col gap-3.5">
                        <router-link v-for="legalPage in legalPages" :key="legalPage.id" class="footer-link"
                            :to="{ name: 'frontend.page', params: { slug: legalPage.slug } }">
                            {{ legalPage.title }}
                        </router-link>
                    </nav>
                </div>

                <div v-if="helpPages.length > 0">
                    <h4 class="footer-heading">{{ $t('label.help') }}</h4>
                    <nav class="flex flex-col gap-3.5">
                        <router-link v-for="helpPage in helpPages" :key="helpPage.id" class="footer-link"
                            :to="{ name: 'frontend.page', params: { slug: helpPage.slug } }">
                            {{ helpPage.title }}
                        </router-link>
                    </nav>
                </div>

                <!-- Offer links. Flash Sale is a real route; Clearance Sale and
                     Wholesale render only when those Product Sections exist, so
                     this column never shows a dead link. -->
                <div>
                    <h4 class="footer-heading">{{ $t('label.offer_link') }}</h4>
                    <nav class="flex flex-col gap-3.5">
                        <router-link class="footer-link" :to="{ name: 'frontend.offers' }">
                            {{ $t('label.offers') }}
                        </router-link>
                        <router-link class="footer-link" :to="{ name: 'frontend.flashSale.products' }">
                            {{ $t('label.flash_sale') }}
                        </router-link>
                        <router-link v-for="section in navSections" :key="section.id" class="footer-link"
                            :to="{ name: 'frontend.productSection.products', params: { slug: section.slug } }">
                            {{ section.name }}
                        </router-link>
                    </nav>
                </div>

                <!-- Our stores. Physical outlets, which is also what the Store
                     schema on the homepage declares — the two must agree. This
                     column gets two tracks so street lines break at the <br>
                     rather than mid-name. -->
                <div class="footer-stores">
                    <h4 class="footer-heading">{{ $t('label.our_stores') }}</h4>
                    <div class="flex flex-col gap-4">
                        <p class="text-[13px] text-white/60 leading-relaxed">
                            Shop 52, Level 1<br>RAMC Shopping Complex, Rangpur
                        </p>
                        <p class="text-[13px] text-white/60 leading-relaxed">
                            Prime Medical College Gate<br>Badarganj Road, Rangpur
                        </p>
                        <a :href="helplineDial" class="footer-helpline">
                            <i class="lab-line-call text-base"></i>
                            <span dir="ltr">{{ helplineNumber }}</span>
                        </a>
                    </div>
                </div>
            </div>
        </div>

        <div class="border-t border-white/10">
            <div class="container flex flex-wrap items-center justify-between gap-4 py-5">
                <p class="text-xs text-white/45">{{ setting.site_copyright }}</p>

                <SocialLinksComponent :setting="setting" :label="$t('label.follow_us')" size="14px"
                    nav-class="flex flex-wrap items-center gap-3"
                    link-class="footer-social inline-flex items-center justify-center" />
            </div>
        </div>
    </footer>
</template>


<script>
import statusEnum from "../../../enums/modules/statusEnum";
import axios from "axios";
import alertService from "../../../services/alertService";
import LoadingComponent from "../../frontend/components/LoadingComponent";
import menuSectionEnum from "../../../enums/modules/menuSectionEnum";
import forEach from "lodash/forEach";
import phoneService from "../../../services/phoneService";
import SocialLinksComponent from "../../frontend/components/SocialLinksComponent.vue";

export default {
    name: "FrontendFooterComponent",
    components: { LoadingComponent, SocialLinksComponent },
    data() {
        return {
            loading: {
                isActive: false,
            },
            legalPages: [],
            supportPages: [],
            helpPages: [],
            featuredCategories: [],
            // The published product-type pages, biggest first (max twelve).
            shopByTypes: [],
            // theme_footer_logo is a separate upload from the header logo and is
            // routinely left unset — which rendered a broken-image icon in the
            // corner of every page. Flipped by @error, see onLogoError().
            logoFailed: false,
            enums: {
                statusEnum: statusEnum,
                menuSectionEnum: menuSectionEnum
            },
            subscriptionProps: {
                post: {
                    email: ""
                }
            },
            errors: {},
        }
    },
    computed: {
        setting: function () {
            return this.$store.getters['frontendSetting/lists'];
        },
        footerLogo: function () {
            if (this.logoFailed) {
                return this.setting?.theme_logo;
            }

            return this.setting?.theme_footer_logo || this.setting?.theme_logo;
        },
        // "01709786330", however it was saved in Settings -> Company.
        helplineNumber: function () {
            return phoneService.display(this.setting?.company_phone || '01709786330', this.setting?.company_calling_code);
        },
        helplineDial: function () {
            return phoneService.dial(this.setting?.company_phone || '01709786330', this.setting?.company_calling_code);
        },
        // Same promoted sections as the header; reads the store the navbar
        // already fills, so the footer adds no request of its own.
        navSections: function () {
            const promoted = ['clearance-sale', 'wholesale'];
            const sections = this.$store.getters['frontendProductSection/lists'] || [];

            return promoted
                .map(slug => sections.find(section => section.slug === slug))
                .filter(Boolean);
        }
    },
    mounted() {
        this.loading.isActive = true;

        // Fetch pages
        this.$store.dispatch("frontendPage/lists", {
            paginate: 0,
            order_column: "id",
            order_type: "asc",
            status: this.enums.statusEnum.ACTIVE
        }).then(res => {
            if (res.data.data.length > 0) {
                forEach(res.data.data, (page) => {
                    if (page.menu_section_id === this.enums.menuSectionEnum.LEGAL) {
                        this.legalPages.push(page);
                    } else if (page.menu_section_id === this.enums.menuSectionEnum.HELP) {
                        this.helpPages.push(page);
                    } else {
                        this.supportPages.push(page);
                    }
                });
            }
        }).catch((err) => {
            console.error(err);
        });

        // Featured categories. This used to dispatch productCategory/lists,
        // which is the admin module — it calls admin/setting/product-category,
        // a route gated by a permission no customer has. Every storefront page
        // renders this footer, so every visitor got a 403 and the list was
        // always empty. The frontend route runs the same service and accepts
        // the same is_featured filter.
        //
        // Called directly rather than through frontendProductCategory/lists
        // because that module's state is shared with the homepage category
        // section, which wants every category, not just the featured ones.
        axios.get("frontend/product-category", {
            params: {
                paginate: 0,
                order_column: "id",
                order_type: "asc",
                status: this.enums.statusEnum.ACTIVE,
                is_featured: 1
            }
        }).then(res => {
            if (res.data.data && res.data.data.length > 0) {
                this.featuredCategories = res.data.data;
            }
            this.loading.isActive = false;
        }).catch((err) => {
            this.loading.isActive = false;
            console.error(err);
        });

        // Shop by type: the published /product-type pages, already sorted by
        // product count by the server (see CollectionSeoController::index).
        axios.get("frontend/collection/type").then(res => {
            if (res.data.data && res.data.data.length > 0) {
                this.shopByTypes = res.data.data.slice(0, 12);
            }
        }).catch((err) => {
            console.error(err);
        });
    },
    methods: {
        // Fall back to the header logo once, rather than re-firing @error in a
        // loop when that one is missing too — footerLogo returns theme_logo
        // after the flip, and if it is also broken the alt text stands in.
        onLogoError: function () {
            this.logoFailed = true;
        },
        saveSubscription: function () {
            try {
                const url = '/frontend/subscriber';
                this.loading.isActive = true;
                axios.post(url, this.subscriptionProps.post).then(res => {
                    this.loading.isActive = false;
                    this.subscriptionProps.post.email = "";
                    this.errors = {};
                    alertService.success(this.$t("message.subscribe"));
                }).catch((err) => {
                    this.loading.isActive = false;
                    alertService.error(err.response?.data?.errors?.email?.[0]
                        || err.response?.data?.message
                        || this.$t('message.something_went_wrong'));
                });
            } catch (err) {
                this.loading.isActive = false;
                alertService.error(err);
            }
        }
    }
}
</script>
