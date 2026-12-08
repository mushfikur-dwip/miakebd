<template>
    <div class="rate-product">
        <!-- Open form: star picker, optional text, optional photo slots. -->
        <template v-if="open">
            <div class="flex items-center gap-3 mb-3" v-if="!compact">
                <img :src="product.image" :alt="product.name" class="w-12 h-12 object-cover rounded-md flex-shrink-0" />
                <h4 class="font-medium capitalize">{{ product.name }}</h4>
            </div>
            <div class="mb-3">
                <h5 class="font-semibold mb-2">{{ $t('label.your_rating') }}</h5>
                <nav class="flex items-center gap-1">
                    <button v-for="n in 5" :key="n" type="button"
                        class="lab-fill-star !text-3xl inline-flex items-center justify-center w-11 h-11"
                        :class="star >= n ? '!text-[#F6A609]' : 'text-line'"
                        :aria-label="n + ' / 5'"
                        @click="pick(n)"></button>
                </nav>
                <small class="db-field-alert" v-if="errors.star">{{ errors.star[0] }}</small>
            </div>
            <div class="mb-3">
                <textarea v-model="text" rows="3" class="field-control"
                    :placeholder="$t('label.anything_to_add')"
                    :aria-label="$t('label.anything_to_add')"></textarea>
                <small class="db-field-alert" v-if="errors.review">{{ errors.review[0] }}</small>
            </div>
            <!-- Upload slots are for a brand-new rating only (Finding 1):
                 editing an existing review covers star and text here. -->
            <div class="mb-3" v-if="showPhotoSlots">
                <div class="flex flex-wrap gap-3">
                    <div class="relative" v-for="index in 5" :key="index - 1">
                        <button v-if="previews[index - 1]" @click="removeFile(index - 1)" type="button"
                            class="lab-fill-close text-xs w-5 h-5 leading-5 rounded-full shadow absolute -top-1 -right-1 text-danger bg-white"></button>
                        <img v-if="photoAt(index - 1)" :src="photoAt(index - 1)" alt="product"
                            class="rounded-lg w-16 h-16 object-cover" />
                        <label v-if="!photoAt(index - 1)"
                            class="relative rounded-lg w-16 h-16 flex flex-col items-center justify-center gap-1 cursor-pointer bg-cream-deep">
                            <input @change="addFile($event, index - 1)" type="file" accept="image/jpeg,image/png,image/webp"
                                class="absolute inset-0 -z-10 rounded-lg opacity-0">
                            <i class="lab-fill-image text-xl text-text cursor-pointer"></i>
                        </label>
                    </div>
                </div>
                <p class="text-sm text-text mt-1" role="status" v-if="pendingPhotos > 0">{{ $t('message.preparing_photo') }}</p>
                <small class="db-field-alert" v-if="photoError">{{ photoError }}</small>
            </div>
            <!-- Editing an existing review: its stored photos, read-only,
                 plus a link to the old edit page for actually changing them. -->
            <template v-else>
                <div class="mb-3" v-if="storedImages.length">
                    <div class="flex flex-wrap gap-3">
                        <img v-for="(image, index) in storedImages" :key="index" :src="image" alt="product"
                            class="rounded-lg w-16 h-16 object-cover" />
                    </div>
                </div>
                <div class="mb-3" v-if="canManagePhotosLink">
                    <router-link :to="{ name: 'frontend.account.productReview.edit', params: { slug: product.slug, id: existing.id } }"
                        class="underline text-sm">{{ $t('label.manage_photos') }}</router-link>
                </div>
            </template>
            <div class="flex flex-wrap gap-3">
                <button type="button" :disabled="!canSubmit" @click="submit"
                    class="field-button w-fit font-semibold tracking-wide disabled:opacity-50">{{ $t('button.submit_review') }}</button>
                <button type="button" @click="cancel"
                    class="font-bold text-center h-12 leading-12 px-8 rounded-full whitespace-nowrap bg-cream capitalize">{{ $t('button.cancel') }}</button>
            </div>
        </template>

        <!-- Rated: filled stars, first line of the review, edit link; a
             "thanks" note shows right after a fresh save even before the
             parent has handed back the saved review as a prop (it is read
             from the local `savedReview` via the `existing` computed then). -->
        <template v-else-if="showRatedView">
            <div class="flex items-center gap-3 mb-2" v-if="!compact">
                <img :src="product.image" :alt="product.name" class="w-12 h-12 object-cover rounded-md flex-shrink-0" />
                <h4 class="font-medium capitalize">{{ product.name }}</h4>
            </div>
            <nav class="flex items-center gap-1">
                <i v-for="n in 5" :key="n" class="lab-fill-star !text-xl"
                    :class="displayStar >= n ? '!text-[#F6A609]' : 'text-line'"></i>
            </nav>
            <p class="truncate text-sm text-text" v-if="displayText">{{ displayText }}</p>
            <p class="text-sm text-success" v-if="saved">{{ $t('message.thanks_for_your_review') }}</p>
            <button type="button" class="underline text-sm" @click="edit">{{ $t('button.edit_review') }}</button>
        </template>

        <!-- Unrated: thumbnail, name, five empty stars to tap. -->
        <template v-else>
            <div class="flex items-center gap-3 mb-2" v-if="!compact">
                <img :src="product.image" :alt="product.name" class="w-12 h-12 object-cover rounded-md flex-shrink-0" />
                <h4 class="font-medium capitalize">{{ product.name }}</h4>
            </div>
            <nav class="flex items-center gap-1">
                <button v-for="n in 5" :key="n" type="button" class="lab-fill-star !text-3xl text-line inline-flex items-center justify-center w-11 h-11"
                    :aria-label="n + ' / 5'" @click="pick(n)"></button>
            </nav>
            <p class="text-sm text-text">{{ $t('label.tap_a_star_to_rate') }}</p>
        </template>
    </div>
