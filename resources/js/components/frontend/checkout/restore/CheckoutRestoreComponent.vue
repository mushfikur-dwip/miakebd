<template>
    <LoadingComponent :props="loading" />
    <section class="mb-10 sm:mb-20">
        <div class="container">
            <p class="py-16 text-center text-base text-text" role="status">
                {{ $t('message.basket_restoring') }}
            </p>
        </div>
    </section>
</template>

<script>
import axios from "axios";
import LoadingComponent from "../../components/LoadingComponent.vue";
import alertService from "../../../../services/alertService";
import { restoreLines, linesToAdd, outcome } from "../../../../services/checkoutRestore";

// The page behind the link in the "your order is waiting" text: /c/<code>.
// It shows nothing of its own - it puts the shopper's products back in the
// basket, at the shop's prices of today, and opens checkout. See
// services/checkoutRestore.js and App\Services\CheckoutLeadBasket.
export default {
    name: "CheckoutRestoreComponent",
    components: {
        LoadingComponent,
    },
    data() {
        return {
            loading: {
                isActive: true,
            },
        };
    },
    mounted() {
        this.restore();
    },
    methods: {
        // Never throws: whatever happens, the shopper ends on a real page.
        restore: async function () {
            const code = String(this.$route.params.code || '');
            let data = null;
            let expired = false;
            let failed = false;

            try {
                const res = await axios.get(`frontend/checkout-lead/basket/${encodeURIComponent(code)}`);
                data = res && res.data && res.data.data ? res.data.data : null;
                expired = data === null;
            } catch (err) {
                // Only the shop's own "expired" answer is an expired link. No
                // signal, a busy server or the request limit may pass by the
                // next tap, and must not tell the shopper the link is dead.
                if (err && err.response && err.response.status === 404) {
                    expired = true;
                } else {
                    failed = true;
                }
            }

            let skipped = data ? Number(data.skipped) || 0 : 0;

            // One at a time: the cart merges and recounts on every add. A line
            // the cart itself refuses (sold out since) is one more left out.
            for (const line of linesToAdd(this.$store.getters['frontendCart/lists'], restoreLines(data))) {
                try {
                    await this.$store.dispatch('frontendCart/lists', line);
                } catch (_) {
                    skipped++;
                }
            }

            const next = outcome({
                cartCount: (this.$store.getters['frontendCart/lists'] || []).length,
                skipped,
                expired,
                failed,
            });

            this.loading.isActive = false;

            try {
                // replace, not push: Back must not land on this page and run
                // the link a second time.
                await this.$router.replace({ name: next.route });
            } catch (_) {
                // A guard sent the shopper elsewhere; nothing more to do here.
            }

            if (next.message) {
                alertService[next.tone](this.$t(next.message));
            }
        },
    },
};
</script>
