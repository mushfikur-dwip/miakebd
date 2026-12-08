# ডিপ্লয়: স্টকের বাইরে বিক্রি V2 (SOLD-BEYOND-STOCK-V2) — ২০২৬-১১-০১

ZIP: `suglow-SOLD-BEYOND-STOCK-V2-2026-11-01.zip` (পুরো কোডবেস)। নতুন বিল্ড: `app-BpUSZjL6.js`।

**আগের `suglow-SOLD-BEYOND-STOCK-2026-11-01.zip` দেবেন না** — এটা তার জায়গায় (ওটার নাম বদলে `.SUPERSEDED-do-not-deploy.zip` করা হয়েছে)। ওটার সব কাজ এতে আছে, সাথে নিচের "V2-তে যা মসৃণ হলো"।

বেস: `suglow-REVIEWS-2026-10-31.zip` (রিভিউ রিমাইন্ডার — এখনো ডিপ্লয় হয়নি) + শুধু এই ফিচারের ৫১টা ফাইল। REVIEWS বানানো হয়েছে লাইভ `suglow-ADMIN-AUDIT-2026-10-31.zip` (`app-BEe1nwJw.js`)-এর উপর। তাই:

- **শুধু এই zip দিলেই চলবে** — REVIEWS-এর সব কাজ এতেও আছে। নিচের কমান্ড আর চেকে দুটোরই ধাপ আছে।
- ছবির প্রাইভেসি নিয়ে আরেকটা সেশন এর উপর `suglow-PHOTO-PRIVACY-2026-11-01.zip` বানাচ্ছে। সেটা এলে **শুধু সেটাই দিন** — ওতে এটাও থাকবে।
- এর পরে পুরনো কোনো zip (POS-STOCK, POS-SPLIT-PAYMENT, ADMIN-AUDIT, STOCK-SCAN, REVIEWS, SOLD-BEYOND-STOCK) আর দেবেন না — দিলে নতুন কাজ মুছে যাবে।

টেস্ট (পরিষ্কার কপিতে, এই zip-এর কোড দিয়ে): PHPUnit ১১৬১/১১৬১ (১০,১৪৮ অ্যাসারশন), npm ২৭৫/২৭৫ — সব পাস। নতুন composer প্যাকেজ নেই।

মাইগ্রেশন দুটো (একটা কমান্ডেই দুটো চলবে):

- `2026_10_31_000002_add_review_reminder_to_orders` — REVIEWS-এর। REVIEWS আগে দিয়ে থাকলে আগেই চলে গেছে।
- `2026_10_31_100001_add_beyond_stock_to_stocks_table` — `stocks` টেবিলে `beyond_stock` কলাম (শুরুতে সব ০)।

পুরনো কোনো ডেটা বদলায় না। তবু আগে phpMyAdmin থেকে ডাটাবেস export করে নিন, তারপর `migrate --force`।

## কী বদলাল

**"স্টক শূন্য হতে পারবে না" সুইচ অন থাকলে**

- POS: যে প্রোডাক্ট এই ব্রাঞ্চে ০, তার টাইলে লাল "Stock Out"; চাপলে "<নাম>: Stock Out" দেখায়, কার্টে ওঠে না।
- POS-এর পপআপে + বাটন ব্রাঞ্চে যত আছে (কার্টে যা আছে বাদ দিয়ে) ততেই থামে, বেশি সংখ্যা টাইপ করলে নিজে থেকে সর্বোচ্চে নেমে আসে, আর লেখা থাকে "২টা কার্টে আছে"। কিছু বাকি না থাকলে Add to Cart বন্ধ থাকে।
- কার্টে + চাপলে বা বেশি সংখ্যা লিখলে মেসেজ: "<নাম>: স্টকে আছে মাত্র ৩টা" (একটাও না থাকলে "Stock Out"), আর লেখা সংখ্যা নিজে থেকে ৩-এ নেমে আসে।
- ওয়েবসাইট: স্টক ০ হলে "Stock out", কার্টে যোগ বা চেকআউট হবে না (আগের মতোই)।

**সুইচ অফ থাকলে**

