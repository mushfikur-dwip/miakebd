<template>
    <figure v-if="video.embed_url" class="blog-video" :id="anchor || undefined">
        <h2 v-if="video.title" class="mb-3 text-xl font-semibold text-heading">{{ video.title }}</h2>
        <div class="blog-video-frame" :class="{ 'blog-video-frame--youtube': providerName === 'YouTube' }" :style="frameStyle">
            <iframe :src="video.embed_url" :title="video.title || `${providerName} video`"
                width="720" height="405" loading="lazy" allowfullscreen
                allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share; fullscreen"
                referrerpolicy="strict-origin-when-cross-origin"></iframe>
        </div>
        <figcaption class="mt-3 text-sm text-paragraph">
            <p v-if="video.description" class="mb-2 whitespace-pre-line">{{ video.description }}</p>
            <a :href="video.url" target="_blank" rel="noopener noreferrer" class="text-primary underline">
                {{ $t('blog_video.watch_on', { provider: providerName }) }}
            </a>
            <span v-if="video.upload_date" class="ms-3">
                {{ $t('blog_video.uploaded') }} <time :datetime="video.upload_date">{{ video.upload_date }}</time>
            </span>
        </figcaption>
        <details v-if="video.transcript" class="mt-4 rounded-xl border border-gray-200 p-4">
            <summary class="cursor-pointer font-semibold text-heading">{{ $t('blog_video.transcript') }}</summary>
            <p class="mt-3 whitespace-pre-wrap text-paragraph leading-relaxed break-words">{{ video.transcript }}</p>
        </details>
    </figure>
</template>

<script>
import { videoFrameStyle } from '../../../services/blogVideo.js';
export default {
    name: 'BlogVideoEmbed',
    props: { video: { type: Object, required: true }, anchor: { type: String, default: '' } },
    computed: {
        frameStyle() { return videoFrameStyle(this.video.aspect_ratio); },
        providerName() { return { youtube: 'YouTube', facebook: 'Facebook', tiktok: 'TikTok' }[this.video.provider] || this.video.provider; },
    },
};
</script>

<style scoped>
.blog-video { min-width: 0; overflow-wrap: anywhere; }
.blog-video-frame { position: relative; width: 100%; margin-inline: auto; background: #111; border-radius: 12px; overflow: hidden; }
.blog-video-frame iframe { position: absolute; inset: 0; width: 100%; height: 100%; border: 0; }
/* YouTube requires a 200px player viewport. On narrow phones a landscape
   player can letterbox inside this height; the video itself is never cropped. */
.blog-video-frame--youtube { min-height: 200px; }
</style>
