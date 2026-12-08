<template>
    <!-- The picture beside every sign-in / sign-up form (2026-10-24, the
         owner asked for these pages animated in the shop's own theme).
         Higgsfield photographs in the logo palette, brought to life with
         compositor-only motion: a slow Ken Burns drift on the photo, a few
         rose petals falling, gold-white sparkles twinkling ("glow"), a light
         sheen sweeping across, and a glass chip
         with the shop's promise. Phones get it as a short band above the
         form. All motion stops for prefers-reduced-motion (app.css). -->
    <div class="auth-art" :class="'auth-art--' + variant" aria-hidden="true">
        <img class="auth-art-photo" :src="src" alt="" decoding="async" fetchpriority="high">
        <span class="auth-art-shade"></span>
        <span class="auth-art-sheen"></span>
        <span v-for="n in 7" :key="'p' + n" class="auth-petal" :class="'auth-petal--' + n">
            <svg viewBox="0 0 24 24">
                <path d="M12 22.5c-1.2-1.8-7.8-6.8-8.4-12.4C3.1 5.6 6.4 2.6 9.2 2.9c1.2.1 2 .8 2.8 1.6.9-.9 1.9-1.6 3.2-1.6 2.9 0 5.6 3.1 5.1 7.4-.7 5.4-7.1 10.4-8.3 12.2Z" />
                <path class="auth-petal-base" d="M12 22.5c-.9-1.4-3.4-3.6-4.6-6.4 1.5.9 3 1.3 4.6 1.3s3.1-.4 4.6-1.3c-1.2 2.8-3.7 5-4.6 6.4Z" />
                <path class="auth-petal-crease" d="M12 21V8.5" />
                <path class="auth-petal-glint" d="M7.6 5.4c-1.4 1.2-2 2.9-1.8 4.8" />
            </svg>
        </span>
        <span v-for="n in 5" :key="'s' + n" class="auth-spark" :class="'auth-spark--' + n">
            <svg viewBox="0 0 24 24"><path d="M12 1c.6 5.6 4.4 9.4 11 11-6.6 1.6-10.4 5.4-11 11-.6-5.6-4.4-9.4-11-11 6.6-1.6 10.4-5.4 11-11Z" /></svg>
        </span>
        <div class="auth-art-chip">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M12 3.2 19 6v5.2c0 4.4-2.9 8.2-7 9.6-4.1-1.4-7-5.2-7-9.6V6l7-2.8Z" />
                <path d="m8.8 12.2 2.2 2.2 4.3-4.4" />
            </svg>
            <span>১০০% অরিজিনাল · ক্যাশ অন ডেলিভারি</span>
        </div>
    </div>
</template>

<script>
import ENV from "../../../config/env";

export default {
    name: "AuthArtComponent",
    props: {
        // "signin": the flat-lay (sign in, forgot / reset password);
        // "signup": the welcome gift (sign up and its code step).
        variant: { type: String, default: "signin" },
    },
    computed: {
        src: function () {
            return ENV.API_URL + "/images/art/" + (this.variant === "signup" ? "auth-signup.webp" : "auth-signin.webp");
        },
    },
};
</script>
