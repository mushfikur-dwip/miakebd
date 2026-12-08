> **SUPERSEDED — এটা দেবেন না।** এর জায়গায় `suglow-SOLD-BEYOND-STOCK-V2-2026-11-01.zip` আর `DEPLOY-SOLD-BEYOND-STOCK-V2-2026-11-01.md`।

# ডিপ্লয়: স্টকের বাইরে বিক্রি (SOLD-BEYOND-STOCK) — ২০২৬-১১-০১

ZIP: `suglow-SOLD-BEYOND-STOCK-2026-11-01.zip` (পুরো কোডবেস)। নতুন বিল্ড: `app-BPsOxSeE.js`।

বেস: `suglow-REVIEWS-2026-10-31.zip` (রিভিউ রিমাইন্ডার — এখনো ডিপ্লয় হয়নি) + শুধু এই ফিচারের ৪৬টা ফাইল। REVIEWS নিজে বানানো হয়েছে লাইভ `suglow-ADMIN-AUDIT-2026-10-31.zip` (`app-BEe1nwJw.js`)-এর উপর। তাই:

- **শুধু এই zip দিলেই চলবে** — এর ভেতরে REVIEWS-এর সব কাজও আছে। নিচের কমান্ড আর চেকে দুটোরই ধাপ আছে।
- চাইলে আগে REVIEWS, তারপর এটা — ফল একই।
- এর পরে পুরনো কোনো zip (POS-STOCK, POS-SPLIT-PAYMENT, ADMIN-AUDIT, STOCK-SCAN, REVIEWS) আর দেবেন না — দিলে এই ফিচার মুছে যাবে।

টেস্ট (পরিষ্কার কপিতে, এই zip-এর কোড দিয়ে): PHPUnit ১১৫৫/১১৫৫ (১০,১২৬ অ্যাসারশন), npm ২৬০/২৬০ — সব পাস। নতুন composer প্যাকেজ নেই।

মাইগ্রেশন দুটো (একটা কমান্ডেই দুটো চলবে):

- `2026_10_31_000002_add_review_reminder_to_orders` — REVIEWS-এর (`orders`-এ `delivered_at`, `review_reminder_sent_at`; Notification Alert-এ "Review Reminder Message")। REVIEWS আগে দিয়ে থাকলে এটা আগেই চলে গেছে।
- `2026_10_31_100001_add_beyond_stock_to_stocks_table` — `stocks` টেবিলে `beyond_stock` কলাম (শুরুতে সব ০)।

পুরনো কোনো ডেটা বদলায় না। তবু আগে phpMyAdmin থেকে ডাটাবেস export করে নিন, তারপর `migrate --force`।

## কী বদলাল

**"স্টক শূন্য হতে পারবে না" সুইচ অন থাকলে**

- POS: যে প্রোডাক্ট এই ব্রাঞ্চে ০, তার টাইলে চাপলে "<প্রোডাক্ট>: Stock Out" দেখাবে, কার্টে উঠবে না। ব্রাঞ্চে যত আছে তার বেশি দিতে চাইলেও (+ বাটন, সংখ্যা টাইপ, বারকোড) একই মেসেজ — চেকআউটের আগেই থামে।
- ওয়েবসাইট: স্টক ০ হলে "Stock out", কার্টে যোগ বা চেকআউট হবে না (আগের মতোই)।

**সুইচ অফ থাকলে**

- POS আর ওয়েবসাইট দুটোতেই স্টকের বেশি অর্ডার নেওয়া যাবে, স্টক মাইনাসে যাবে।
- এমন প্রতিটা অর্ডারে চিহ্ন থাকবে:
  - POS Orders আর Online Orders লিস্টে অর্ডার নম্বরের পাশে লাল **BEYOND STOCK** ব্যাজ।
  - অর্ডার পেজে স্ট্যাটাসের পাশে লাল "Sold beyond stock: N units", আর যে প্রোডাক্ট স্টকের বাইরে গেছে তার নিচে কয়টা।
- নতুন রিপোর্ট: **Stock পেজ → লাল "Sold Beyond Stock" বাটন** — কোন প্রোডাক্ট, কয়টা স্টকের বাইরে, কয়টা অর্ডারে। মাস বদলানো যায়, ব্রাঞ্চ বাছা যায় (All Branch / Online / প্রতিটা ব্রাঞ্চ)। কোনো সারিতে চাপলে সেই অর্ডারগুলো দেখায়, প্রতিটায় চাপলে অর্ডার পেজ খোলে। (সাইডবারে আলাদা মেনু নেই — Stock Adjustment-এর মতোই Stock পেজ থেকে খোলে। Stock permission যার আছে সে দেখবে; ব্রাঞ্চ-সীমিত স্টাফ শুধু নিজের ব্রাঞ্চ আর অনলাইন।)
- ওয়েবসাইটে স্টক ০ হলেও প্রোডাক্ট "in stock" দেখাবে — সর্বোচ্চ সেটিংসের "non-purchase product maximum quantity" (স্টক না-গোনা প্রোডাক্টে যে সংখ্যা দেখায়) আর প্রোডাক্টের নিজের maximum purchase quantity পর্যন্ত কেনা যাবে।

**আরও**

