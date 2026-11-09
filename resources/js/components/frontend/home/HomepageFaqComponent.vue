<template>
    <section v-if="questions.length" class="py-8 sm:py-12 border-t border-slate-100" aria-labelledby="homepage-faq-heading">
        <div class="container">
            <div class="max-w-3xl mx-auto">
                <h2 id="homepage-faq-heading" class="text-2xl sm:text-3xl font-semibold text-heading mb-6">Frequently asked questions</h2>
                <details v-for="(faq, index) in questions" :key="faq.question" class="border-b border-gray-100" :open="index === 0">
                    <summary class="cursor-pointer py-4 font-medium text-heading focus-visible:outline-primary focus-visible:outline-offset-4">{{ faq.question }}</summary>
                    <p class="pb-4 text-sm sm:text-base leading-7 text-paragraph">{{ faq.answer }}</p>
                </details>
            </div>
        </div>
    </section>
</template>

<script>
export default {
    name: "HomepageFaqComponent",
    props: {
        faqs: {
            type: Array,
            default: () => [],
        },
    },
    computed: {
        questions() {
            return Array.isArray(this.faqs) ? this.faqs : [];
        },
    },
};
</script>
