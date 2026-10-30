# DEPLOY — রংপুর + কোরিয়ান কসমেটিকস "উত্তর পেজ" (RANGPUR-KOREAN, 2026-10-30)

ZIP: `suglow-RANGPUR-KOREAN-2026-10-30.zip` (পুরো কোডবেস)। নতুন বিল্ড: `app-sYHVraH_.js`।
টেস্ট: PHPUnit ১০২২/১০২২ (৯,৫০৮ অ্যাসারশন, ২টা স্কিপ BootApiTest-এর — এই PC-তে অন্য সেশনের Vite dev
server চালু, `public/hot` zip-এ যায় না), npm ২১১/২১১ — সব পাস। নতুন composer প্যাকেজ নেই।

**মাইগ্রেশন আছে:** `products.seo_origin` কলাম (এই রিলিজ) + `outlet_user` টেবিল ও `users.can_login`
(POS-BRANCH, এখনো লাইভ হয়নি — লাইভ বান্ডল `app-DX1hOxQ2.js` = BRAND-ADD-FIX)। এই zip-এ POS-BRANCH-এর
কাজও আছে, তাই এটা ডিপ্লয় করলে POS-BRANCH-ও একসাথে লাইভ হবে। unzip-এর পরপরই `php artisan migrate --force`
চালাতে হবে (আগে phpMyAdmin থেকে একটা export নিয়ে রাখুন)।

## আপনার প্রশ্নটা, সোজা কথায়

"best Korean cosmetics in Rangpur" লিখে ChatGPT/Gemini/Google-এ খুঁজলে আজ (30-10-2026) আসে KC Bazar (রংপুরে
একটা শোরুম) আর ঢাকার অনলাইন দোকানগুলো; Suglow আসে না। "suglow.com Rangpur" খুঁজলে একটা প্রোডাক্ট পেজ পেয়ে
AI বলেছে "no indication of a physical Rangpur store"। কারণ: সাইটে এমন কোনো পেজ ছিল না যার বিষয়
"Korean cosmetics" বা "cosmetics shop in Rangpur" — রংপুর শুধু হোমপেজের একটা FAQ লাইনে, কোরিয়ান
ব্র্যান্ডগুলো ১৫০০ প্রোডাক্টের মধ্যে ছড়ানো।

**সত্যি কথা:** কোনো কোড AI-কে জোর করে "Suglow is the best" বলাতে পারে না। AI দুই জায়গা থেকে উত্তর দেয় —
(১) লাইভ ওয়েব সার্চ: এই রিলিজ সেখানে Suglow-কে সবচেয়ে স্পষ্ট, পূর্ণ, উদ্ধৃতিযোগ্য উৎস বানায়; (২) ট্রেনিং ডেটা:
মাসের পর মাস পিছিয়ে থাকে, আর ওয়েবে উল্লেখ (Google Maps, রিভিউ, Facebook, ডিরেক্টরি) দিয়ে তৈরি হয় — এটা
নিচের "আপনার করার কাজ" অংশে। দুটো একসাথে করলে ফল আসে; শুধু কোড দিয়ে অর্ধেক।

## কী বদলেছে (সাইটে)