- যে প্রোডাক্টের স্টক গোনা হয় না (can purchasable = No): আগের মতোই কখনো আটকায় না, কিন্তু আপনার কথামতো এদের বিক্রিও রিপোর্টে আসবে। এদের স্টক কখনো লেখা হয় না, তাই প্রায় প্রতিটা বিক্রিই রিপোর্টে আসবে, আর সেই অর্ডারগুলোতে লাল ব্যাজও থাকবে — সুইচ অন থাকলেও।
- বাতিল / রিভার্স করা বিক্রি রিপোর্টে গোনা হয় না।
- পুরনো অর্ডারে চিহ্ন বসানো হয়নি — রিপোর্ট শুরু হবে এই ডিপ্লয়ের পরের বিক্রি থেকে।
- ক্যাম্পেইনের প্রোডাক্ট কার্ডের বাগ ঠিক হয়েছে: আগে প্রতিটা ক্যাম্পেইন কার্ডে স্টক থাকলেও "Stock out" দেখাত; এখন আসল স্টক দেখাবে।
- Google-এর প্রোডাক্ট ডেটা আর ক্যাটালগ ফিড (Meta/Google) এখন পেজের নিয়মই মানে: সুইচ অফ থাকলে স্টক ০-এর প্রোডাক্টও সেখানে "in stock" যাবে, যাতে পেজ আর Google-এর তথ্য না মেলার জন্য Merchant Center প্রোডাক্ট বাতিল না করে। পরের দৈনিক SEO রানে প্রোডাক্টের "Is X in stock?" প্রশ্নের উত্তরও "Yes… ships within a day" হবে।
- POS-এর প্রোডাক্ট পপআপে এখন ব্রাঞ্চের আসল স্টক দেখায়, প্রোডাক্টে "show stock out" চালু থাকলেও (ওটা শুধু ওয়েবসাইটের সেটিং)।

**REVIEWS-এর কাজ (এই zip-এ আছে)** — বিস্তারিত `DEPLOY-REVIEWS-2026-10-31.md`-এ (zip-এর ভেতরেই আছে): ডেলিভার হওয়া অর্ডারের পেজেই স্টার দিয়ে রিভিউ, ডেলিভারির ৩ দিন পর একবার রিমাইন্ডার SMS + ইমেইল (`/rate/...` এক-ট্যাপ লিংক, লগইন লাগে না), Settings → Notification Alert-এ "Review Reminder Message"।

## কমান্ড — এক লাইনে (SSH)

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-SOLD-BEYOND-STOCK-2026-11-01.zip && rm suglow-SOLD-BEYOND-STOCK-2026-11-01.zip && composer dump-autoload && php artisan optimize:clear && php artisan migrate --force && php artisan route:cache && php artisan view:cache ; php artisan up
```

## কমান্ড — একটা একটা করে

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-SOLD-BEYOND-STOCK-2026-11-01.zip
rm suglow-SOLD-BEYOND-STOCK-2026-11-01.zip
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
   `build/assets/app-BPsOxSeE.js` আসা উচিত। পুরনো নাম এলে zip ঠিকমতো unzip হয়নি।
2. দুটো মাইগ্রেশনই চলেছে কিনা:
   ```
   php artisan migrate:status | grep -E "beyond_stock|review_reminder"
   ```
   দুটো লাইনেই `Ran` থাকতে হবে।
3. রিপোর্টের API আছে কিনা:
   ```
   php artisan route:list --path=sold-beyond-stock
   ```
   দুটো রুট দেখাবে: `api/admin/stock/sold-beyond-stock` আর `.../orders`।
4. REVIEWS-এর চেক (REVIEWS আগে দিয়ে থাকলে বাদ দিন):
   ```
   grep ^APP_URL .env
   php artisan reviews:remind --dry-run
   ```
   `APP_URL=https://suglow.com`, আর `Sent 0 review reminder(s), skipped 0.`
5. অ্যাডমিন → Stock: উপরে লাল **Sold Beyond Stock** বাটন। চাপলে November 2026 খুলবে, "No data found" — এখনো কোনো বিক্রি চিহ্নিত হয়নি, এটাই ঠিক।
6. সুইচ অন অবস্থায় (Stock পেজে "Stock Cannot Be Zero: On") POS-এ এমন একটা প্রোডাক্টে চাপুন যার এই ব্রাঞ্চে স্টক ০ → "<নাম>: Stock Out" দেখাবে, কার্টে উঠবে না।
7. সুইচ অফ করে স্টকের বাইরে প্রথম বিক্রি হলে: POS Orders-এ সেই অর্ডারে লাল BEYOND STOCK ব্যাজ, আর Stock → Sold Beyond Stock-এ প্রোডাক্টটা দেখা যাবে।

## জানা দরকার

- বাতিল বা রিভার্স করা বিক্রির লাল ব্যাজ অর্ডার লিস্ট / পেজে থেকে যায় (রিপোর্টে গোনা হয় না)। চাইলে পরে সরানো যাবে।
- সুইচ অফ থাকলে ফিড আর Google-এ স্টক ০-এর প্রোডাক্টও "in stock" যায়, তাই সেগুলোর বিজ্ঞাপনও চলতে পারে।
