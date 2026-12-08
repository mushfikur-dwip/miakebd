<?php

namespace App\Support;

use App\Models\BlogPost;
use Illuminate\Support\Carbon;

class BlogVideoSchema
{
    /** Only describe real, visible videos with the metadata an editor supplied. */
    public static function forPost(BlogPost $post): array
    {
        $nodes = [];
        foreach (BlogVideo::normalizeList($post->videos) as $index => $video) {
            // Never substitute the article date for the video's original upload
            // date, or a site logo for the video's thumbnail.
            if ($video['title'] === '' || $video['thumbnail_url'] === '' || $video['upload_date'] === '') {
                continue;
            }

            $node = [
                '@type' => 'VideoObject',
                '@id' => $post->url . '#video-' . ($index + 1),
                'name' => $video['title'],
                'description' => $video['description'],
                'thumbnailUrl' => [$video['thumbnail_url']],
                'uploadDate' => Carbon::parse($video['upload_date'])->startOfDay()->toIso8601String(),
                'embedUrl' => $video['embed_url'],
                'url' => $post->url . '#video-' . ($index + 1),
                'isPartOf' => ['@id' => $post->url . '#article'],
                'transcript' => $video['transcript'],
            ];
            $nodes[] = array_filter($node, fn ($value) => $value !== '');
        }

        return $nodes;
    }
}
