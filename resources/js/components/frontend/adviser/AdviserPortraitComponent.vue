<template>
    <!-- Her portrait in the panel header: a still, with the clip for the
         same pose played over it. The frame is the clips' own blush, so a
         clip that is still loading (or never loads) shows the still and
         nothing jumps. Decoration only: screen readers skip it. -->
    <div class="adviser-portrait relative shrink-0 w-[72px] h-[72px] rounded-full bg-blush" aria-hidden="true">
        <div class="absolute inset-0 rounded-full overflow-hidden">
            <img :src="still" alt="" width="72" height="72" decoding="async"
                class="absolute inset-0 w-full h-full object-cover" />
            <video v-if="clip" :key="mood.pose" ref="clip" :src="clip" :loop="mood.loop"
                muted playsinline disablepictureinpicture preload="auto" tabindex="-1"
                class="adviser-portrait-clip absolute inset-0 w-full h-full object-cover"
                @ended="$emit('ended', mood.pose)"></video>
        </div>
        <!-- "Noted": the small gold tick when a message or an answer lands. -->
        <span v-if="mood.tick"
            class="adviser-portrait-tick absolute -top-0.5 ltr:-right-0.5 rtl:-left-0.5 w-5 h-5 inline-flex items-center justify-center rounded-full border border-white text-[11px] font-bold leading-none bg-gold text-heading">&#10003;</span>
    </div>
</template>

<script>
import { clipUrl, stillUrl } from "../../../services/adviser/adviserArt.js";

export default {
    name: "AdviserPortraitComponent",
    props: {
        // adviserMoods' state: { pose, loop, still, tick }.
        mood: { type: Object, required: true },
    },
    emits: ["ended", "refused"],
    data() {
        return {
            // This browser will not play her clips (a phone in low-power
            // mode refuses even a silent one): stills from here on.
            stillsOnly: false,
        };
    },
    computed: {
        still: function () {
            return stillUrl("", this.mood.pose);
        },
        clip: function () {
            return this.stillsOnly || this.mood.still ? null : clipUrl("", this.mood.pose);
        },
    },
    mounted() {
        this.start();
    },
    watch: {
        // A new pose is a new <video> (it is keyed by pose).
        clip: function () {
            this.$nextTick(() => this.start());
        },
    },
    methods: {
        // Silent and inline are set on the element itself before play() is
        // asked for: that is what phones check before letting a clip start
        // without a tap, and an attribute alone is not always enough.
        start: function () {
            const video = this.$refs.clip;

            if (!video || typeof video.play !== "function") {
                return;
            }

            video.muted = true;
            video.defaultMuted = true;
            video.playsInline = true;

            try {
                const playing = video.play();

                if (playing && typeof playing.catch === "function") {
                    playing.catch((error) => this.refused(error));
                }
            } catch (error) {
                this.refused(error);
            }
        },
        // AbortError is only the next pose replacing this clip before it
        // began: that is not a refusal.
        refused: function (error) {
            if (error && (error.name === "NotAllowedError" || error.name === "NotSupportedError")) {
                this.stillsOnly = true;
                this.$emit("refused");
            }
        },
    },
};
</script>

<style scoped>
.adviser-portrait-clip {
    animation: adviser-fade 0.15s ease-out both;
}

.adviser-portrait-tick {
    animation: adviser-tick 0.3s ease-out both;
}

@keyframes adviser-fade {
    from {
        opacity: 0;
    }
    to {
        opacity: 1;
    }
}

@keyframes adviser-tick {
    from {
        opacity: 0;
        transform: scale(0.4);
    }
    to {
        opacity: 1;
        transform: scale(1);
    }
}

@media (prefers-reduced-motion: reduce) {
    .adviser-portrait-clip,
    .adviser-portrait-tick {
        animation: none;
    }
}
</style>