</template>

<script>
import alertService from "../../../services/alertService";
import { fitPhoto } from "../../../services/reviewPhotoService";

export default {
    name: "RateProductComponent",
    props: {
        product: {
            type: Object,
            default: () => ({}),
        },
        review: {
            type: Object,
            default: null,
        },
        save: {
            type: Function,
            required: true,
        },
        // Only controls the "Add or remove photos" link shown while editing
        // an existing review (Finding 1) — this component itself never
        // uploads or deletes a stored photo.
        canManagePhotos: {
            type: Boolean,
            default: false,
        },
        compact: {
            type: Boolean,
            default: false,
        },
    },
    emits: ['saved'],
    data() {
        return {
            star: 0,
            text: '',
            files: Array(5).fill(null),
            previews: Array(5).fill(null),
            open: false,
            saving: false,
            saved: false,
            // The component's own record of a review it just created or
            // updated, used when the parent passes `review` as null/stale
            // (Finding 2) — never read from props.
            savedReview: null,
            errors: {},
            // Photos still being prepared by addFile(); Submit waits for them.
            pendingPhotos: 0,
            // Moved on by cancel(), a successful save and unmounting: a photo
            // that finishes preparing after that is dropped, not slotted
            // into a form that has closed.
            photoGeneration: 0,
        };
    },
    computed: {
        // The review to treat as "the" review: the parent's prop if it has
        // one, else what this component itself just saved.
        existing() {
            return this.review || this.savedReview;
        },
        rated() {
            return !!this.existing && !this.open;
        },
        canSubmit() {
            return this.star >= 1 && !this.saving && this.pendingPhotos === 0;
        },
        // Template-only helpers; they do not change the contract above.
        showRatedView() {
            return this.rated || this.saved;
        },
        displayStar() {
            return this.existing ? this.existing.star : this.star;
        },
        displayText() {
            const text = this.existing ? (this.existing.review || '') : this.text;
            return text.split('\n')[0];
        },
        // Upload slots are for a brand-new rating only (Finding 1): editing
        // an existing review covers star and text here, not photos.
        showPhotoSlots() {
            return !this.existing;
        },
        storedImages() {
            return (this.existing && this.existing.images) || [];
        },
        canManagePhotosLink() {
            return !!this.existing && this.canManagePhotos && !!this.existing.id && !!this.product.slug;
        },
        // A photo that could not be added here, or the server's refusal of
        // one: `images`, or the first `images.N` key it named.
        photoError() {
            const errors = this.errors || {};
            const key = errors.images ? 'images' : Object.keys(errors).find((name) => /^images\.\d+$/.test(name));

            return (key && errors[key] && errors[key][0]) || '';
        },
    },
    methods: {
        pick(n) {
            this.star = n;
            this.open = true;
            const errors = { ...this.errors };
            delete errors.star;
            this.errors = errors;
        },
        edit() {
            if (this.existing) {
                this.star = this.existing.star;
                this.text = this.existing.review || '';
            }
            this.open = true;
            this.saved = false;
        },
        cancel() {
            if (this.existing) {
                this.star = this.existing.star;
                this.text = this.existing.review || '';
            } else {
                this.star = 0;
                this.text = '';
            }
            this.clearFiles();
            this.errors = {};
            this.open = false;
            this.photoGeneration++;
        },
        // Every photo is redrawn first (reviewPhotoService): a camera photo
        // over the server's 2 MB limit is shrunk rather than failing the
        // whole review, and the location data a phone stores in it is dropped.
        async addFile(event, index) {
            const input = event.target;
            const file = input.files && input.files[0];
            // Emptied so choosing the same file again still fires a change.
            input.value = '';
            if (!file) {
                return;
            }
            const generation = this.photoGeneration;
            this.pendingPhotos++;
            try {
                const photo = await fitPhoto(file);
                // Cancelled, saved or unmounted meanwhile: drop the photo.
                if (generation !== this.photoGeneration) {
                    return;
                }
                this.files[index] = photo;
                this.previews[index] = URL.createObjectURL(photo);
                const errors = { ...this.errors };
                delete errors.images;
                this.errors = errors;
            } catch (e) {
                if (generation !== this.photoGeneration) {
                    return;
                }
                this.errors = { ...this.errors, images: [this.$t('message.photo_not_added')] };
            } finally {
                this.pendingPhotos--;
            }
        },
        removeFile(index) {
            if (this.previews[index]) {
                URL.revokeObjectURL(this.previews[index]);
            }
            this.files[index] = null;
            this.previews[index] = null;
        },
        // Revokes every chosen-file preview still held and empties both
        // slot arrays — shared by submit()'s success path, cancel() and
        // beforeUnmount so no object URL outlives the picture it points to.
        clearFiles() {
            this.previews.forEach((url) => {
                if (url) {
                    URL.revokeObjectURL(url);
                }
            });
            this.files = Array(5).fill(null);
            this.previews = Array(5).fill(null);
        },
        // Newly chosen file first, else the stored picture already on the
        // review (read-only here — editing stored pictures is out of scope).
        photoAt(index) {
            return this.previews[index] || this.storedImages[index] || null;
        },
        formData() {
            const fd = new FormData();
            fd.append('product_id', this.product.id);
            fd.append('star', this.star);
            fd.append('review', this.text);
            // Only a brand-new rating ever carries photos here (Finding 1);
            // editing an existing review never appends images[].
            if (!this.existing) {
                this.files.forEach((file) => {
                    if (file instanceof File) {
                        fd.append('images[]', file);
                    }
                });
            }
            return fd;
        },
        submit() {
            if (this.star < 1) {
                this.errors = { ...this.errors, star: [this.$t('message.choose_a_star')] };
                return Promise.resolve();
            }
            this.errors = {};
            this.saving = true;
            const onSuccess = (res) => {
                this.saving = false;
                this.savedReview = res.data.data;
                this.$emit('saved', res.data.data);
                this.clearFiles();
                this.saved = true;
                this.open = false;
                this.photoGeneration++;
            };
            const onFailure = (err) => {
                this.saving = false;
                this.errors = err?.response?.data?.errors || {};
                const message = err?.response?.data?.message;
                alertService.error(message || this.$t('message.something_went_wrong'));
            };
            return this.save(this.formData(), this.existing).then(onSuccess, onFailure);
        },
    },
    beforeUnmount() {
        this.photoGeneration++;
        this.clearFiles();
    },
};
</script>
