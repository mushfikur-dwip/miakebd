<template>
    <div class="db-card">
        <div class="db-card-header border-none">
            <h3 class="db-card-title">{{ $t('blog_video.heading') }}</h3>
        </div>
        <div class="p-4">
            <p class="mb-4 text-sm text-slate-500">{{ $t('blog_video.hint') }}</p>
            <small v-if="errors.videos" class="db-field-alert">{{ errors.videos[0] }}</small>
            <div v-for="(video, index) in modelValue" :key="index" class="mb-5 rounded-xl border border-slate-200 p-4 min-w-0">
                <div class="mb-4 flex items-center justify-between gap-3">
                    <h4 class="font-semibold">{{ $t('blog_video.video') }} {{ index + 1 }}</h4>
                    <button type="button" class="text-sm text-red-600 underline" @click="remove(index)">{{ $t('blog_video.remove') }}</button>
                </div>
                <div class="form-row">
                    <div class="form-col-12">
                        <label :for="`video-url-${index}`" class="db-field-title required">{{ $t('blog_video.url') }}</label>
                        <input :id="`video-url-${index}`" :value="video.url" @input="change(index, 'url', $event.target.value)"
                            type="url" maxlength="2048" required class="db-field-control" placeholder="https://..." />
                    </div>
                    <div class="form-col-12 sm:form-col-6">
                        <label :for="`video-ratio-${index}`" class="db-field-title">{{ $t('blog_video.shape') }}</label>
                        <select :id="`video-ratio-${index}`" :value="ratioChoice(video)" @change="chooseRatio(index, $event.target.value)" class="db-field-control">
                            <option value="auto">{{ $t('blog_video.auto') }}</option>
                            <option value="16:9">16:9 — {{ $t('blog_video.landscape') }}</option>
                            <option value="9:16">9:16 — {{ $t('blog_video.portrait') }}</option>
                            <option value="1:1">1:1 — {{ $t('blog_video.square') }}</option>
                            <option value="4:5">4:5</option>
                            <option value="4:3">4:3</option>
                            <option value="custom">{{ $t('blog_video.custom') }}</option>
                        </select>
                    </div>
                    <div v-if="ratioChoice(video) === 'custom'" class="form-col-12 sm:form-col-6">
                        <label :for="`video-custom-${index}`" class="db-field-title">{{ $t('blog_video.custom_ratio') }}</label>
                        <input :id="`video-custom-${index}`" :value="video.aspect_ratio" @input="change(index, 'aspect_ratio', $event.target.value)"
                            type="text" pattern="[0-9]{1,5}:[0-9]{1,5}" required class="db-field-control" placeholder="1080:1920" />
                    </div>
                </div>
                <p class="mt-2 text-xs text-slate-500">{{ $t('blog_video.ratio_hint') }}</p>
                <p v-for="(error, key) in videoErrors(index)" :key="key" class="db-field-alert mt-2">{{ error }}</p>
                <details class="mt-4">
                    <summary class="cursor-pointer font-semibold text-sm">{{ $t('blog_video.details') }}</summary>
                    <p class="my-3 text-sm text-slate-500">{{ $t('blog_video.seo_hint') }}</p>
                    <div class="form-row">
                        <div v-for="field in ['title', 'description', 'thumbnail_url', 'upload_date', 'transcript']" :key="field" class="form-col-12">
                            <label :for="`video-${field}-${index}`" class="db-field-title">{{ $t(`blog_video.${field}`) }}</label>
                            <textarea v-if="field === 'description' || field === 'transcript'" :id="`video-${field}-${index}`"
                                :value="video[field]" @input="change(index, field, $event.target.value)" :rows="field === 'transcript' ? 5 : 2"
                                :maxlength="field === 'transcript' ? 20000 : 1000" class="db-field-control"></textarea>
                            <input v-else :id="`video-${field}-${index}`" :value="video[field]" @input="change(index, field, $event.target.value)"
                                :type="field === 'upload_date' ? 'date' : (field === 'thumbnail_url' ? 'url' : 'text')"
                                :maxlength="field === 'title' ? 190 : 2048" class="db-field-control" />
                        </div>
                    </div>
                </details>
                <details v-if="preview(video)" class="mt-4" :key="`preview-${index}-${video.url}-${video.aspect_ratio}`" @toggle="togglePreview(index, $event.target.open)">
                    <summary class="cursor-pointer font-semibold text-sm">{{ $t('blog_video.preview') }}</summary>
                    <BlogVideoEmbed v-if="opened[index]" :video="preview(video)" class="mt-4" />
                </details>
                <p v-else-if="video.url" class="mt-3 text-sm text-amber-700">{{ $t('blog_video.full_url_hint') }}</p>
            </div>
            <button v-if="modelValue.length < 10" type="button" @click="add" class="db-btn py-2 text-primary bg-primary-slate">
                + {{ $t('blog_video.add') }}
            </button>
        </div>
    </div>
</template>

<script>
import BlogVideoEmbed from '../../frontend/blog/BlogVideoEmbed.vue';
import { emptyBlogVideo, previewBlogVideo } from '../../../services/blogVideo.js';
const presets = ['auto', '16:9', '9:16', '1:1', '4:5', '4:3'];
export default {
    name: 'BlogVideoEditor',
    components: { BlogVideoEmbed },
    props: { modelValue: { type: Array, default: () => [] }, errors: { type: Object, default: () => ({}) } },
    emits: ['update:modelValue'],
    data: () => ({ opened: {} }),
    methods: {
        preview: previewBlogVideo,
        add() { if (this.modelValue.length < 10) this.$emit('update:modelValue', [...this.modelValue, emptyBlogVideo()]); },
        remove(index) { this.opened = {}; this.$emit('update:modelValue', this.modelValue.filter((_, i) => i !== index)); },
        change(index, field, value) {
            if (field === 'url' || field === 'aspect_ratio') this.opened = { ...this.opened, [index]: false };
            this.$emit('update:modelValue', this.modelValue.map((video, i) => i === index ? { ...video, [field]: value } : video));
        },
        ratioChoice(video) { return presets.includes(video.aspect_ratio ?? 'auto') ? (video.aspect_ratio ?? 'auto') : 'custom'; },
        chooseRatio(index, value) { this.change(index, 'aspect_ratio', value === 'custom' ? '1080:1920' : value); },
        togglePreview(index, open) { this.opened = { ...this.opened, [index]: open }; },
        videoErrors(index) { return Object.entries(this.errors).filter(([key]) => key === `videos.${index}` || key.startsWith(`videos.${index}.`)).flatMap(([, messages]) => messages); },
    },
};
</script>
