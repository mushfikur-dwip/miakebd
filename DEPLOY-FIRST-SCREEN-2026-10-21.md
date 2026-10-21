# DEPLOY — হোমের ব্যানার আর প্রোডাক্টের ছবি আরও আগে (FIRST-SCREEN, 2026-10-21)

ZIP: `suglow-FIRST-SCREEN-2026-10-21.zip` (পুরো কোডবেস)। ডাটাবেস মাইগ্রেশন নেই, নতুন composer প্যাকেজ নেই।
নতুন বিল্ড: `app-ZK-XFdZN.js`।

**শুধু এই জিপটাই আপলোড করুন।** এতে আগের `suglow-FIRST-PAINT-2026-10-21.zip` আর
`suglow-QUICK-UPDATE-2026-10-21.zip`-এর সব কিছু আছে, দুটোর কোনোটাই এখনো লাইভ হয়নি।

## কী বদলেছে

1. হোমের বড় ব্যানার (স্লাইডার) আর প্রোডাক্ট পেজের ছবির গ্যালারি আগে ছবিটা দেখায়, তারপর স্লাইডার চালু হয়।
   আগে স্লাইডার নিজের মাপ নিতে নিতে ধীর ফোনে ছবি দেখাতে দেরি হতো। দেখতে আর কাজে কিছু বদলায়নি:
   অটো-স্লাইড, তীর, ডট, থাম্বনেইলে ক্লিক সব আগের মতো।
2. হোমের ব্যানারের ডাটা এখন HTML-এর সাথেই আসে, আলাদা API কলের অপেক্ষা নেই (প্রোডাক্ট পেজে আগের রিলিজেই করা হয়েছিল)।
3. আগের FIRST-PAINT রিলিজের সব কিছু: জাভাস্ক্রিপ্ট ৩৩০ KB থেকে ২১৪–২৪০ KB, হেডার-ফুটার সাথে সাথে দেখানো,
   প্রোডাক্ট ডাটা HTML-এ।

## মাপা ফলাফল (ধীর 4G ফোন: 1.6 Mbps, 150 ms, CPU x4; ৭ বারের মিডিয়ান; এখনকার লাইভ সাইট বনাম এই জিপ)

| পেজ | প্রথম কিছু দেখা (FCP) | মূল ছবি/লেখা (LCP) | লেআউট নড়া (CLS) |
|---|---|---|---|
| হোম `/` | 3.04s → **2.41s** | 3.22s → **2.41s** | 0.045 → 0.045 |
| প্রোডাক্ট (২৬ KB ছবি) | 3.35s → **2.48s** | 3.69s → **2.90s** | 0.018 → 0.018 |
| প্রোডাক্ট (৬৭ KB ছবি) | 3.54s → **2.69s** | 3.89s → **3.12s** | 0.019 → 0.019 |
| ব্র্যান্ড `/brand/cerave` | 3.27s → **2.19s** | 3.53s → **2.90s** | 0.001 → 0.001 |

## ডিপ্লয় (SSH) — এক লাইনে

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-FIRST-SCREEN-2026-10-21.zip && rm suglow-FIRST-SCREEN-2026-10-21.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up
```

## ডিপ্লয় (SSH) — এক এক করে

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-FIRST-SCREEN-2026-10-21.zip
rm suglow-FIRST-SCREEN-2026-10-21.zip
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
`build/assets/app-ZK-XFdZN.js` এলে নতুন বিল্ড লাইভ। `app-BgaI3_qW.js` এলে unzip হয়নি।

```
curl -s https://suglow.com/ | grep -c "__BOOT_API__"
```
`1` এলে হোমের ব্যানার ডাটা HTML-এ আসছে। `0` এলে `php artisan view:cache` আবার চালান।

```
curl -s https://suglow.com/product/skino-miracle-anti-acne-cleansing-foam100ml | grep -o 'modulepreload" href="[^"]*ProductDetailsComponent[^"]*"'
```
একটা লাইন এলে প্রোডাক্ট পেজও ঠিক আছে।

তারপর ফোনে suglow.com খুলে দেখুন: ব্যানার ঘুরছে (প্রতি ২.৫ সেকেন্ডে), ডট চাপলে বদলাচ্ছে। একটা প্রোডাক্ট পেজে
নিচের ছোট ছবিতে চাপলে বড় ছবি বদলায় কিনা দেখুন। অ্যাডমিনে Delete চাপলে "Are you sure?" ডায়ালগ আসে কিনা,
আর একটা ড্রপডাউন খোলে কিনা দেখুন (এগুলো FIRST-PAINT থেকে প্রথমবার ব্যবহারের সময় লোড হয়)।