- POS আর ওয়েবসাইট দুটোতেই স্টকের বেশি অর্ডার নেওয়া যাবে, স্টক মাইনাসে যাবে।
- POS টাইলে স্টক ০ হলে লাল "Stock Out" নয়, হালকা হলুদে "0" — মানে স্টকে লেখা নেই কিন্তু বিক্রি করা যাবে। পপআপে লেখা থাকে "স্টকে নেই, তবু বিক্রি করা যাবে"।
- ওয়েবসাইটের প্রোডাক্ট পেজে আসল সংখ্যা দেখায় ("Available: (3)"), শেলফে একটাও না থাকলে "Available to order"। কাস্টমার তবুও বেশি অর্ডার করতে পারবেন (সর্বোচ্চ সেটিংসের "non-purchase product maximum quantity" আর প্রোডাক্টের নিজের maximum purchase quantity পর্যন্ত)।
- এমন প্রতিটা অর্ডারে চিহ্ন থাকবে:
  - POS Orders আর Online Orders লিস্টে অর্ডার নম্বরের পাশে লাল **BEYOND STOCK** ব্যাজ।
  - অর্ডার পেজে স্ট্যাটাসের পাশে লাল "Units sold beyond stock: N", আর যে প্রোডাক্ট স্টকের বাইরে গেছে তার নিচে কয়টা।
  - অর্ডার বাতিল বা রিভার্স করলে ব্যাজ চলে যায় (মাল ফেরত গেছে)।
- নতুন রিপোর্ট: **Stock পেজ → লাল "Sold Beyond Stock" বাটন** — কোন প্রোডাক্ট, কয়টা স্টকের বাইরে, কয়টা অর্ডারে। মাস বদলানো যায়, ব্রাঞ্চ বাছা যায় (All Branch / Online / প্রতিটা ব্রাঞ্চ)। সারিতে চাপলে সেই অর্ডারগুলো আসে (আসা পর্যন্ত "Loading…"), প্রতিটায় চাপলে অর্ডার পেজ খোলে। যে প্রোডাক্টের স্টক গোনা হয় না তার পাশে ধূসর "Stock not counted" লেখা। (সাইডবারে আলাদা মেনু নেই — Stock Adjustment-এর মতোই Stock পেজ থেকে খোলে। Stock permission যার আছে সে দেখবে; ব্রাঞ্চ-সীমিত স্টাফ শুধু নিজের ব্রাঞ্চ আর অনলাইন।)

**আরও**

- যে প্রোডাক্টের স্টক গোনা হয় না (can purchasable = No): আগের মতোই কখনো আটকায় না, কিন্তু আপনার কথামতো এদের বিক্রিও রিপোর্টে আসবে। এদের স্টক কখনো লেখা হয় না, তাই প্রায় প্রতিটা বিক্রিই রিপোর্টে আসবে, আর সেই অর্ডারগুলোতে লাল ব্যাজও থাকবে — সুইচ অন থাকলেও। রিপোর্টে এরা "Stock not counted" দিয়ে আলাদা চেনা যায়।
- পুরনো অর্ডারে চিহ্ন বসানো হয়নি — রিপোর্ট শুরু হবে এই ডিপ্লয়ের পরের বিক্রি থেকে।
- ক্যাম্পেইনের প্রোডাক্ট কার্ডের বাগ ঠিক হয়েছে: আগে প্রতিটা ক্যাম্পেইন কার্ডে স্টক থাকলেও "Stock out" দেখাত; এখন আসল স্টক দেখাবে।
- Google-এর প্রোডাক্ট ডেটা আর ক্যাটালগ ফিড (Meta/Google) এখন পেজের নিয়মই মানে: সুইচ অফ থাকলে স্টক ০-এর প্রোডাক্টও সেখানে "in stock" যাবে, যাতে পেজ আর Google-এর তথ্য না মেলার জন্য Merchant Center প্রোডাক্ট বাতিল না করে। এমন প্রোডাক্টের "Is X in stock?" প্রশ্নের উত্তর হবে "Yes, you can order it now on suglow.com." — "ships within a day" প্রতিশ্রুতি থাকবে না।
- POS-এর পপআপ বন্ধ করে সাথে সাথে আরেকটা প্রোডাক্টে চাপলে নতুন পপআপ নিজে থেকে বন্ধ হয়ে যেত — ঠিক হয়েছে।