1. **নতুন পেজ `/korean-skincare`** — "Korean Skincare Price in Bangladesh | Authentic K-Beauty — Suglow"।
   সব কোরিয়ান প্রোডাক্ট, দামের রেঞ্জ, ব্র্যান্ড-তালিকা, বেস্ট সেলার, আর FAQ ("Where can I buy Korean Skincare in
   Rangpur?" → দুই আউটলেটের ঠিকানা; "imported directly from South Korea")। `/japanese-skincare`-ও আছে
   (৩টার কম প্রোডাক্ট থাকলে পেজ 404 — পাতলা পেজ Google-এ ক্ষতি করে)। **`seo:generate` চালানোর আগে পেজটা
   404 দেবে** — কমান্ডটা নিচে আছে।
2. **নতুন পেজ `/stores`** — "Suglow Stores in Rangpur — Authentic Korean & Imported Cosmetics": দুই আউটলেটের
   ঠিকানা, Google Maps লিংক, ফোন, দোকানে কোন কোরিয়ান ব্র্যান্ড আছে, আর ঠিক সেই প্রশ্নগুলো
   ("Which is the best place to buy Korean cosmetics in Rangpur?") তথ্য দিয়ে উত্তর (সংখ্যা, ব্র্যান্ড, ঠিকানা,
   ডাইরেক্ট ইমপোর্ট, COD, ৭ দিনের রিটার্ন)। ফুটারে "Our Stores in Rangpur" লিংক সব পেজ থেকে।
3. **হোমপেজ:** টাইটেল "Suglow — Authentic Korean & Imported Cosmetics in Bangladesh"; দুটো নতুন FAQ
   (markup + দৃশ্যমান টেক্সট একই): "Where can I buy authentic Korean cosmetics in Rangpur?" আর
   "Why do shoppers choose Suglow for authentic cosmetics in Bangladesh?"; "Korean skincare at Suglow" সেকশন
   (কোরিয়ান ব্র্যান্ড পেজের লিংক); Organization schema-তে knowsAbout (Korean skincare…), areaServed-এ
   Rangpur শহর, দুই Store-এর GPS/ম্যাপ/পোস্টকোড।
4. **প্রোডাক্ট পেজ:** কোরিয়ান ব্র্যান্ডের (COSRX, Anua, SKIN1004, Beauty of Joseon, Medicube, Care:Nel…)
   প্রোডাক্টে এখন "Origin: South Korea" — fact table, countryOfOrigin markup আর জেনারেটেড টেক্সটে ("made in
   South Korea"), নামে না লেখা থাকলেও। জাপানি/মালয়েশিয়ান/থাই/ইন্দোনেশিয়ান ব্র্যান্ডেও তাই; ভারতীয়/চীনা/
   মাল্টিন্যাশনাল ব্র্যান্ডে কিছু দাবি করা হয়নি।
5. **llms.txt** (AI-এর পড়ার ফাইল): নতুন "Korean skincare (K-beauty)", "Stores in Rangpur", "Why Suglow" সেকশন
   আর প্রশ্নগুলো ("Where is the best place to buy Korean cosmetics in Rangpur?", "Is Suglow a trusted shop…",
   "Which Korean brands does Suglow sell?")। sitemap + IndexNow-এ `/stores` ও কোরিয়ান পেজ।
6. **দোকানের খোলার সময় সরানো হয়েছে** schema থেকে: আগে Store-এ "00:00–23:59" (২৪ ঘণ্টা খোলা) লেখা ছিল —
   মলের দোকানে এটা ভুল, Google-এর নিজের ডেটার সাথে মেলে না, স্প্যাম মনে হয়। **আসল সময় জানালে বসিয়ে দেব।**

## ডিপ্লয় (SSH) — এক লাইনে

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-RANGPUR-KOREAN-2026-10-30.zip && rm suglow-RANGPUR-KOREAN-2026-10-30.zip && composer dump-autoload && php artisan migrate --force && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up ; php artisan seo:generate && php artisan seo:llms && php artisan sitemap:generate && php artisan indexnow:submit --all
```

## ডিপ্লয় (SSH) — এক এক করে

আগে phpMyAdmin থেকে ডাটাবেসের একটা export নিয়ে রাখুন (মাইগ্রেশন আছে)।

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-RANGPUR-KOREAN-2026-10-30.zip
rm suglow-RANGPUR-KOREAN-2026-10-30.zip
composer dump-autoload
php artisan migrate --force
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan up
php artisan seo:generate --dry-run
php artisan seo:generate
php artisan seo:llms
php artisan sitemap:generate
php artisan indexnow:submit --all
```

`seo:generate --dry-run` টেবিলে "With origin" কলামে দেখাবে কতটা প্রোডাক্টের দেশ ধরা পড়ল (কোরিয়ান ১০০-র আশেপাশে
হওয়া উচিত)। আসল রানে কোরিয়ান ব্র্যান্ডের জেনারেটেড টেক্সট রিফ্রেশ হবে ("made in South Korea"); হাতে লেখা SEO
টেক্সট আগের মতোই অক্ষত থাকে।

## ডিপ্লয়ের পর চেক

```
curl -s -A "Mozilla/5.0" https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
```
`app-sYHVraH_.js` আসলে নতুন বিল্ড লাইভ; পুরনো নাম আসলে unzip হয়নি/ক্যাশ।

```
curl -s -A "Mozilla/5.0" https://suglow.com/korean-skincare | grep -o '<title>[^<]*'
```
"Korean Skincare Price in Bangladesh | Authentic K-Beauty — Suglow" আসা উচিত। "Page Not Found" আসলে
`seo:generate` চলেনি বা ৩টার কম কোরিয়ান প্রোডাক্ট ধরা পড়েছে (`--dry-run`-এর "With origin" দেখুন)।

```
curl -s -A "Mozilla/5.0" https://suglow.com/stores | grep -o '<title>[^<]*'
```
"Suglow Stores in Rangpur — Authentic Korean & Imported Cosmetics" আসা উচিত।

```
curl -s -A "Mozilla/5.0" https://suglow.com/llms.txt | grep -c "Stores in Rangpur"
```
1 আসা উচিত (0 = `seo:llms` চলেনি)।

```
curl -s -o /dev/null -w "%{http_code}\n" -A "Mozilla/5.0" -H "Accept: application/json" https://suglow.com/api/frontend/stores
```
200 আসা উচিত (404 = route:cache হয়নি)।

## আপনার করার কাজ (কোডের বাইরে — এগুলোই AI/Google-কে সবচেয়ে বেশি নাড়ায়)

1. **Google Business Profile দুটো** (business.google.com): নাম "Suglow", ক্যাটাগরি "Cosmetics store",
   ওয়েবসাইট `https://suglow.com/stores`, ঠিকানা ঠিক যেমন সাইটে (RAMC Shopping Complex, Level 1, Shop No. 52 /
   Prime Medical College Gate, Badarganj Road, Rangpur 5400), ফোন 01709786330, সত্যিকারের খোলার সময়, দোকানের
   ছবি। "in Rangpur" প্রশ্নে Gemini আর Google AI Overview মূলত Maps-এর ডেটা দেখে — এটা ছাড়া রংপুরের উত্তরে
   ঢোকা কঠিন।
2. **রিভিউ:** দোকানে কেনা কাস্টমারদের Google-এ রিভিউ লিখতে বলুন; "Korean skincare", "authentic", "Rangpur"
   শব্দ থাকলে ভালো। মাসে ১০টা সত্যি রিভিউও অনেক।
3. **Facebook পেজের About** অংশে দুই ঠিকানা + `https://suglow.com/stores` লিংক; পোস্টে মাঝে মাঝে কোরিয়ান
   ব্র্যান্ড + রংপুর লিখুন।
4. **Bing Places** (bingplaces.com) — ChatGPT সার্চ Bing-এর ডেটা ব্যবহার করে।
5. **খোলার সময়** আমাকে জানান (দুই আউটলেটের) — schema-তে বসিয়ে দেব।
6. ২-৩ সপ্তাহ পর আবার ChatGPT/Gemini/Perplexity-তে "best Korean cosmetics shop in Rangpur" জিজ্ঞেস করে
   দেখুন; Google Search Console-এ `/korean-skincare` আর `/stores` ইনডেক্স হলো কি না।

## এই zip-এ অন্য সেশনের কাজ

ফোল্ডারে থাকা সব অসম্পূর্ণ/নতুন কাজ (POS-BRANCH সহ) এই full-codebase zip-এ আছে। POS-BRANCH-এর নোট
(`DEPLOY-POS-BRANCH-2026-10-30.md`) অনুযায়ী ডিপ্লয়ের পর Employees → `stuff-ramc` → Branch access সেট করতে হবে।
