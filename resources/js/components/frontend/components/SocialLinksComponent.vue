<template>
    <nav v-if="links.length > 0" :aria-label="label" :class="navClass">
        <a v-for="link in links" :key="link.key" :href="link.url" target="_blank" rel="noopener noreferrer"
            :aria-label="link.name" :title="link.name" :class="linkClass">
            <svg v-if="link.svg" :style="{ width: size, height: size }" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                <path :d="link.svg" />
            </svg>
            <i v-else :class="link.icon" :style="{ fontSize: size, lineHeight: 1 }" aria-hidden="true"></i>
        </a>
    </nav>
</template>

<script>
// The shop's profiles from Admin -> Settings -> Social Media. Only links that
// are saved show; nothing at all when none are. Callers style the row and the
// round buttons. The icon font has no TikTok, so its note is drawn as an SVG
// (path from Simple Icons, CC0).
const TIKTOK = "M12.525.02c1.31-.02 2.61-.01 3.91-.02.08 1.53.63 3.09 1.75 4.17 1.12 1.11 2.7 1.62 4.24 1.79v4.03c-1.44-.05-2.89-.35-4.2-.97-.57-.26-1.1-.59-1.62-.93-.01 2.92.01 5.84-.02 8.75-.08 1.4-.54 2.79-1.35 3.94-1.31 1.92-3.58 3.17-5.91 3.21-1.43.08-2.86-.31-4.08-1.03-2.02-1.19-3.44-3.37-3.65-5.71-.02-.5-.03-1-.01-1.49.18-1.9 1.12-3.72 2.58-4.96 1.66-1.44 3.98-2.13 6.15-1.72.02 1.48-.04 2.96-.04 4.44-.99-.32-2.15-.23-3.02.37-.63.41-1.11 1.04-1.36 1.75-.21.51-.15 1.07-.14 1.61.24 1.64 1.82 3.02 3.5 2.87 1.12-.01 2.19-.66 2.77-1.61.19-.33.4-.67.41-1.06.1-1.79.06-3.57.07-5.36.01-4.03-.01-8.05.02-12.07z";

// The order they appear in, everywhere.
export const NETWORKS = [
    { key: "social_media_facebook", name: "Facebook", icon: "lab-fill-facebook" },
    { key: "social_media_instagram", name: "Instagram", icon: "lab-fill-instagram" },
    { key: "social_media_youtube", name: "YouTube", icon: "lab-fill-youtube" },
    { key: "social_media_tiktok", name: "TikTok", svg: TIKTOK },
    { key: "social_media_twitter", name: "X", icon: "lab-fill-x" },
];

export default {
    name: "SocialLinksComponent",
    props: {
        setting: { type: Object, default: () => ({}) },
        label: { type: String, default: "Social media" },
        navClass: { type: String, default: "" },
        linkClass: { type: String, default: "" },
        size: { type: String, default: "15px" },
    },
    computed: {
        // Absolute http(s) links only: a half-typed handle would be a dead link.
        links: function () {
            const setting = this.setting || {};
            return NETWORKS
                .map(network => ({ ...network, url: String(setting[network.key] || "").trim() }))
                .filter(network => /^https?:\/\/\S+$/i.test(network.url));
        },
    },
};
</script>
