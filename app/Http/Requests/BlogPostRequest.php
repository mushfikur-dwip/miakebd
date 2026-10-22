<?php

namespace App\Http\Requests;

use App\Support\BlogVideo;
use App\Http\Requests\Concerns\SanitizesHtml;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BlogPostRequest extends FormRequest
{
    use SanitizesHtml;

    protected function prepareForValidation(): void
    {
        // Rich text shown with v-html later: formatting stays, scripts go.
        $this->sanitizeHtmlFields(['content']);

        // The admin saves images with FormData, so its video list is JSON.
        // Ordinary API callers may still submit an array. Malformed JSON is
        // left intact and rejected by the array rule instead of clearing data.
        if (is_string($this->input('videos'))) {
            try {
                $decoded = json_decode($this->input('videos'), true, 32, JSON_THROW_ON_ERROR);
                $this->merge(['videos' => $decoded]);
            } catch (\JsonException) {
                // The validator reports the videos field below.
            }
        }
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $id = $this->route('blogPost')?->id;

        return [
            'title'            => ['required', 'string', 'max:190', Rule::unique('blog_posts', 'title')->ignore($id)],
            // Optional. The service slugifies the title when this is blank, but
            // an admin can pin a short URL for a long headline — and once a
            // post is indexed, the slug must stay editable rather than silently
            // tracking every title tweak.
            'slug'             => ['nullable', 'string', 'max:190', 'regex:/^[A-Za-z0-9\-_.]+$/', Rule::unique('blog_posts', 'slug')->ignore($id)],
            'blog_category_id' => ['nullable', 'numeric', 'exists:blog_categories,id'],
            'excerpt'          => ['nullable', 'string', 'max:500'],
            'content'          => ['required', 'string'],
            'videos'           => ['nullable', 'array', 'list', 'max:10'],
            'videos.*'         => ['required', 'array:url,aspect_ratio,title,description,thumbnail_url,upload_date,transcript'],
            'videos.*.url'     => ['bail', 'required', 'string', 'max:2048', function ($attribute, $value, $fail) {
                if (BlogVideo::normalize(['url' => $value]) === null) {
                    $fail('Paste a full HTTPS YouTube, Facebook video/reel, or TikTok video URL. For a short share link, open it first and copy the full video address; embed HTML is not supported.');
                }
            }],
            'videos.*.aspect_ratio' => ['bail', 'nullable', 'string', function ($attribute, $value, $fail) {
                if (BlogVideo::aspectRatio($value) === null) {
                    $fail('Use auto or width:height (for example 9:16, 16:9 or 1:1). Each dimension must be 1 to 10000 and the ratio between 1:10 and 10:1.');
                }
            }],
            'videos.*.title' => ['nullable', 'string', 'max:190'],
            'videos.*.description' => ['nullable', 'string', 'max:1000'],
            'videos.*.thumbnail_url' => ['bail', 'nullable', 'string', 'max:2048', function ($attribute, $value, $fail) {
                if (!BlogVideo::isPublicImageUrl($value)) {
                    $fail('The thumbnail must use a public HTTPS image URL.');
                }
            }],
            'videos.*.upload_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'videos.*.transcript' => ['bail', 'nullable', 'string', 'max:20000', function ($attribute, $value, $fail) {
                if (strip_tags($value) !== $value) {
                    $fail('Enter the transcript as plain text, without HTML.');
                }
            }],
            'author_name'      => ['nullable', 'string', 'max:190'],
            'is_featured'      => ['nullable', 'boolean'],
            'published_at'     => ['nullable', 'date'],
            // Comma-separated blog_tags ids — see BlogPostService::syncTags()
            // for why it is not an array field.
            'tags'             => ['nullable', 'string', 'regex:/^[0-9,\s]*$/'],

            'meta_title'       => ['nullable', 'string', 'max:190'],
            'meta_description' => ['nullable', 'string', 'max:500'],
            'meta_keywords'    => ['nullable', 'string', 'max:1000'],
            'canonical_url'    => ['nullable', 'url', 'max:190'],
            'robots'           => ['nullable', 'string', 'max:100'],

            'status'           => ['required', 'numeric'],
            // 4MB: blog covers are wide hero images, and the 2MB product limit
            // rejected ordinary 1600px photos straight off a phone.
            'image'            => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ];
    }

    public function messages(): array
    {
        return [
            'slug.regex'             => 'The slug may only contain letters, numbers, dashes, underscores and dots.',
            'blog_category_id.exists' => 'The selected blog category no longer exists.',
        ];
    }
}
