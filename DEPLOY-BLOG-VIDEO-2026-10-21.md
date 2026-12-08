# Suglow blog video update — 21 October 2026

Upload `suglow-BLOG-VIDEO-2026-10-21.zip` to `~/domains/suglow.com/public_html`, then run:

```bash
cd ~/domains/suglow.com/public_html &&
php artisan down --retry=60 &&
unzip -o suglow-BLOG-VIDEO-2026-10-21.zip &&
bash scripts/deploy-update.sh &&
rm suglow-BLOG-VIDEO-2026-10-21.zip
```

This is an application update for the existing working installation. It preserves the server's Composer manifests, installed packages, `.env`, storage and uploads. It does not run Composer install/update or require a new package. Use `deploy-update.sh` above, not the older `deploy.sh`.

The script runs the new migration that adds the optional `videos` JSON column to blog posts. Existing articles remain compatible. Cache rebuilding and bringing the site back online are included. Back up the live database before applying migrations.

## Add a video

1. Admin → Blog → Add/Edit post → **Videos → Add video**.
2. Paste a public YouTube, Facebook or TikTok video link.
3. Choose **9:16** for vertical video or **16:9** for horizontal video. Auto uses vertical for Shorts, Reels and TikTok, horizontal otherwise. Square, 4:5, 4:3 and a custom width:height such as `1080:1920` are also available.
4. Open **Preview video**. Save the post and check its public page on a phone.
5. Optionally enter the video title, description, original upload date, thumbnail URL and transcript under **Video details & transcript**. YouTube provides a thumbnail automatically; Facebook/TikTok need a public HTTPS thumbnail URL for video structured data.

Use the full video page URL. If the platform gives a shortened TikTok/Facebook sharing link, open it in your browser and copy the full address after it redirects. Private, removed or embedding-disabled videos cannot play on another website; the original-platform link remains available.

Up to 10 videos per post. The editor supports removing all videos and editing existing posts. Playback is not automatic. Videos resize without cropping; a narrow YouTube landscape player may show letterboxing to preserve usable controls.

## Search visibility

Video metadata is rendered in the initial HTML as `VideoObject` only when the real title, thumbnail and upload date are present. The existing article schema, canonical URLs and sitemap stay in place. Video descriptions and transcripts also appear in the HTML fallback for readers/crawlers without storefront JavaScript. Article concern tags are described as topics, and videos are linked to their parent article in structured data.

Use accurate summaries, headings, author names, useful transcripts and relevant internal links in posts. These changes help discovery and understanding; they do not guarantee ranking or AI citations. See [Google video structured data](https://developers.google.com/search/docs/appearance/structured-data/video) and [Google AI search guidance](https://developers.google.com/search/docs/appearance/ai-features).

After deployment, test one portrait and one landscape public video, then check the public article URL in Google Rich Results Test/Search Console. Layout and local application tests cannot verify a particular external video's permissions or regional availability.
