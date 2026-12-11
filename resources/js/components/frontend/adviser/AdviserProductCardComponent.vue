<template>
    <!-- One product in the mascot's panel: a compact row built from the same
         data as a shop card (SimpleProductResource), added to the cart with
         the shop card's own line. -->
    <div class="adviser-card flex gap-3 p-2 rounded-xl border border-line bg-white">
        <router-link :to="link" class="shrink-0" :aria-label="product.name" @click="$emit('opened', product)">
            <img :src="product.cover" alt="" width="64" height="64" loading="lazy" decoding="async"
                class="block w-16 h-16 rounded-lg object-cover bg-cream" />
        </router-link>

        <div class="min-w-0 flex-1">
            <router-link :to="link" class="block text-sm font-medium leading-snug line-clamp-2 text-heading" @click="$emit('opened', product)">
                {{ product.name }}
            </router-link>

            <p class="mt-0.5 flex flex-wrap items-baseline gap-x-2">
                <span class="text-sm font-bold text-heading">{{ product.is_offer ? product.discounted_price : product.currency_price }}</span>
                <del v-if="product.is_offer" class="text-xs text-text">{{ product.currency_price }}</del>
                <span v-if="soldOut" class="text-xs font-semibold text-primary-dark">{{ $t("adviser.out_of_stock") }}</span>
                <span v-else-if="counted" class="text-xs text-text">{{ $t("adviser.in_stock") }}</span>
            </p>

            <!-- A product with sizes or shades cannot be added from a card:
                 nothing is chosen yet. Its page is where that happens. -->
            <router-link v-if="product.has_variations" :to="link"
                class="mt-1.5 flex items-center justify-center h-9 px-3 rounded-full text-xs font-semibold bg-primary-light text-primary-dark"
                @click="$emit('opened', product)">
                {{ $t("adviser.choose_options") }}
            </router-link>
            <div v-else class="mt-1.5 grid grid-cols-2 gap-2">
                <button type="button" :disabled="soldOut || busy"
                    class="h-9 px-2 rounded-full text-xs font-semibold bg-primary-light text-primary-dark disabled:opacity-50"
                    @click="add">
                    {{ added ? $t("adviser.added") : $t("button.add_to_cart") }}
                </button>
                <button type="button" :disabled="soldOut || busy"
                    class="h-9 px-2 rounded-full text-xs font-semibold bg-primary text-white disabled:opacity-50"
                    @click="buy">
                    {{ $t("button.buy_now") }}
                </button>
            </div>
        </div>
    </div>
</template>

<script>
import alertService from "../../../services/alertService";
import pixelService from "../../../services/pixelService";
import { cardCartLine, cartErrorKey, lineInCart } from "../../../services/cardCartLine.js";

export default {
    name: "AdviserProductCardComponent",
    props: {
        product: { type: Object, required: true },
    },
    emits: ["added", "bought", "opened"],
    data() {
        return {
            busy: false,
            added: false,
        };
    },
    computed: {
        link: function () {
            return { name: "frontend.product.details", params: { slug: this.product.slug } };
        },
        // Stock null is a product the shop does not count: it says nothing.
        counted: function () {
            return this.product.stock !== null && this.product.stock !== undefined;
        },
        soldOut: function () {
            return this.counted && Number(this.product.stock) <= 0;
        },
    },
    methods: {
        // The cart's own rules decide (stock, the purchase limit); the
        // trackers hear of it only once the cart has taken the line.
        // Success is said by the button ("Added") and by her, not by the
        // shop's toast: on a phone that opens at the bottom of the screen,
        // on top of her text box, and swallows the next tap. A refusal
        // still gets the toast - it has to be read.
        add: function () {
            if (this.product.has_variations || this.busy) {
                return Promise.resolve(false);
            }

            this.busy = true;

            return this.$store.dispatch("frontendCart/lists", cardCartLine(this.product)).then(() => {
                this.tell();
                this.added = true;
                setTimeout(() => {
                    this.added = false;
                }, 1600);
                this.$emit("added", this.product);
                return true;
            }).catch((err) => {
                alertService.error(this.$t(cartErrorKey(err)));
                return false;
            }).finally(() => {
                this.busy = false;
            });
        },
        // As on a shop card: one unit goes in unless this very line is in
        // the cart already, then checkout opens.
        buy: async function () {
            if (this.product.has_variations || this.busy) {
                return false;
            }

            this.busy = true;
            try {
                const line = cardCartLine(this.product);
                if (!lineInCart(this.$store.getters["frontendCart/lists"], line)) {
                    await this.$store.dispatch("frontendCart/lists", line);
                    this.tell();
                }

                this.$emit("bought", this.product);
                await this.$router.push({ name: "frontend.checkout.checkout" });
                return true;
            } catch (err) {
                alertService.error(this.$t(cartErrorKey(err)));
                return false;
            } finally {
                this.busy = false;
            }
        },
        // A blocked tracker must never stop a purchase.
        tell: function () {
            try {
                pixelService.addToCart(this.product, 1);
            } catch (_) {
                // Nothing to do.
            }
        },
    },
};
</script>
