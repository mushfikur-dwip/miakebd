# DO NOT DEPLOY: already live (70 blog posts, /blog/melasma-treatment answers 200, sitemap is an index - checked 2026-11-20) and superseded by suglow-ATTACH-REPLACE-2026-11-20.zip, which carries all of it. Deploy that zip instead (see DEPLOY-ATTACH-REPLACE-2026-11-20.md).

# Deploy: ৫০টি নতুন গবেষণাভিত্তিক বাংলা স্কিন কেয়ার ব্লগ (2026-11-19)

One zip: `suglow-BLOG-SET-2-2026-11-19.zip`, the whole website code.

It is built on `suglow-SITEMAP-2026-11-19.zip` and contains it. Deploying this
zip also ships SITEMAP and AD-EVENTS-ALERT; their checks are at the end. When
this was built the site served BABY-CARE (bundle `app-MS604Ze_.js`) and the
live sitemap was still the old single file. Deploy only this zip, and never an
older zip after it.

PHP and data only: the bundle stays `app-MS604Ze_.js`. **No migration, no new package.**

## What changes

- `php artisan blog:publish-set` publishes **50 new Bangla articles**, adding to the 20 already live, for 70 in total.
  - The 20 live ones are not touched, because the command skips any slug that already exists.
  - Every article was written from peer-reviewed research and dermatology bodies: PubMed/PMC systematic reviews, RCTs, guidelines, AAD, DermNet.
  - It was then checked by an independent reviewer for science, safety, product fit, SEO and Bangla, and fixed: 0 critical and 44 major findings, all fixed or answered with a reason.
  - Reviews are kept in `C:\Users\User\suglow-blog-work\reviews` on the office PC.
- **Each article has:**
  - 1,500-1,900 words
  - 6-8 linked in-stock Suglow products
  - 3+ shop pages and 2-3 sibling articles
  - a FAQ block (FAQPage JSON-LD)
  - a "তথ্যসূত্র" list of 6 research references
  - a Higgsfield cover (1600x900, no text)
- **New blog categories:** শরীরের ত্বকের যত্ন, মৌসুমি ত্বকের যত্ন, জীবনযাপন ও ভুল ধারণা.
- **New concern tags:** লালচে ভাব ও র‍্যাশ, খসখসে ত্বক ও দানা, শরীরের ত্বক.
- **Topics:**
  - মেছতা; ঘাড় / বগল / হাঁটু-কনুইয়ের কালো দাগ; পিঠের ব্রণ; ফাঙ্গাল একনে; হরমোনাল ব্রণ; ব্রণের গর্ত; রোজাসিয়া; একজিমা; কেরাটোসিস পিলারিস
  - বলিরেখা; চোখ ফোলা; ত্বক উজ্জ্বল; ডিহাইড্রেটেড ও মিশ্র ত্বক; ঘামাচি; পা ফাটা; বডি কেয়ার; স্ট্রেচ মার্ক; রেজর বাম্প
  - হায়ালুরনিক, স্যালিসাইলিক, AHA, অ্যাজেলাইক, সেরামাইড, সেন্টেলা, স্নেইল মিউসিন, আরবুটিন / ট্রানেক্সামিক, বেনজয়েল পারক্সাইড, রাইস
  - উপাদান মেশানো; লেয়ারিং ক্রম; রাতের রুটিন; বাজেট রুটিন; টিনএজ; ৩০+; গর্ভাবস্থা; এক্সফোলিয়েশন; শিট মাস্ক; সিরাম বাছাই; পার্জিং
  - গরমে যত্ন; মিনারেল বনাম কেমিক্যাল সানস্ক্রিন; ভুল ধারণা; ঘরোয়া ফেসপ্যাক; খাবার; হিজাব / মাস্কে ব্রণ; দূষণ; রং উজ্জ্বলের ক্রিমের ঝুঁকি
