<template>
    <LoadingComponent :props="loading" />
    <section v-reveal v-if="benefits.length > 0" class="cv-auto py-8 sm:py-12 border-t border-slate-100">
        <div class="container">
            <div class="storefront-benefits grid grid-cols-2 md:grid-cols-4 gap-4 sm:gap-6">
                <div v-for="benefit in benefits" :key="benefit.id" class="storefront-benefit">
                    <img :src="benefit.thumb" alt="" loading="lazy" decoding="async" class="w-8 h-8 object-contain mb-4">
                    <h4 class="text-base font-semibold capitalize mb-2 text-heading">{{ benefit.title }}</h4>
                    <p class="text-sm leading-relaxed text-paragraph">{{ benefit.description }}</p>
                </div>
            </div>
        </div>
    </section>
</template>

<script>
import statusEnum from "../../../enums/modules/statusEnum";
import LoadingComponent from "../components/LoadingComponent";

export default {
    name: "BenefitComponent",
    components: {
        LoadingComponent
    },
    // Said once, when the benefits are in or the shop did not answer: the
    // home page keeps this block and the questions under it back until then
    // (HomeComponent, held()).
    emits: ['settled'],
    data() {
        return {
            loading: {
                isActive: false,
            }
        }
    },
    computed: {
        benefits: function () {
            return this.$store.getters["frontendBenefit/lists"];
        },
    },
    mounted() {
        this.loading.isActive = true;
        this.$store.dispatch("frontendBenefit/lists", {
            paginate: 0,
            order_column: "id",
            order_type: "asc",
            status: statusEnum.ACTIVE,
        }).then(res => {
            this.loading.isActive = false;
        }).catch((err) => {
            this.loading.isActive = false;
        }).finally(() => {
            this.$emit('settled');
        });
    }
}
</script>

