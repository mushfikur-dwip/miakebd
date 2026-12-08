# DEPLOY — ফোনে সাইট আগে দেখা যাবে (FIRST-PAINT, 2026-10-21)

ZIP: `suglow-FIRST-PAINT-2026-10-21.zip` (পুরো কোডবেস)। ডাটাবেস মাইগ্রেশন নেই, নতুন composer প্যাকেজ নেই
(সার্ভারের `vendor/` যেমন আছে তেমনই চলবে)। নতুন বিল্ড: `app-BbJt0EU-.js`।

## কী বদলেছে

ফেসবুক/টিকটক অ্যাড থেকে আসা ক্রেতা বেশিরভাগ ফোনে, ধীর 4G-তে। আগে সাইট কিছু দেখানোর আগে প্রায় ৩৩০ KB
জাভাস্ক্রিপ্ট নামাতে হতো। এখন ২১৪–২৪০ KB।

1. অ্যাডমিনের তারিখ-পিকার আর Vue-র টেমপ্লেট কম্পাইলার ভুল করে প্রতিটি ক্রেতার ফোনে নামছিল, এখন আর নামে না।
2. ছবি জুম, কনফার্ম ডায়ালগ (sweetalert), অ্যাডমিনের সিলেক্ট বক্স, রিভিউ স্টার: যে পেজে দরকার শুধু সেখানেই লোড হয়।
3. প্রোডাক্ট/ক্যাটাগরি/ব্র্যান্ড পেজে হেডার-ফুটার এখন সাথে সাথে দেখায়। আগে পেজের নিজের ফাইল আসা পর্যন্ত স্ক্রিন সাদা থাকত।
4. প্রোডাক্ট পেজে প্রোডাক্টের ডাটা আর পেজের ফাইল HTML-এর সাথেই আসে। ছবি দেখাতে আর একটা বাড়তি API কলের অপেক্ষা নেই।
   শুধু লগইন-ছাড়া ভিজিটরের জন্য (অ্যাড ক্লিক)। লগইন করা ক্রেতা আগের মতোই সার্ভার থেকে নেন (উইশলিস্ট ঠিক থাকে)।

## মাপা ফলাফল (ধীর 4G ফোন: 1.6 Mbps, 150 ms, CPU x4; ৫ বারের মিডিয়ান; লাইভ সাইট বনাম নতুন বিল্ড)

| পেজ | প্রথম কিছু দেখা (FCP) | মূল ছবি/লেখা (LCP) | লেআউট নড়া (CLS) |
|---|---|---|---|
| হোম `/` | 3.21s → **2.55s** | 3.38s → **2.55s** | 0.046 → 0.045 |
| প্রোডাক্ট (২৬ KB ছবি) | 3.62s → **2.60s** | 4.10s → **3.25s** | 0.018 → 0.017 |
| প্রোডাক্ট (৬৭ KB ছবি) | 3.78s → **2.74s** | 4.28s → **3.34s** | 0.019 → 0.023 |
| ব্র্যান্ড `/brand/cerave` | 3.47s → **2.34s** | 3.78s → **2.86s** | 0.001 → 0 |

## ডিপ্লয় (SSH) — এক লাইনে

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-FIRST-PAINT-2026-10-21.zip && rm suglow-FIRST-PAINT-2026-10-21.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up
```

## ডিপ্লয় (SSH) — এক এক করে

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-FIRST-PAINT-2026-10-21.zip
rm suglow-FIRST-PAINT-2026-10-21.zip
composer dump-autoload
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan up
```

## ডিপ্লয়ের পর চেক

```
curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
```
`build/assets/app-BbJt0EU-.js` এলে নতুন বিল্ড লাইভ। `app-BgaI3_qW.js` এলে unzip হয়নি।

```
curl -s https://suglow.com/product/skino-miracle-anti-acne-cleansing-foam100ml | grep -c "__BOOT_API__"
```
`1` এলে প্রোডাক্ট ডাটা HTML-এ আসছে। `0` এলে `php artisan view:cache` আবার চালান।

```
curl -s https://suglow.com/product/skino-miracle-anti-acne-cleansing-foam100ml | grep -o 'modulepreload" href="[^"]*ProductDetailsComponent[^"]*"'
```
একটা লাইন এলে প্রোডাক্ট পেজের ফাইল আগে থেকে নামছে।

তারপর ফোনে suglow.com, একটা প্রোডাক্ট পেজ আর একটা ব্র্যান্ড পেজ খুলে দেখুন। অ্যাডমিনে একটা লিস্ট থেকে
Delete চাপলে "Are you sure?" ডায়ালগ আসে কিনা, আর কোনো ড্রপডাউন (যেমন Products → Category) খোলে কিনা দেখুন।
এই দুটো এখন প্রথমবার ব্যবহারের সময় লোড হয়।
