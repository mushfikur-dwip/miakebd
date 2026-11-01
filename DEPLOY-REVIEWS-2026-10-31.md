# ডিপ্লয়: ডেলিভারির পর রিভিউ (REVIEWS) — ২০২৬-১০-৩১

ZIP: `suglow-REVIEWS-2026-10-31.zip` (পুরো কোডবেস)। নতুন বিল্ড: `app-Tx81IBWZ.js`।

বেস: `suglow-ADMIN-AUDIT-2026-10-31.zip` (এখন লাইভ, `app-BEe1nwJw.js`) + শুধু এই ফিচারের ৫৬টা ফাইল। তাই এটা দিলে অডিট / POS-এর কোনো কাজ মুছবে না। এর পরে পুরনো কোনো zip (POS-STOCK, POS-SPLIT-PAYMENT, ADMIN-AUDIT, STOCK-SCAN) আর দেবেন না — দিলে এই ফিচার মুছে যাবে।

টেস্ট (পরিষ্কার কপিতে, এই zip-এর কোড দিয়ে): PHPUnit ১১১৮/১১১৮ (১০,০১৫ অ্যাসারশন), npm ২৪৯/২৪৯ — সব পাস। নতুন composer প্যাকেজ নেই।

মাইগ্রেশন একটা: `2026_10_31_000002_add_review_reminder_to_orders` — `orders` টেবিলে `delivered_at` আর `review_reminder_sent_at` কলাম, আর Notification Alert-এ "Review Reminder Message" সারি। পুরনো কোনো ডেটা বদলায় না। তবু আগে phpMyAdmin থেকে ডাটাবেস export করে নিন, তারপর `migrate --force`।

## কী বদলাল

- ডেলিভার হওয়া অর্ডারের পেজে প্রতিটা প্রোডাক্টের নিচেই স্টার দিয়ে রিভিউ — আলাদা পেজে যেতে হয় না। লেখা আর ছবি ঐচ্ছিক।
- স্টার আর আগে থেকে ১-এ বসানো থাকে না; স্টার না বেছে জমা দেওয়া যায় না।
- অ্যাকাউন্ট ওভারভিউতে "আপনার রিভিউর অপেক্ষায়" কার্ড; প্রোডাক্ট পেজে যিনি কিনেছেন তিনি দেখবেন "আপনি এটি কিনেছেন — রেটিং দিন"।
- ডেলিভারির ৩ দিন পর একবার রিমাইন্ডার SMS + ইমেইল যাবে (সকাল ১০টা থেকে রাত ৯টার মধ্যে), সাথে এক-ট্যাপ লিংক `/rate/...`। লগইন লাগে না, তাই গেস্ট কাস্টমারও রিভিউ দিতে পারবেন। লিংক ডেলিভারির ৬০ দিন পর্যন্ত চলে।
- একই অর্ডারে রিমাইন্ডার দ্বিতীয়বার কখনো যায় না। POS বিক্রি, রিটার্ন রিকোয়েস্ট থাকা অর্ডার, সব প্রোডাক্টে আগেই রিভিউ থাকা অর্ডার, আর এই ডিপ্লয়ের আগে ডেলিভার হওয়া অর্ডারে যায় না।
- Settings → Notification Alert-এ নতুন "Review Reminder Message" — SMS আর Email চালু অবস্থায় আসবে। লেখা বদলাতে বা বন্ধ করতে পারবেন। অর্ডারের সব মেসেজে এখন {name} আর {order} লেখা যায়; Delivered মেসেজ আর রিমাইন্ডারে {link} (রিভিউ লিংক)।
- ফোনের বড় ছবি ব্রাউজারেই ছোট করে পাঠায় (২ MB-এর নিচে), আর ছবির লোকেশন (GPS) তথ্য মুছে দেয়।
- অর্ডারের সব ইমেইল এখন সাধারণ লেখার মতো দেখাবে (আগে ধূসর কোড-বক্সের মতো দেখাত), আর লিংক ক্লিক করা যাবে।
- `/rate/...` পেজে Meta / TikTok পিক্সেল বা Admin → Analytics-এর কোড লোড হয় না, যাতে লিংকের গোপন টোকেন বাইরে না যায়। বাকি সব পেজে আগের মতোই।

## কমান্ড — এক লাইনে (SSH)

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-REVIEWS-2026-10-31.zip && rm suglow-REVIEWS-2026-10-31.zip && composer dump-autoload && php artisan optimize:clear && php artisan migrate --force && php artisan route:cache && php artisan view:cache ; php artisan up
```

## কমান্ড — একটা একটা করে

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-REVIEWS-2026-10-31.zip
rm suglow-REVIEWS-2026-10-31.zip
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
   `build/assets/app-Tx81IBWZ.js` আসা উচিত। পুরনো নাম এলে zip ঠিকমতো unzip হয়নি।
2. SMS-এর লিংক যে ঠিকানা দিয়ে বানানো হয় সেটা ঠিক কিনা:
   ```
   grep ^APP_URL .env
   ```
   `APP_URL=https://suglow.com` হতে হবে।
3. রিমাইন্ডার কমান্ড চলে কিনা (কিছু পাঠায় না, কিছু বদলায় না):
   ```
   php artisan reviews:remind --dry-run
   ```
   এখন `Sent 0 review reminder(s), skipped 0.` দেখাবে — এখনো কোনো অর্ডারে `delivered_at` নেই, এটাই ঠিক।
4. ব্রাউজারে `https://suglow.com/rate/1/00000000000000000000000000000000` খুলুন → "This link has expired…" পেজ আসবে।
5. অ্যাডমিন → Settings → Notification Alert → SMS ট্যাবে "Review Reminder Message" চালু দেখাবে, নিচে `{name}, {order}, {link}` হিন্ট।
6. কোনো কাস্টমার অ্যাকাউন্টে ডেলিভার হওয়া অর্ডার খুললে প্রোডাক্টের নিচে স্টার দেখা যাবে।
7. প্রথম রিমাইন্ডার যাবে এই ডিপ্লয়ের পর যে অর্ডার প্রথম Delivered হবে তার ৩ দিন পর। সেদিন `storage/logs/laravel.log` আর SMS গেটওয়ের ড্যাশবোর্ড একবার দেখে নিন।

## জানা দরকার

- কাস্টমারের নাম বাংলা অক্ষরে থাকলে রিমাইন্ডার SMS ইউনিকোড হয়ে ৩ ভাগে যেতে পারে (খরচ বেশি)। চাইলে SMS-এর লেখা থেকে `{name}` সরিয়ে দিন।
- রিমাইন্ডার আগের cron দিয়েই প্রতি ঘণ্টায় চলে; cron বন্ধ থাকলে ScheduleFallback চালায়। নতুন cron লাগবে না।
