<template>
    <!-- Under the product details: the about block, the fact table and the
         questions the server built for this product (App\Support\ProductSeoContent).
         The same words the page's FAQPage markup and crawler block carry:
         Google reads the rendered page and wants marked-up questions visible. -->
    <section v-if="hasContent" class="cseo mt-8" aria-labelledby="pseo-heading">
        <div v-if="aboutList.length" class="cseo-about">
            <h2 id="pseo-heading" class="cseo-h2">About {{ name }}</h2>
            <p v-for="(paragraph, index) in aboutList" :key="index" class="cseo-p">{{ paragraph }}</p>
        </div>

        <dl v-if="factList.length" class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 mb-6">
            <div v-for="fact in factList" :key="fact.key + fact.value" class="flex gap-3 py-2 border-b border-gray-100">
                <dt class="text-text min-w-[110px]">{{ fact.key }}</dt>
                <dd class="font-medium">
                    <router-link v-if="internalPath(fact.url)" :to="internalPath(fact.url)" class="text-primary hover:underline">{{ fact.value }}</router-link>
                    <a v-else-if="fact.url" :href="fact.url" class="text-primary hover:underline">{{ fact.value }}</a>
                    <template v-else>{{ fact.value }}</template>
                </dd>
            </div>
        </dl>

        <div v-if="faqList.length" class="cseo-faq">
            <h2 :id="aboutList.length ? null : 'pseo-heading'" class="cseo-h2">Frequently asked questions</h2>
            <details v-for="(faq, index) in faqList" :key="faq.question" class="cseo-q" :open="index === 0">
                <summary>{{ faq.question }}</summary>
                <p>{{ faq.answer }}</p>
            </details>
        </div>
    </section>
</template>

<script>
export default {
    name: "ProductSeoBlocks",
    props: {
        name: { type: String, default: "" },
        about: { type: Array, default: () => [] },
        faqs: { type: Array, default: () => [] },
        facts: { type: Array, default: () => [] },
    },
    computed: {
        aboutList() {
            return (this.about || []).filter((paragraph) => typeof paragraph === "string" && paragraph.trim() !== "");
        },
        faqList() {
            return (this.faqs || []).filter((faq) => faq && faq.question && faq.answer);
        },
        factList() {
            return (this.facts || []).filter((fact) => fact && fact.key && fact.value);
        },
        hasContent() {
            return this.aboutList.length > 0 || this.faqList.length > 0 || this.factList.length > 0;
        },
    },
    methods: {
        // A site URL becomes an in-app route; anything else stays a plain link.
        internalPath(url) {
            if (!url || typeof url !== "string") {
                return null;
            }
            if (url.startsWith("/")) {
                return url;
            }
            const origin = typeof window !== "undefined" && window.location ? window.location.origin : null;
            const match = url.match(/^https?:\/\/[^/]+(\/.*)?$/);
            if (!match) {
                return null;
            }
            if (origin && url.startsWith(origin)) {
                return match[1] || "/";
            }
            // Server-side and in tests there is no window: the shop's own host
            // is the one the links were built for.
            return !origin && /^https?:\/\/(www\.)?suglow\.com\//.test(url) ? match[1] : null;
        },
    },
};
</script>

<style scoped>
/* The same look as CollectionSeoComponent's block under a listing; its
   styles are scoped there, so the shared rules live here too. */
.cseo {
    display: grid;
    gap: 28px;
    padding-top: 28px;
    border-top: 1px solid rgb(var(--cream-deep));
}

.cseo-h2 {
    margin: 0 0 10px;
    font-size: 19px;
    font-weight: 700;
    line-height: 1.3;
    color: rgb(var(--heading));
}

.cseo-p {
    max-width: 820px;
    margin: 0 0 10px;
    font-size: 14.5px;
    line-height: 1.7;
    color: rgb(var(--text));
}

.cseo-faq {
    max-width: 860px;
}

.cseo-q {
    border-bottom: 1px solid rgb(var(--cream-deep));
}

.cseo-q summary {
    position: relative;
    padding: 14px 32px 14px 0;
    font-size: 15px;
    font-weight: 600;
    line-height: 1.45;
    color: rgb(var(--heading));
    list-style: none;
    cursor: pointer;
}

.cseo-q summary::-webkit-details-marker {
    display: none;
}

/* A plus that turns into a minus. */
.cseo-q summary::before,
.cseo-q summary::after {
    content: "";
    position: absolute;
    top: 50%;
    right: 6px;
    width: 12px;
    height: 2px;
    border-radius: 2px;
    background: rgb(var(--primary));
    transition: transform 0.25s ease;
}

.cseo-q summary::after {
    transform: rotate(90deg);
}

.cseo-q[open] summary::after {
    transform: rotate(0deg);
}

.cseo-q p {
    max-width: 820px;
    margin: 0 0 14px;
    font-size: 14.5px;
    line-height: 1.7;
    color: rgb(var(--text));
}
</style>
