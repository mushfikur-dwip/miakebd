<template>
    <!-- "I have read and agree to the About us, Legal." - asked when an
         account is created (sign-up, and a guest turning their checkout into
         an account), not on every order: buying needs no agreement beyond the
         order itself.

         Not a <label>: the policy links live inside the text, and a label
         would swallow their clicks. -->
    <div class="co-terms">
        <button type="button" class="co-cbx" :class="modelValue ? 'checked' : ''"
                role="checkbox" :aria-checked="modelValue"
                :aria-label="$t('message.agree_to_store_policies')"
                @click.prevent="$emit('update:modelValue', !modelValue)">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5"
                 stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M20 6 9 17l-5-5" />
            </svg>
        </button>
        <div v-if="legalPages.length > 0">
            {{ $t('message.agree_to_policies') }}
            <template v-for="(page, index) in legalPages" :key="page.id"><router-link
                    :to="{ name: 'frontend.page', params: { slug: page.slug } }" target="_blank">{{ page.title }}</router-link><template
                    v-if="index < legalPages.length - 1">, </template></template>.
        </div>
        <div v-else>{{ $t('message.agree_to_store_policies') }}</div>
    </div>
</template>

<script>
import menuSectionEnum from "../../../enums/modules/menuSectionEnum";

export default {
    name: "PolicyAgreeComponent",
    props: {
        modelValue: {
            type: Boolean,
            default: false
        }
    },
    emits: ['update:modelValue'],
    computed: {
        // Already fetched by the footer on every page, so this reads the store
        // rather than firing a second request for the same list.
        legalPages: function () {
            const pages = this.$store.getters['frontendPage/lists'] || [];

            return pages.filter(page => page.menu_section_id === menuSectionEnum.LEGAL);
        }
    }
}
</script>
