<template>
    <LoadingComponent :props="loading" />

    <!-- The trust strip above the footer (the owner's reference, 2026-10-24):
         what shopping here promises, in one white band every page carries.
         One outline icon set drawn here (the icon font mixed filled and line
         glyphs), revealed in a short stagger with the shield's tick drawing
         itself - v-reveal and app.css, compositor-only, off for reduced motion.
         The delivery and return promises match ShippingReturnText - the two
         must keep saying the same thing. Phones show the three side by side
         in one short row - icon over title and a short line (the owner marked
         that spot, 2026-10-24, and asked for "১০০% অরিজিনাল পণ্য"); from sm up, icon beside title and subtitle. -->
    <section class="bg-white border-t border-line/60" aria-label="Suglow promises">
        <div class="container grid grid-cols-3 gap-2 sm:gap-8 py-4 sm:py-8">
            <div class="trust-item" v-reveal="{ delay: 0 }">
                <span class="trust-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3.2 19 6v5.2c0 4.4-2.9 8.2-7 9.6-4.1-1.4-7-5.2-7-9.6V6l7-2.8Z"/><path class="trust-draw" d="m8.8 12.2 2.2 2.2 4.3-4.4"/></svg>
                </span>
                <div>
                    <p class="trust-title">নিশ্চিন্তে কেনাকাটা</p>
                    <p class="trust-sub">১০০% অরিজিনাল, আপনার প্রিয় সব ব্র্যান্ড</p>
                    <p class="trust-sub-short">১০০% অরিজিনাল পণ্য</p>
                </div>
            </div>
            <div class="trust-item" v-reveal="{ delay: 120 }">
                <span class="trust-icon trust-icon--move" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M2.8 6.5h10.7v9.3H2.8z"/><path d="M13.5 9.5h3.8l3.4 3.4v2.9h-7.2"/><circle cx="7" cy="17.4" r="1.9" fill="#fff"/><circle cx="17.2" cy="17.4" r="1.9" fill="#fff"/></svg>
                </span>
                <div>
                    <p class="trust-title">সারা বাংলাদেশে ডেলিভারি</p>
                    <p class="trust-sub">ক্যাশ অন ডেলিভারিতে, আপনার দরজায়</p>
                    <p class="trust-sub-short">ক্যাশ অন ডেলিভারি</p>
                </div>
            </div>
            <a :href="helplineDial" class="trust-item group" v-reveal="{ delay: 240 }">
                <span class="trust-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M4.5 13.5V12a7.5 7.5 0 0 1 15 0v1.5"/><path d="M4.5 13.5h2.7v5H5.6a1.1 1.1 0 0 1-1.1-1.1v-3.9Z"/><path d="M19.5 13.5h-2.7v5h1.6a1.1 1.1 0 0 0 1.1-1.1v-3.9Z"/><path d="M16.8 18.5c0 1.4-1.6 2.3-4.3 2.3"/></svg>
                </span>
                <div>
                    <p class="trust-title group-hover:text-primary transition-colors">পাশে আছি সবসময়</p>
                    <p class="trust-sub">কল করুন <span dir="ltr">{{ helplineNumber }}</span></p>
                    <p class="trust-sub-short">এক ট্যাপেই কল</p>
                </div>
            </a>
        </div>
    </section>

    <footer class="site-footer">
        <div class="container">
            <!-- Brand + newsletter band. Splitting these off the link grid is
                 what stops the columns fighting for width — the old layout put
                 seven .col-2 blocks (117% of one row) into a single flex-wrap,
                 so "Our Stores" was pushed onto a line of its own. -->
            <div class="flex flex-wrap items-center justify-between gap-8 py-12">
                <div class="flex-shrink-0 flex flex-col gap-4">
                    <router-link :to="{ name: 'frontend.home' }" class="w-fit">
                        <img class="w-32 h-auto object-contain" :src="footerLogo" @error="onLogoError" alt="Suglow"
                             width="800" height="450">
                    </router-link>

                    <!-- WhatsApp only (the owner, 2026-10-24: no number here, one
                         button that opens the chat). wa.me takes the helpline's
                         full international number - no plus, no trunk zero - so a
                         tap opens WhatsApp straight into a chat with the shop. -->
                    <a :href="whatsappLink" target="_blank" rel="noopener noreferrer" class="footer-wa">
                        <span class="footer-wa-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="currentColor">
                                <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51a12.8 12.8 0 0 0-.57-.01c-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347M12.05 21.785h-.004a9.87 9.87 0 0 1-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 0 1-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 0 1 2.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0 0 12.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 0 0 5.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 0 0-3.48-8.413" />
                            </svg>
                        </span>
                        <span class="flex flex-col leading-tight text-left">
                            <span class="text-[11px] font-medium text-white/80">প্রশ্ন আছে? চ্যাট করুন</span>
                            <span>WhatsApp-এ মেসেজ করুন</span>
                        </span>
                        <i class="lab-line-chevron-right text-xs ltr:ml-1 rtl:mr-1 rtl:rotate-180 transition-transform duration-300" aria-hidden="true"></i>
                    </a>
                </div>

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
                    <h2 class="footer-heading">{{ $t('label.top_categories') }}</h2>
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
                    <h2 class="footer-heading">{{ $t('label.shop_by_type') }}</h2>
                    <nav class="flex flex-col gap-3.5">
                        <router-link v-for="type in shopByTypes" :key="type.path" class="footer-link" :to="type.path">
                            {{ type.name }}
                        </router-link>
                    </nav>
                </div>

                <div>
                    <h2 class="footer-heading">Quick Links</h2>
                    <nav class="flex flex-col gap-3.5">
                        <!-- Blog sits in Quick Links so every page links to it.
                             Internal links from the footer are what let Google
                             discover and keep re-crawling the articles. -->
                        <router-link class="footer-link" :to="{ name: 'frontend.blog' }">
                            {{ $t('label.blog') }}
                        </router-link>
                        <!-- The Rangpur store page: a link from every page is how
                             "cosmetics shop in Rangpur" finds the two outlets. -->
                        <router-link class="footer-link" :to="{ name: 'frontend.stores' }">
                            {{ $t('label.our_stores') }}
                        </router-link>
                        <!-- The fashion department's front page: a link from
                             every page, once its category exists. -->
                        <router-link v-if="hasFashion" class="footer-link" :to="{ name: 'frontend.fashion' }">
                            {{ $t('label.fashion') }}
                        </router-link>
                        <router-link v-for="supportPage in supportPages" :key="supportPage.id" class="footer-link"
                            :to="{ name: 'frontend.page', params: { slug: supportPage.slug } }">
                            {{ supportPage.title }}
                        </router-link>
                    </nav>
                </div>

                <div v-if="legalPages.length > 0">
                    <h2 class="footer-heading">{{ $t('label.legal') }}</h2>
                    <nav class="flex flex-col gap-3.5">
                        <router-link v-for="legalPage in legalPages" :key="legalPage.id" class="footer-link"
                            :to="{ name: 'frontend.page', params: { slug: legalPage.slug } }">
                            {{ legalPage.title }}
                        </router-link>
                    </nav>
                </div>

                <div v-if="helpPages.length > 0">
                    <h2 class="footer-heading">{{ $t('label.help') }}</h2>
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
                    <h2 class="footer-heading">{{ $t('label.offer_link') }}</h2>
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
                    <h2 class="footer-heading">{{ $t('label.our_stores') }}</h2>
                    <div class="flex flex-col gap-4">
                        <p class="text-[13px] text-white/60 leading-relaxed">
                            Shop 52, Level 1<br>RAMC Shopping Complex, Rangpur
                        </p>
                        <p class="text-[13px] text-white/60 leading-relaxed">
                            Prime Medical College Gate<br>Badarganj Road, Rangpur
                        </p>
                        <!-- -calling: lab-line-call has no glyph in the icon
                             font, so this icon was silently empty. -->
                        <a :href="helplineDial" class="footer-helpline">
                            <i class="lab-line-call-calling text-base"></i>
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
        // The fashion department exists once its root category does; see
        // hasFashion in the desktop navbar.
        hasFashion: function () {
            return (this.$store.getters['frontendProductCategory/trees'] || []).some(category => category.slug === 'fashion');
        },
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
        // The same number the helpline dials, in wa.me's shape: full
        // international, no plus and no trunk zero (wa.me/8801709786330).
        whatsappLink: function () {
            return 'https://wa.me/' + this.helplineDial.replace('tel:+', '');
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

        // Shop by type: the published origin pages (/korean-skincare ...)
        // first, then the /product-type pages, each already sorted by product
        // count by the server (see CollectionSeoController::index).
        const empty = () => ({ data: { data: [] } });
        Promise.all([
            axios.get("frontend/collection/origin").catch(empty),
            axios.get("frontend/collection/type").catch(empty),
        ]).then(([origins, types]) => {
            const links = [...((origins.data && origins.data.data) || []), ...((types.data && types.data.data) || [])];
            if (links.length > 0) {
                this.shopByTypes = links.slice(0, 12);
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
