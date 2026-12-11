# Suglow blog launch set (2026-11-19)

20 Bangla skincare articles published by `php artisan blog:publish-set`.

- `taxonomy.json` — blog categories and concern tags (created when missing, matched by slug).
- `posts/<slug>.json` — one article's metadata.
- `posts/<slug>.html` — the article body (sanitised HTML, Bangla).
- `covers/<slug>.jpg` — the cover (1600x900 JPEG, under 250 KB), attached to the media library.

The command is safe to repeat: an article whose slug already exists is never
rewritten from its file (staff edits in Admin -> Blog win), a missing cover is attached.

- `corrections.json` — spelling found after articles went live (2026-12-03). The
  command replaces those words inside the published articles, whatever else staff
  have changed in them, and writes a backup (`--revert=<backup>` puts it back).
  `terms` apply to every article, `articles` to one, `keep` lists phrases that name
  two spellings on purpose. The reference list of an article is never touched.
  When you correct a word in a file under `posts/`, add the pair here too, or the
  article already on the site keeps the old spelling.

One spelling per term across the set: ট্রেটিনোইন, হায়ালুরনিক অ্যাসিড, বেনজয়েল পারক্সাইড,
গ্লুটাথায়োন, হিউমেক্ট্যান্ট, পেট্রোলাটাম, ক্লেনজার/ক্লেনজিং, ময়েশ্চারাইজার, সেরামাইড.

Sets: 20 + 50 articles on 2026-11-19; five winter articles on 2026-12-03 (scabies or
dry-skin itch, ringworm and steroid creams, mustard oil, winter dandruff, baby skin).

## Writing rules (for anyone adding a 21st article)

**Language:** Bangla throughout. Write English or Banglish terms in brackets the first
time they appear, for example নিয়াসিনামাইড (Niacinamide) or সানস্ক্রিন (Sunscreen). People search in all three forms.

**SEO:**
- Put the primary Bangla search phrase in the title, the first sentence, one H2 and `meta_title`.
- `meta_title` is at most 60 characters. `meta_description` is 120-158 characters.
- Answer the question directly in the first two sentences, so Google can use them as a featured snippet.

**Length:** 1,300-1,900 words. Use short paragraphs.

**HTML elements:**
- Allowed: `h2`, `h3`, `p`, `ul`, `ol`, `li`, `strong`, `em`, `a`, `blockquote`, and `div class="blog-faq"`.
- Do not use tables or `h1` (the page prints the title as H1).
- Do not use inline styles or images.

**Article structure, in order:**
1. An intro of 2-3 short paragraphs.
2. `<blockquote>` holding a "সংক্ষেপে" summary as a `<ul>` of 4-5 points.
3. 5-8 `h2` sections. Use `h3` for sub-steps.
4. A shopping section, for example "Suglow-এ কোথায় পাবেন". Link at least 4 real shop pages from the list below. Mention cash on delivery, nationwide delivery in 1-3 days, and the two Rangpur stores (https://suglow.com/stores).
5. `<h2>প্রায়ই জিজ্ঞাসিত প্রশ্ন</h2>`, then `<div class="blog-faq">` holding 5-6 pairs of `<h3>question?</h3><p>answer</p>`.
   - Phrase the questions the way people type them into Google.
   - Each answer is 1-3 sentences and stands on its own.
   - BlogMetaResolver turns this block into FAQPage JSON-LD.
6. A one-line closing. Add "ত্বকের গুরুতর সমস্যায় চর্মরোগ বিশেষজ্ঞের পরামর্শ নিন" wherever the topic is medical (acne, pigmentation, retinol, pregnancy and similar).
7. (Second set, 2026-11-19 onward) `<h2>তথ্যসূত্র</h2>` followed by an `<ol>` of 3-6 research sources the article actually relies on.
   - Use peer-reviewed papers or reviews (PubMed, PMC, doi.org) plus dermatology bodies (AAD, BAD, DermNet).
   - Format each item as `<li><a href="URL" target="_blank" rel="noopener nofollow">Authors/Org (Year). Title. Journal.</a></li>`.

**Links:**
- Use absolute https://suglow.com/... URLs, and only addresses that exist. The source of truth is https://suglow.com/llms.txt.
- Link 2-3 sibling articles as https://suglow.com/blog/<slug>.
- Outside the তথ্যসূত্র list, link only to suglow.com.
- Inside the list, allow only these hosts: pubmed.ncbi.nlm.nih.gov, pmc.ncbi.nlm.nih.gov, www.ncbi.nlm.nih.gov, doi.org, www.aad.org, www.bad.org.uk, dermnetnz.org, www.who.int, www.nhs.uk, my.clevelandclinic.org, www.mayoclinic.org, europepmc.org.

**Honesty:**
- Never invent prices, stock or a specific product's claims.
- Name brands the shop stocks only in general terms ("SKIN1004, Beauty of Joseon-এর মতো কোরিয়ান ব্র্যান্ডের সানস্ক্রিন").
- Do not promise a cure. Do not write fairness claims (no "ফর্সা"); say উজ্জ্বল or সমান স্কিন টোন instead.