- `php artisan seo:llms` must run after the unzip. The live `llms.txt` (the AI-crawler summary) had dropped to 154 lines and lost the concern, best, product-type and Korean sections, because the zips carry a stale static copy. The command rebuilds it from the live catalogue.

## Deploy

Retired: do not deploy this zip. It is live (checked 2026-11-20: 9 blog
categories with 70 posts, `/blog/melasma-treatment` answers 200, the sitemap
is an index). Its code is inside `suglow-ATTACH-REPLACE-2026-11-20.zip`:
deploy that one with `DEPLOY-ATTACH-REPLACE-2026-11-20.md`. The old zip is in
`old-releases-do-not-deploy`.

**What its last steps were expected to print (for reference):**
- `blog:publish-set` ends with "50 article(s) published, 50 cover(s) attached". Its table shows the 20 old ones as "already published".
- `sitemap:generate` ends with "Generated ... URLs in 4 file(s)".
- `schedule:list` shows `*/15 ... sitemap:generate --if-changed` and `40 2 ... sitemap:generate`.

## Checks after deploy

    grep -o '"release": *"[^"]*"' RELEASE-MANIFEST.json

`"BLOG-SET-2-2026-11-19"` = this zip is live.

    curl -s https://suglow.com/api/frontend/blog/categories

**Expected:** 9 categories, with posts_count adding up to 70. The blog categories endpoint is cached for up to 5 minutes.

    curl -s -o /dev/null -w "%{http_code}\n" https://suglow.com/blog/melasma-treatment
    curl -s https://suglow.com/blog/melasma-treatment | grep -c '"FAQPage"'

**Expected:** `200`, then `1`.

    curl -s https://suglow.com/sitemap-blog.xml | grep -c "<loc>https://suglow.com/blog/"

**Expected:** about 96 (blog home, 9 categories, 17 concerns, 70 posts; empty ones are left out).

    curl -s https://suglow.com/llms.txt | wc -l

**Expected:** well above 154.

    curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" https://suglow.com/api/admin/setting/outlet

**Expected:** `401`. `404` means run `php artisan route:cache` again.

**SITEMAP checks (from DEPLOY-SITEMAP-2026-11-19.md):**
- `curl -s https://suglow.com/sitemap.xml` starts with `<sitemapindex` and lists the four section files. `<urlset` means sitemap:generate has not run.
- `curl -s https://suglow.com/sitemap-products.xml | grep -c "<url>"` gives about 1566.
- `curl -s https://suglow.com/sitemap-collections.xml | grep -c "<lastmod>2026-08"` gives 0 or close to it.

**AD-EVENTS-ALERT checks:**
- `grep -c "REFUSED_ACCESS" app/Services/MetaConversionsService.php` gives a number above 0.
- `php artisan meta:send-events ; php artisan tiktok:send-events` prints no error. If the Meta token is still wrong, Telegram gets "Meta stopped accepting the website's ad events".

## What was tested

- `tests/Feature/BlogPublishSetTest.php` checks every shipped file:
  - 70 articles, 9 categories, 17 tags, one featured
  - Bangla titles, meta lengths, a cover under 300 KB each
  - at least 4 FAQ questions, no h1, no ফর্সা
  - every body link stays on suglow.com, and every sibling link points to an existing article
  - 3 or more products per article
  - research references only on approved hosts (PubMed, PMC, DOI, AAD, BAD, DermNet, WHO, NHS, Cleveland Clinic, Mayo Clinic, Europe PMC)
  - publishing twice changes nothing, and a staff edit survives
  - FAQPage is in the page's JSON-LD
- The full PHPUnit suite (see the hand-off for the result) and `node validate.mjs` on all 50: every product URL is in the live in-stock feed of 19 Nov.

## Not verified

- Product stock moves. A product sold out after 19 Nov still shows its link; its page then says out of stock.
- Search ranking is Google's to decide. Expect weeks, not days, for new articles.
