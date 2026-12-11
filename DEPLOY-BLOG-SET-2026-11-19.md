# DO NOT DEPLOY: already live (20 articles published) and superseded by suglow-POS-DISCOUNT-SIGN-2026-11-19.zip, which carries all of it. Do not run blog:publish-set again for this.

# Deploy: ২০টি বাংলা স্কিন কেয়ার ব্লগ (2026-11-19)

One zip: `suglow-BLOG-SET-2026-11-19.zip`, the whole website code.

It is built on `suglow-POS-ROUNDING-2026-11-19.zip`, which the site serves
today (bundle `app-DOSQVO_c.js`, unchanged by this release). Deploy only this
zip, and never an older zip after it. **No migration. No new bundle.**

## What changes

- `php artisan blog:publish-set` publishes 20 Bangla skincare articles, each with:
  - a Higgsfield cover photo
  - a category and concern tags
  - SEO title, description and keywords
  - links to 5-8 Suglow products and to shop pages
  - a FAQ block
- **6 new blog categories:** স্কিন কেয়ার রুটিন, ত্বকের ধরন অনুযায়ী যত্ন, ত্বকের সমস্যা ও সমাধান, সানস্ক্রিন ও রোদ সুরক্ষা, উপাদান গাইড, কেনাকাটার গাইড.
- **14 concern tags:** ব্রণ, কালো দাগ, তৈলাক্ত ত্বক, শুষ্ক ত্বক, সংবেদনশীল ত্বক, রোদে পোড়া, উজ্জ্বল ত্বক, বয়সের ছাপ, বড় লোমকূপ, ব্ল্যাকহেডস, চোখের নিচে কালো দাগ, ঠোঁটের যত্ন, কোরিয়ান স্কিন কেয়ার, ছেলেদের ত্বকের যত্ন.
- The empty placeholder category "test" is switched off (not deleted).
- Featured article: শীতে ত্বকের যত্ন (winter-dry-skin-care).
- Every article page now carries FAQPage JSON-LD built from its FAQ block. This is used by Google and AI answer engines.
- Safe to run again. An article that already exists is never rewritten, so edits made in Admin -> Blog are kept.

## Deploy

Retired: do not deploy this zip. Use `DEPLOY-POS-DISCOUNT-SIGN-2026-11-19.md`.

## Checks

    curl -s https://suglow.com/api/frontend/blog/overview | head -c 300
    curl -s -o /dev/null -w "%{http_code}\n" https://suglow.com/blog/how-to-use-sunscreen
    curl -s https://suglow.com/blog/how-to-use-sunscreen | grep -c '"FAQPage"'
    curl -s https://suglow.com/sitemap.xml | grep -c '/blog/'

1. The overview lists the winter article as `featured` with recent posts. Empty `"recent":[]` means the command did not run.
2. The article URL returns 200. A 404 means the command did not run, or the cache was not cleared.
3. The FAQPage count is 1.
4. The sitemap has about 41 blog URLs: the index, 6 categories, 14 tags and 20 articles.
