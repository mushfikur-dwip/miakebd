# DEPLOY — কোরিয়ান + জাপানি কসমেটিকস: সব শব্দ/প্রশ্ন (RANGPUR-KOREAN-V2, 2026-10-30)

ZIP: `suglow-RANGPUR-KOREAN-V2-2026-10-30.zip` (পুরো কোডবেস)। নতুন বিল্ড: `app-DbsjXKgM.js`।
টেস্ট: PHPUnit ১০২৩/১০২৩ (৯,৫৪৭ অ্যাসারশন, ২টা স্কিপ BootApiTest-এর — এই PC-তে অন্য সেশনের Vite dev server চালু), npm ২১১/২১১ — সব পাস। নতুন composer প্যাকেজ নেই। **নতুন মাইগ্রেশন নেই** (সকালের RANGPUR-KOREAN রিলিজ
লাইভ হয়ে গেছে — `app-sYHVraH_.js`, `/korean-skincare` ১৮৩ প্রোডাক্ট, `/stores`, llms.txt সব ঠিক দেখেছি)।

## কেন ChatGPT দেখাচ্ছে, অন্যরা এখনো না

- **ChatGPT (search):** Bing-এর ইনডেক্স ব্যবহার করে। ডিপ্লয়ের পর `indexnow:submit --all` Bing-কে নতুন পেজগুলো
  এক ঘণ্টার মধ্যে দিয়ে দিয়েছে — তাই Suglow প্রথমে।
- **Gemini / Google AI Overview:** Google-এর ইনডেক্স + Google Maps (Business Profile)। Google এখনো আজকের
  নতুন পেজ ক্রল করেনি — এটা দিনে/সপ্তাহে হয়, মিনিটে না। দ্রুত করার একমাত্র উপায়: **Google Search Console →
  URL Inspection → "Request indexing"** — এই ৪টা URL আলাদা আলাদা করে: `https://suglow.com/`,
  `https://suglow.com/korean-skincare`, `https://suglow.com/japanese-skincare`, `https://suglow.com/stores`
  (সাধারণত ১-৩ দিনে ইনডেক্স হয়)। আর "in Rangpur" প্রশ্নে Gemini Maps দেখে — **Google Business Profile**
  ছাড়া রংপুরের তালিকায় ঢোকা কঠিন (নিচে)।
- **Claude / Perplexity:** নিজেদের ক্রলার (robots.txt-এ অনুমতি আছে) + Brave/Bing। কয়েক দিন থেকে কয়েক
  সপ্তাহ লাগে; সাবমিট করার কোনো বোতাম নেই। সাইটম্যাপ + ফুটার লিংক + বাইরের উল্লেখ (রিভিউ, Facebook, ব্লগ)
  এগুলোই পথ।
