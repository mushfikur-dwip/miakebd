<template>
    <!-- Cards after the first row fade up as they scroll into view. The first
         row is left alone: it is what the shopper sees on arrival, and hiding
         it for an animation would only delay the page's largest paint. -->
    <article v-for="(product, index) in products" :key="product.id"
        v-reveal="index >= 4 ? (index % 4) * 70 : false"
        class="storefront-product-card p-2 miron contain-layout rounded-2xl bg-white shadow-card transition-[transform,box-shadow] duration-300 sm:hover:shadow-hover sm:hover:-translate-y-1 group">
        <div class="relative overflow-hidden rounded-xl isolate card-shine">
            <!-- Flash sale above the discount, bottom-left. At the top it sat
                 beside the heart, and in Bangla ("ফ্ল্যাশ বিক্রয়", about
                 84 px as a badge) it ran under it on a 2-up phone card. -->
            <div v-if="(product.is_offer && product.flash_sale) || discountPercent(product) > 0"
                class="absolute bottom-3 left-3 z-10 flex flex-col items-start gap-1 max-w-[calc(100%-1.5rem)]"><span
                v-if="product.is_offer && product.flash_sale"
                class="capitalize text-xs font-semibold rounded-xl py-1 px-2 shadow-badge bg-secondary text-white whitespace-nowrap">{{ $t('label.flash_sale') }}</span><span
                v-if="discountPercent(product) > 0"
                class="text-xs font-bold rounded-full py-1 px-2 shadow-badge bg-primary text-white">
                -{{ discountPercent(product) }}%
            </span></div>

            <span v-if="isStockOut(product)"
                class="text-[11px] font-bold uppercase tracking-wide rounded-full py-0.5 px-2 absolute bottom-3 right-3 z-10 bg-white/90 text-heading">
                {{ $t('label.stock_out') }}
            </span>

            <button type="button" @click.prevent="wishlist(product, product.wishlist = !product.wishlist)"
                :class="[product.wishlist ? 'lab-fill-heart text-primary' : 'lab-line-heart', popped === product.id ? 'heart-pop' : '']"
                :aria-label="$t('button.favorite')" :aria-pressed="!!product.wishlist"
                class="w-10 h-10 leading-10 rounded-full text-center text-base shadow-badge absolute top-2 right-2 z-10 bg-white transition-all duration-300 hover:scale-110 active:scale-95">
            </button>

            <router-link class="overflow-hidden rounded-xl w-full"
                :to="{ name: 'frontend.product.details', params: { slug: product.slug } }">
                <ProductImage
                    :src="product.cover"
                    :alt="product.name"
                    :width="372"
                    :height="405"
                    :eager="index < 2"
                    img-class="w-full h-full object-cover rounded-xl transition-transform duration-500 group-hover:scale-105"
                />
            </router-link>
        </div>

        <router-link class="storefront-product-info block" :to="{ name: 'frontend.product.details', params: { slug: product.slug } }">
            <div class="px-1 sm:px-0 pt-4 pb-2">
                <h3 :title="product.name" class="capitalize text-base font-semibold leading-snug text-heading line-clamp-2 min-h-[2.75rem] transition-colors duration-300 hover:text-primary">
                    {{ product.name }}
                </h3>

                <div class="storefront-product-rating flex flex-wrap items-center gap-2 mb-2" v-if="product.rating_star_count > 0">
                    <div class="flex items-center gap-1">
                        <starRating border-color="#C69E5F" :rounded-corners="true" :padding="2.5" :border-width="2.5"
                            :star-size="9" class="mt-[2px]" inactive-color="#FFFFFF" active-color="#C69E5F"
                            :round-start-rating="false" :show-rating="false" :read-only="true" :max-rating="5"
                            :rating="ratingAverage(product)" />
                    </div>
                    <div v-if="product.rating_star_count > 0" class="flex items-center gap-1 mt-[5px]">
                        <span class="text-xs font-medium whitespace-nowrap text-text">{{ ratingAverage(product).toFixed(1) }}</span>
                        <span class="text-xs font-medium whitespace-nowrap text-text hover:text-primary">({{
                            product.rating_star_count }} {{ product.rating_star_count > 1 ? $t('label.reviews') :
                                $t('label.review') }})</span>
                    </div>
                </div>

                <div class="flex flex-wrap-reverse items-baseline gap-x-3 gap-y-1" v-if="product.is_offer">
                    <h3 class="text-xl sm:text-[22px] font-bold text-primary">
                        <span>{{ product.discounted_price }}</span>
                    </h3>
                    <h4 class="text-sm font-medium text-text">
                        <del>{{ product.currency_price }}</del>
                    </h4>
                </div>
                <h4 class="text-xl sm:text-[22px] font-bold text-primary" v-else>
                    <span>{{ product.currency_price }}</span>
                </h4>
            </div>
        </router-link>

        <!-- Add to Cart and Buy Now, both with their words, one above the
             other: side by side they cannot fit a 2-up phone card in Bangla
             ("কার্টে যোগ করুন" alone is 103 px; the card has about 120-140).
             Colours as on Shajgoj and Daraz, in the logo's family: Add to
             Cart filled in blush with dark rose words, Buy Now filled rose.
             Edge to edge on phones, where every pixel counts. -->
        <div class="storefront-product-actions pb-2">
            <!-- Out of stock: said on the card, not discovered at the last step
                 of checkout when the order is refused. -->
            <button v-if="isStockOut(product)" type="button" disabled
                class="w-full h-10 rounded-full bg-cream-deep text-muted font-bold text-[13px] sm:text-sm cursor-not-allowed flex items-center justify-center gap-2">
                <span>{{ $t('label.stock_out') }}</span>
            </button>

            <!-- A size or shade has to be picked first: both open the product
                 page, where the picker sits next to its own two buttons. -->
            <div v-else-if="product.has_variations" class="grid gap-1.5">
                <router-link :to="{ name: 'frontend.product.details', params: { slug: product.slug } }"
                    class="cart-btn w-full h-10 px-1.5 rounded-full bg-primary-light text-primary-dark font-bold text-[13px] sm:text-sm leading-tight transition-all duration-300 hover:bg-primary hover:text-white active:scale-[0.98] flex items-center justify-center gap-1.5">
                    <i class="lab-line-bag text-base max-sm:!hidden"></i>
                    <span class="text-center">{{ $t('button.add_to_cart') }}</span>
                </router-link>
                <router-link :to="{ name: 'frontend.product.details', params: { slug: product.slug } }"
                    class="buy-btn w-full h-10 px-1.5 rounded-full bg-primary text-white font-bold text-[13px] sm:text-sm leading-tight transition-all duration-300 hover:bg-primary-dark hover:shadow-btn-primary active:scale-[0.98] flex items-center justify-center gap-1.5">
                    <span class="text-center">{{ $t('button.buy_now') }}</span>
                    <!-- Inline: the icon font has no right arrow. -->
                    <svg class="w-4 h-4 shrink-0 max-sm:hidden" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                         stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M5 12h14M13 6l6 6-6 6" />
                    </svg>
                </router-link>
            </div>

            <!-- Direct buy, the way Daraz and Shajgoj sell: Buy Now goes
                 straight to checkout with this product; Add to Cart stays on
                 the listing for shoppers collecting several items. -->
            <div v-else class="grid gap-1.5">
                <button @click.prevent="addToCart(product)" type="button" :disabled="buying === product.id"
                    :aria-label="added === product.id ? $t('label.added') : $t('button.add_to_cart')"
                    :title="$t('button.add_to_cart')"
                    :class="added === product.id ? 'bg-success text-white' : 'bg-primary-light text-primary-dark hover:bg-primary hover:text-white'"
                    class="cart-btn w-full h-10 px-1.5 rounded-full font-bold text-[13px] sm:text-sm leading-tight transition-all duration-300 active:scale-[0.98] flex items-center justify-center gap-1.5 disabled:opacity-50">
                    <template v-if="added === product.id">
                        <svg class="cart-btn-tick w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                             stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M20 6 9 17l-5-5" />
                        </svg>
                        <span class="text-center">{{ $t('label.added') }}</span>
                    </template>
                    <template v-else>
                        <i class="lab-line-bag text-base max-sm:!hidden"></i>
                        <span class="text-center">{{ $t('button.add_to_cart') }}</span>
                    </template>
                </button>

                <button @click.prevent="buyNow(product)" type="button" :disabled="buying === product.id"
                    :aria-busy="buying === product.id"
                    class="buy-btn w-full h-10 px-1.5 rounded-full bg-primary text-white font-bold text-[13px] sm:text-sm leading-tight transition-all duration-300 hover:bg-primary-dark hover:shadow-btn-primary active:scale-[0.98] flex items-center justify-center gap-1.5 disabled:opacity-60">
                    <span class="text-center">{{ $t('button.buy_now') }}</span>
                </button>
            </div>
        </div>
    </article>
