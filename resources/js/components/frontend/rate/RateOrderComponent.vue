<template>
    <LoadingComponent :props="loading" />
    <section v-if="state !== 'loading'" class="mb-10 sm:mb-20">
        <div class="container">
            <template v-if="state === 'ready'">
                <h2 class="text-2xl sm:text-3xl font-bold mb-6">
                    {{ $t('message.rate_order_greeting', { name: order.first_name, order: order.order_serial_no }) }}
                </h2>

                <h3 class="text-xl font-semibold capitalize mb-4">{{ $t('label.rate_your_products') }}</h3>
                <div class="flex flex-col gap-6 mb-8">
                    <RateProductComponent
                        v-for="p in order.products"
                        :key="p.product_id"
                        :product="{ id: p.product_id, name: p.name, image: p.image, slug: p.slug }"
                        :review="p.my_review"
                        :save="saveFor(p)"
                        @saved="(review) => (p.my_review = review)"
                    />
                </div>

                <router-link :to="{ name: 'frontend.home' }" class="field-button w-fit font-semibold tracking-wide">
                    {{ $t('button.done') }}
                </router-link>
            </template>

            <template v-else-if="state === 'expired'">
                <p class="text-base text-text mb-4">{{ $t('message.rate_link_expired') }}</p>
                <router-link :to="{ name: 'auth.login' }" class="field-button w-fit font-semibold tracking-wide">
                    {{ $t('menu.login') }}
                </router-link>
            </template>
        </div>
    </section>
</template>

<script>
import LoadingComponent from "../components/LoadingComponent.vue";
import RateProductComponent from "../components/RateProductComponent.vue";

// The public /rate/{order}/{token} page a review-reminder SMS links to. A
// guest-checkout customer cannot log in at all, so the signed token in the
// URL - not Auth::check(), which is always false on a web route anyway - is
// the only authority; see rateLinkShow/rateLinkSave in frontendProductReview.
export default {
    name: "RateOrderComponent",
    components: {
        LoadingComponent,
        RateProductComponent,
    },
    data() {
        return {
            loading: {
                isActive: false,
            },
            state: 'loading',
            order: {
                order_serial_no: '',
                first_name: '',
                products: [],
            },
        };
    },
    mounted() {
        this.load();
    },
    methods: {
        // Returns the promise so a test can await it; never throws - a bad,
        // expired or non-delivered link simply lands on the expired state.
        load() {
            this.loading.isActive = true;
            return this.$store.dispatch('frontendProductReview/rateLinkShow', {
                order: this.$route.params.order,
                token: this.$route.params.token,
            }).then((res) => {
                this.order = res.data.data;
                this.state = 'ready';
                this.loading.isActive = false;
            }).catch(() => {
                this.state = 'expired';
                this.loading.isActive = false;
            });
        },
        // One save function per product, bound to this page's order/token -
        // the server decides create vs update on its own.
        saveFor(p) {
            return (form) => this.$store.dispatch('frontendProductReview/rateLinkSave', {
                order: this.$route.params.order,
                token: this.$route.params.token,
                form,
            });
        },
    },
};
</script>