- "List"-এ প্রতিযোগীরা থাকে কারণ ওয়েবে তাদের নামে অনেক লেখা আছে ("top 10 Korean skincare shops in
  Bangladesh" ধরনের ব্লগ)। এরকম তালিকায় Suglow-কে ঢোকাতে রংপুরের লোকাল ব্লগার/পত্রিকা/Facebook গ্রুপে দোকান
  দুটো নিয়ে লেখা চাই — কোড দিয়ে হয় না।

## এই রিলিজে কী বদলেছে

1. **কোরিয়ান/জাপানি পেজে সব নাম-শব্দ:** `/korean-skincare` এখন "Authentic Korean Skincare & Cosmetics
   Price in Bangladesh | Suglow", H1 "Korean Skincare & Cosmetics Price in Bangladesh", আর একটা অনুচ্ছেদ
   "Also called K-beauty, Korean cosmetics, Korean beauty products and Korean makeup: this page is the complete
   list…"। `/japanese-skincare`-এ "J-beauty, Japanese cosmetics, Japanese beauty products"।
2. **ঠিক সেই প্রশ্নগুলো FAQ-তে (markup + পেজে):** "Which is the best Korean skincare shop in Bangladesh?" (উত্তর:
   ১৮৩ প্রোডাক্ট, ২২ ব্র্যান্ড, ডাইরেক্ট ইমপোর্ট, রংপুরে দুই দোকান, সারা দেশে COD) আর "Where is the best place to
   buy Korean cosmetics in Rangpur?" (দুই আউটলেটের ঠিকানা + ব্র্যান্ড)। জাপানি পেজে একই প্রশ্ন জাপানের জন্য।
3. **হোমপেজ:** description-এ "Authentic Korean & Japanese cosmetics in Bangladesh, two outlets in Rangpur…";
   "Korean skincare and cosmetics (K-beauty) at Suglow" আর "Japanese skincare and cosmetics (J-beauty) at
   Suglow" সেকশন (ব্র্যান্ড লিংকসহ); নতুন FAQ "Does Suglow sell Japanese skincare and cosmetics (J-beauty)?"
   (জাপানি প্রোডাক্ট থাকলেই দেখায়); কিওয়ার্ডে k-beauty/j-beauty/korean beauty products/korean makeup/best
   korean cosmetics shop in rangpur।
4. **`/stores`:** "Japanese skincare brands in our Rangpur stores" তালিকা + FAQ "Do the Suglow stores in Rangpur
   sell Japanese skincare?" (জাপানি স্টক থাকলে)।
5. **llms.txt:** "## Japanese skincare (J-beauty)" সেকশন, "Which is the best Korean skincare shop in Bangladesh?"
   আর "Where can I buy Japanese cosmetics in Bangladesh?" প্রশ্ন।

## ডিপ্লয় (SSH) — এক লাইনে

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-RANGPUR-KOREAN-V2-2026-10-30.zip && rm suglow-RANGPUR-KOREAN-V2-2026-10-30.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up ; php artisan seo:llms && php artisan sitemap:generate && php artisan indexnow:submit --all
```

## ডিপ্লয় (SSH) — এক এক করে

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-RANGPUR-KOREAN-V2-2026-10-30.zip
rm suglow-RANGPUR-KOREAN-V2-2026-10-30.zip
composer dump-autoload
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan up
php artisan seo:llms
php artisan sitemap:generate
php artisan indexnow:submit --all
```

(`migrate` লাগবে না; `seo:generate` লাগবে না — কলাম আগেই ভরা।)

## ডিপ্লয়ের পর চেক

```
curl -s -A "Mozilla/5.0" https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
```
`app-DbsjXKgM.js` আসা উচিত।

```
curl -s -A "Mozilla/5.0" https://suglow.com/korean-skincare | grep -o '<title>[^<]*'
```
"Authentic Korean Skincare &amp; Cosmetics Price in Bangladesh | Suglow" আসা উচিত।

```
curl -s -A "Mozilla/5.0" https://suglow.com/korean-skincare | grep -c "best Korean skincare shop in Bangladesh"
```
2 (বা তার বেশি) আসা উচিত — প্রশ্নটা পেজে আর markup-এ।

```
curl -s -A "Mozilla/5.0" https://suglow.com/llms.txt | grep -c "Japanese skincare (J-beauty)"
```
1 আসা উচিত (0 = `seo:llms` চলেনি, বা জাপানি প্রোডাক্ট নেই)।

## আপনার করার কাজ — অগ্রাধিকার ক্রমে

1. **Google Search Console → URL Inspection → Request indexing** চারটা URL-এর জন্য (উপরে)। এটা আজই করুন —
   Gemini-র জন্য এটাই সবচেয়ে দ্রুত কাজ।
2. **Google Business Profile দুটো** (business.google.com): "Suglow", ক্যাটাগরি "Cosmetics store", ওয়েবসাইট
   `https://suglow.com/stores`, সাইটের মতো ঠিকানা, ফোন 01709786330, আসল খোলার সময়, দোকানের ছবি।
3. **Admin → Brands-এ নাম ঠিক করুন** (AI উত্তরে ব্র্যান্ডের নাম যেমন লেখা তেমনই পড়ে): `medicube` → Medicube,
   `beauty of joseon` → Beauty of Joseon, `skin aqua` → Skin Aqua, `Cosrx` → COSRX, `PURITO` ঠিক আছে; আর
   **`centella` ব্র্যান্ড-রো-তে SKIN1004-এর প্রোডাক্ট আছে** — ওগুলোকে SKIN1004 ব্র্যান্ডে সরান বা ব্র্যান্ডটার নাম
   SKIN1004 করুন। নাম বদলানো এখন নিরাপদ (পুরনো লিংক 301 হয়)। বদলের পর `php artisan seo:llms` একবার।
4. **রিভিউ + Facebook About + Bing Places** (আগের নোটে বিস্তারিত)। **খোলার সময়** জানালে schema-তে বসাব।
5. ২-৩ সপ্তাহ পর Gemini/Claude/Perplexity-তে আবার জিজ্ঞেস করুন। তার আগে বদল আশা করবেন না — ইনডেক্স হওয়ার
   সময় লাগে, কোড দিয়ে সেটা কমানো যায় না।