</template>

<script>

import { defineAsyncComponent } from "vue";
import router from "../../../router";
import alertService from "../../../services/alertService";
import pixelService from "../../../services/pixelService";
import ProductImage from "./ProductImage";
export default {
    name: "ProductListComponent",
    components: {
        // vue-star-rating is a 56 kB webpack build (~11 kB gzip) that was in
        // the bundle every visitor waits for before the first paint, for a row
        // only reviewed products show. It loads when the first such card does.
        starRating: defineAsyncComponent(() => import("vue-star-rating")),
        ProductImage
    },
    props: {
        products: { type: Array, default: () => [] },
    },
    data() {
        return {
            rating: [],
            // The card currently showing "Added", and the heart mid-pop.
            added: null,
            popped: null,
            // The card whose Buy Now is on its way to checkout. One at a
            // time: a second tap anywhere while it is set does nothing.
            buying: null,
        }
    },
    methods: {
        ratingAverage(product) {
            const count = Number(product.rating_star_count);
            const average = count > 0 ? Number(product.rating_star) / count : 0;
            return Number.isFinite(average) ? Math.min(5, Math.max(0, average)) : 0;
        },
        discountPercent: function (product) {
            const price = parseFloat(product.flat_price);
            const discounted = parseFloat(product.flat_discounted_price);
            if (!product.is_offer || !price || !discounted || discounted >= price) {
                return 0;
            }
            return Math.round(((price - discounted) / price) * 100);
        },
        // null means the listing did not say; only a real figure of 0 or
        // less is out of stock.
        isStockOut: function (product) {
            return product.stock !== null && product.stock !== undefined && Number(product.stock) <= 0;
        },
        wishlist: function (product, toggle) {
            if (toggle) {
                this.popped = product.id;
                setTimeout(() => {
                    if (this.popped === product.id) {
                        this.popped = null;
                    }
                }, 450);
            }

            this.$store.dispatch("frontendWishlist/toggle", {
                product_id: product.id,
                toggle: toggle
            }).then((res) => {
                if (toggle) {
                    pixelService.addToWishlist(product);
                }
            }).catch((err) => {
                // No response at all on a dropped connection.
                if (err && err.response && err.response.status === 401) {
                    product.wishlist = false;
                    router.push({ name: "auth.login" });
                } else {
                    product.wishlist = !toggle;
                }
            });
        },
        // The cart line a card adds: one unit at the card's price.
        cartLine: function (product) {
            // Determine the correct price based on whether it's an offer
            const finalPrice = product.is_offer ? (product.flat_discounted_price || 0) : (product.flat_price || 0);
            const oldPrice = product.flat_price || 0;

            return {
                name: product.name,
                product_id: product.id,
                image: product.cover,
                variation_names: '',
                variation_id: 0,
                sku: product.sku || '',
                // A listing that did not load stock sends null; the server
                // still checks stock when the order is placed.
                stock: product.stock === null || product.stock === undefined ? 100 : Number(product.stock),
                taxes: product.taxes || [],
                shipping: product.shipping || {},
                quantity: 1,
                discount: product.discount || 0,
                price: finalPrice,
                old_price: oldPrice,
                total_price: finalPrice,
                maximum_purchase_quantity: product.maximum_purchase_quantity || 999,
                // Only campaign resources emit price_source; every other
                // listing that renders this card falls through to "catalogue".
                // It is what keeps a campaign-priced line and a normally
                // priced line for the same product apart in the cart.
                price_source: product.price_source || 'catalogue',
                campaign_id: product.campaign_id || null
            };
        },
        cartErrorMessage: function (err) {
            if (err && err.message === 'maximum_quantity') {
                return this.$t('message.maximum_quantity');
            }
            if (err && err.message === 'stockOut') {
                return this.$t('message.stock_out');
            }
            return this.$t('message.something_went_wrong');
        },
        addToCart: function (product) {
            if (this.buying !== null) {
                return Promise.resolve(false);
            }

            return this.$store.dispatch("frontendCart/lists", this.cartLine(product)).then((res) => {
                pixelService.addToCart(product, 1);
                alertService.success(this.$t('message.add_to_cart'));

                this.added = product.id;
                setTimeout(() => {
                    if (this.added === product.id) {
                        this.added = null;
                    }
                }, 1600);
                return true;
            }).catch((err) => {
                alertService.error(this.cartErrorMessage(err));
                return false;
            });
        },
        // Buy Now: the product goes in the cart (one unit, unless this exact
        // line is already there, so a shopper who tapped the bag first does
        // not end up with two) and checkout opens. Stock and purchase limits
        // are the cart's own; a refused addition stays on the listing.
        buyNow: async function (product) {
            if (this.buying !== null) {
                return false;
            }

            this.buying = product.id;
            try {
                const line = this.cartLine(product);
                const lists = this.$store.getters["frontendCart/lists"] || [];
                const inCart = lists.some((item) =>
                    item.product_id === line.product_id
                    && Number(item.variation_id || 0) === 0
                    && (item.price_source || 'catalogue') === line.price_source
                );

                if (!inCart) {
                    await this.$store.dispatch("frontendCart/lists", line);
                    // A blocked tracker must never stop the purchase.
                    try {
                        pixelService.addToCart(product, 1);
                    } catch (_) {}
                }

                await router.push({ name: "frontend.checkout.checkout" });
                return true;
            } catch (err) {
                alertService.error(this.cartErrorMessage(err));
                return false;
            } finally {
                this.buying = null;
            }
        }
    }
}
</script>

<style scoped>
/* The heart swells and settles when a product is saved. */
.heart-pop {
    animation: heart-pop 0.45s cubic-bezier(0.2, 1.6, 0.4, 1);
}

@keyframes heart-pop {
    0% { transform: scale(1); }
    40% { transform: scale(1.35); }
    100% { transform: scale(1); }
}

/* The tick draws itself on the "Added" state. */
.cart-btn-tick path {
    stroke-dasharray: 24;
    stroke-dashoffset: 24;
    animation: cart-tick 0.35s ease-out forwards;
}

@keyframes cart-tick {
    to { stroke-dashoffset: 0; }
}
</style>