**REVIEWS-এর কাজ (এই zip-এ আছে)** — বিস্তারিত `DEPLOY-REVIEWS-2026-10-31.md`-এ (zip-এর ভেতরেই আছে): ডেলিভার হওয়া অর্ডারের পেজেই স্টার দিয়ে রিভিউ, ডেলিভারির ৩ দিন পর একবার রিমাইন্ডার SMS + ইমেইল (`/rate/...` এক-ট্যাপ লিংক, লগইন লাগে না), Settings → Notification Alert-এ "Review Reminder Message"।

## কমান্ড — এক লাইনে (SSH)

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-SOLD-BEYOND-STOCK-V2-2026-11-01.zip && rm suglow-SOLD-BEYOND-STOCK-V2-2026-11-01.zip && composer dump-autoload && php artisan optimize:clear && php artisan migrate --force && php artisan route:cache && php artisan view:cache ; php artisan up
```

## কমান্ড — একটা একটা করে

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-SOLD-BEYOND-STOCK-V2-2026-11-01.zip
rm suglow-SOLD-BEYOND-STOCK-V2-2026-11-01.zip
composer dump-autoload
php artisan optimize:clear
php artisan migrate --force
php artisan route:cache
php artisan view:cache
php artisan up
```

## ডিপ্লয়ের পর চেক

1. বিল্ড লাইভ কিনা:
   ```
   curl -s -A "Mozilla/5.0" https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
   ```
   `build/assets/app-BpUSZjL6.js` আসা উচিত। পুরনো নাম এলে zip ঠিকমতো unzip হয়নি।
2. রিপোর্টের API চালু কিনা:
   ```
   curl -s -o /dev/null -w "%{http_code}\n" -A "Mozilla/5.0" -H "Accept: application/json" https://suglow.com/api/admin/stock/sold-beyond-stock
   ```
   `401` আসা উচিত (আছে, লগইন লাগে)। `404` মানে রুট আসেনি।
3. দুটো মাইগ্রেশনই চলেছে কিনা:
   ```
   php artisan migrate:status | grep -E "beyond_stock|review_reminder"
   ```
   দুটো লাইনেই `Ran` থাকতে হবে।
4. REVIEWS-এর চেক (REVIEWS আগে দিয়ে থাকলে বাদ দিন):
   ```
   grep ^APP_URL .env
   php artisan reviews:remind --dry-run
   ```
   `APP_URL=https://suglow.com`, আর `Sent 0 review reminder(s), skipped 0.`
5. অ্যাডমিন → Stock: উপরে লাল **Sold Beyond Stock** বাটন। চাপলে November 2026 খুলবে, "No Data Found!" — এখনো কোনো বিক্রি চিহ্নিত হয়নি, এটাই ঠিক।
6. সুইচ অন অবস্থায় POS-এ এমন একটা প্রোডাক্টে চাপুন যার এই ব্রাঞ্চে স্টক ২-৩টা: পপআপে + বাটন সেখানেই থামবে। স্টক ০-এর (গোনা) প্রোডাক্টে চাপলে "<নাম>: Stock Out"।
7. সুইচ অফ করে স্টকের বাইরে প্রথম বিক্রি হলে: POS Orders-এ সেই অর্ডারে লাল BEYOND STOCK ব্যাজ, আর Stock → Sold Beyond Stock-এ প্রোডাক্টটা দেখা যাবে।

## জানা দরকার

- সুইচ অফ থাকলে ফিড আর Google-এ স্টক ০-এর প্রোডাক্টও "in stock" যায়, তাই সেগুলোর বিজ্ঞাপনও চলতে পারে।
- যে প্রোডাক্টের স্টক গোনা হয় না, ওয়েবসাইটে তার পাশে আগের মতোই "Available: (100)" দেখায় — এটা এই কাজে বদলানো হয়নি।
