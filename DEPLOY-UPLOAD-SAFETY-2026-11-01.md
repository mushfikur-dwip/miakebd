# ডিপ্লয়: আপলোডের সুরক্ষা (UPLOAD-SAFETY) — ২০২৬-১১-০১

ZIP: `suglow-UPLOAD-SAFETY-2026-11-01.zip` (পুরো কোডবেস)। বিল্ড বদলায়নি: `app-BpUSZjL6.js` — এই কাজে কোনো ফ্রন্টএন্ড ফাইল বদলায়নি।

বেস: `suglow-PHOTO-PRIVACY-2026-11-01.zip` + শুধু এই কাজের ১৬টা ফাইল। PHOTO-PRIVACY-এর ভেতরে REVIEWS আর SOLD-BEYOND-STOCK V2-এর কাজও আছে। লাইভে এখন `app-BpUSZjL6.js` চলছে, অর্থাৎ SOLD-BEYOND-STOCK V2 বা PHOTO-PRIVACY দেওয়া হয়েছে (দুটোর বিল্ড একই)। এই zip দুটোর যেকোনোটার উপরে দেওয়া যায়। তাই:

- **শুধু এই zip দিলেই চলবে।** এর ভেতরে PHOTO-PRIVACY, SOLD-BEYOND-STOCK V2 আর REVIEWS-এর সব কাজ আছে।
- PHOTO-PRIVACY zip-এর নাম বদলে `suglow-PHOTO-PRIVACY-2026-11-01.SUPERSEDED-do-not-deploy.zip` করা হয়েছে। ওটা আর দেবেন না, এর পরে পুরনো কোনো zip-ও না। (PHOTO-PRIVACY আগেই দিয়ে থাকলে সমস্যা নেই, এটা তার উপরে দিন।)

টেস্ট (পরিষ্কার কপিতে, এই zip-এর কোড দিয়ে): PHPUnit ১২২২/১২২২ (১০,৩৩৭ অ্যাসারশন), npm ২৭৫/২৭৫ — সব পাস। নতুন composer প্যাকেজ নেই, নতুন ভাষার key নেই।

মাইগ্রেশন: এই কাজের একটা, `2026_11_01_000001_move_firebase_key_off_the_public_disk`। Firebase key ফাইল থাকলে সেটা গোপন ফোল্ডারে সরায়, ডাটাবেসের কোনো টেবিল বদলায় না। REVIEWS-এর `2026_10_31_000002_add_review_reminder_to_orders` আর SOLD-BEYOND-STOCK-এর `2026_10_31_100001_add_beyond_stock_to_stocks_table` আগের ডিপ্লয়ে চলে গিয়ে থাকলে আবার চলবে না, না গিয়ে থাকলে এবার চলবে। একটা `migrate --force`-ই যথেষ্ট।

আগে phpMyAdmin থেকে ডাটাবেস export করে নিন, তারপর `migrate --force`।

## ডিপ্লয়ের আগে: Firebase key খোলা ছিল কিনা দেখুন

Push notification-এর Firebase "service-account" ফাইলটা একটা গোপন চাবি। এতদিন এটা পাবলিক ফোল্ডারে থাকত, এমন ঠিকানায় যেটা অনুমান করা যায়: `/storage/<নম্বর>/service-account-file.json`। ডিপ্লয়ের মাইগ্রেশন এটা সরিয়ে দেবে, তাই আগে দেখে নিন:

```
cd ~/domains/suglow.com/public_html
find storage/app/public -name 'service-account-file*'
```

- কিছু না এলে: Firebase key কখনো আপলোড হয়নি, কিছু করার নেই।
- কিছু এলে (যেমন `storage/app/public/123/service-account-file.json`), সেই নম্বর দিয়ে দেখুন বাইরে থেকে নামানো যেত কিনা:
  ```
  curl -s -o /dev/null -w "%{http_code}\n" -A "Mozilla/5.0" https://suglow.com/storage/123/service-account-file.json
  ```
  `200` এলে চাবিটা খোলা ছিল। ডিপ্লয়ের পর নতুন চাবি বানিয়ে পুরনোটা বাতিল করুন (নিচে "Firebase চাবি বদলানো")। `404` এলে বাইরে থেকে পাওয়া যেত না।

## কী বদলাল

**১. পুরনো কাস্টমার ছবি পরিষ্কারের কমান্ড — `php artisan photos:scrub`।** এই ডিপ্লয়ের আগে আপলোড হওয়া রিভিউ, রিটার্ন রিকোয়েস্ট আর প্রোফাইলের ছবি পরিষ্কার করে:

- ছবির ভেতরের GPS লোকেশন, ফোনের মডেল আর অন্য সব লুকানো তথ্য মুছে, নতুন আপলোডের মতোই পিক্সেল থেকে নতুন করে বানায়। ঘোরানো ছবি সোজা করে, থাম্বনেইলও নতুন করে বানায়।
- যে ফাইলের নাম তার আসল ধরনের সাথে মেলে না (যেমন আসলে PNG, কিন্তু নাম `photo.html`), তাকে এলোমেলো নাম আর ঠিক এক্সটেনশন দেয়।
- যে ফাইল ছবিই না (আগে পুরনো ফর্ম যেকোনো ফাইল নিত), সেটা মোছা হয় না। শুধু নাম বদলে `.txt` হয়, যাতে ব্রাউজারে লেখা হিসেবে দেখায়, ওয়েব পেজ হিসেবে চলতে না পারে।
- যে ছবি নতুন করে বানানো যায় না (ভাঙা ফাইল বা "পিক্সেল বোমা"), সেটা যেমন ছিল তেমনই থাকে, শুধু তালিকায় দেখায়।
- প্রতিটা ছবি আগে একটা কপিতে বানিয়ে তারপর আসলটার জায়গায় বসানো হয়, তাই মাঝপথে কিছু হলেও আসল ছবি নষ্ট হয় না।
- পরিষ্কার হওয়া ছবিতে একটা চিহ্ন থাকে, তাই কমান্ড আবার চালালে কিছু বদলায় না। এখন থেকে নতুন আপলোডেও এই চিহ্ন বসে।
- স্টাফের ছবি (প্রোডাক্ট, ব্যানার, লোগো) ছোঁয় না। `--dry-run` দিলে শুধু তালিকা দেখায়, কিছু বদলায় না।

**২. স্টাফের আপলোডের নাম।** প্রোডাক্ট, ব্র্যান্ড, ক্যাটাগরি, ব্যানার, লোগো, কুপন, ব্লগ, পারচেজের ফাইলসহ অ্যাডমিন থেকে দেওয়া সব ফাইল এখন তার আসল ধরনের এক্সটেনশনে সেভ হয় (.jpg / .png / .webp / .pdf)। আগে যেকোনো স্টাফ অ্যাকাউন্ট থেকে `photo.html` নামে একটা আসল ছবি দিলে সেটা suglow.com-এ ওয়েব পেজ হয়ে খুলত, আর মালিককে সেই লিংকে পাঠিয়ে তাঁর নামে কাজ করানো যেত। নামের বাকি অংশ আগের মতোই থাকে (প্রোডাক্ট ছবির নাম Google Images-এ কাজে লাগে)। শুধু নামের ভেতরের ডট (.) ড্যাশ (-) হয়ে যায়, যাতে `x.html.png`-এর মতো দুই এক্সটেনশন না থাকে।

**৩. অ্যাডমিন থেকে দেওয়া প্রোফাইল ছবি।** Customers, Employees বা Administrators পেজ থেকে কারো ছবি দিলে সেটাও এখন কাস্টমারের নিজের ছবির মতোই রাখা হয়: GPS মোছা, সোজা করা, এলোমেলো নাম। নতুন ছবি ফেরত গেলে পুরনোটা থেকে যায়, আর পিক্সেল বোমা দিলে সার্ভার আর ক্র্যাশ করে না।

**৪. Firebase চাবি গোপন ফোল্ডারে।** নতুন আপলোড করা Firebase service-account ফাইল এখন গোপন ফোল্ডারে (`storage/app/private`) যায়, সব সময় একই নামে (`service-account-file.json`)। আগে ফাইলের এক্সটেনশনও আপলোডকারীর দেওয়াটাই থাকত। আগের ফাইলটা মাইগ্রেশন সরিয়ে দেয়। Push notification আগের মতোই চলবে, কারণ সার্ভার চাবিটা যেখানে আছে সেখান থেকেই পড়ে।

PHOTO-PRIVACY-এর কাজ (নতুন কাস্টমার ছবির নাম আর GPS, পিক্সেল বোমা ঠেকানো) এই zip-এ আছে। বিস্তারিত zip-এর ভেতরের `DEPLOY-PHOTO-PRIVACY-2026-11-01.md`-এ। REVIEWS আর SOLD-BEYOND-STOCK V2-এর নোটও zip-এ আছে।

## কমান্ড — এক লাইনে (SSH)

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-UPLOAD-SAFETY-2026-11-01.zip && rm suglow-UPLOAD-SAFETY-2026-11-01.zip && composer dump-autoload && php artisan optimize:clear && php artisan migrate --force && php artisan route:cache && php artisan view:cache ; php artisan up
```

## কমান্ড — একটা একটা করে

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-UPLOAD-SAFETY-2026-11-01.zip
rm suglow-UPLOAD-SAFETY-2026-11-01.zip
composer dump-autoload
php artisan optimize:clear
php artisan migrate --force
php artisan route:cache
php artisan view:cache
php artisan up
```

## ডিপ্লয়ের পর: পুরনো ছবি পরিষ্কার

1. আগে শুধু দেখুন (কিছু বদলায় না):
   ```
   php artisan photos:scrub --dry-run
   ```
   শেষ লাইনে থাকবে কয়টা ছবি নতুন করে বানানো হবে আর কয়টার নাম বদলাবে। কোনো লাইনে "not an image" থাকলে সেটা ছবি না, আসলটা চালালে `.txt` নাম পাবে।
2. তারপর আসলটা চালান:
   ```
   php artisan photos:scrub
   ```
   শেষ লাইন: `N photo(s) rebuilt, M renamed, K could not be rebuilt.` K শূন্যের বেশি হলে তালিকাটা আমাকে পাঠান।
3. আবার চালালে `0 photo(s) rebuilt, 0 renamed` আসা উচিত। যেগুলো বানানো যায়নি, সেগুলো প্রতিবার তালিকায় আসবে।
4. hPanel-এ suglow.com-এর CDN অংশে গিয়ে cache খালি করুন (Flush cache)। ছবিগুলো একই ঠিকানায় নতুন করে বসানো হয়েছে, কিন্তু CDN আর ব্রাউজার পুরনো কপি ৩০ দিন পর্যন্ত রেখে দিতে পারে। এতে পুরনো Firebase চাবির কোনো CDN কপিও মুছে যায়।
5. কী কী বদলাল তার হিসাব লগে থাকে:
   ```
   grep "photos:scrub" storage/logs/laravel.log | tail -20
   ```

## ডিপ্লয়ের পর চেক

1. নতুন কোড এসেছে কিনা (বিল্ডের নাম `app-BpUSZjL6.js` আগের মতোই থাকবে, তাই এটা দিয়ে দেখুন):
   ```
   php artisan list photos
   ```
   `photos:scrub` লাইনটা আসা উচিত। না এলে zip ঠিকমতো unzip হয়নি।
2. তিনটা মাইগ্রেশনই চলেছে কিনা:
   ```
   php artisan migrate:status | grep -E "beyond_stock|review_reminder|firebase_key"
   ```
   তিনটা লাইনেই `Ran` থাকতে হবে।
3. Firebase চাবি সরেছে কিনা (আগে কোনো চাবি না থাকলে দুটোই খালি আসবে):
   ```
   find storage/app/public -name 'service-account-file*'
   grep "Firebase service-account key" storage/logs/laravel.log | tail -2
   ```
   প্রথমটায় কিছু আসবে না। দ্বিতীয়টায় "moved off the public disk" থাকবে। "not moved" এলে লাইনটা আমাকে পাঠান।
4. Sold Beyond Stock রিপোর্টের API চালু কিনা:
   ```
   curl -s -o /dev/null -w "%{http_code}\n" -A "Mozilla/5.0" -H "Accept: application/json" https://suglow.com/api/admin/stock/sold-beyond-stock
   ```
   `401` আসা উচিত (আছে, লগইন লাগে)। `404` মানে রুট আসেনি।
5. REVIEWS-এর চেক:
   ```
   grep ^APP_URL .env
   php artisan reviews:remind --dry-run
   ```
   `APP_URL=https://suglow.com`, আর `Sent 0 review reminder(s), skipped 0.`
6. সার্ভারের PHP ছবি নতুন করে বানাতে পারে কিনা:
   ```
   php -i | grep -iE "^(JPEG|PNG|WebP) Support"
   ```
   তিনটা লাইনেই `enabled` থাকতে হবে।
7. পরিষ্কারের পরে স্টোরেজে আর কোনো ওয়েব পেজ-জাতীয় ফাইল আছে কিনা (শুধু তালিকা দেখায়, কিছু বদলায় না):
   ```
   find storage/app/public public/storage -type f \( -iname '*.htm*' -o -iname '*.svg' -o -iname '*.xml' -o -iname '*.js' -o -iname '*.php*' -o -iname '*.phtml' \) 2>/dev/null | head -20
   ```
   কিছু না আসাই ঠিক। কিছু এলে সেগুলো কাস্টমারের ছবি না (স্টাফের আগের আপলোড বা অন্য কিছু)। ব্রাউজারে খুলবেন না, তালিকাটা আমাকে পাঠান।
8. আসল একটা পরীক্ষা: সাইটে কাস্টমার অ্যাকাউন্টে ঢুকে ফোনে তোলা একটা ছবি (লোকেশন চালু রেখে তোলা) প্রোফাইল ছবি হিসেবে দিন। তারপর ৩০ মিনিটের মধ্যে:
   ```
   f=$(find storage/app/public -type f -mmin -30 -iname '*.jp*g' ! -path '*/conversions/*' | head -1); echo "$f"; [ -n "$f" ] && grep -c -a Exif "$f"
   ```
   ফাইলের নাম ৪০ অক্ষরের এলোমেলো নাম হবে, আর শেষে `0` আসবে (ভেতরে EXIF/GPS নেই)। ছবিটা সাইটে সোজা দেখাবে।
9. অ্যাডমিন থেকে কোনো প্রোডাক্টে একটা নতুন ছবি দিন। ছবিটা আগের মতোই দেখাবে, ফাইলের নাম আপনার দেওয়া নামই থাকবে।
10. অ্যাডমিন → Stock: উপরে লাল **Sold Beyond Stock** বাটন। চাপলে November 2026 খুলবে, "No Data Found!" — এখনো কোনো বিক্রি চিহ্নিত হয়নি, এটাই ঠিক।
11. "Stock Cannot Be Zero" সুইচ অন অবস্থায় POS-এ এমন একটা প্রোডাক্টে চাপুন যার এই ব্রাঞ্চে স্টক ২-৩টা: পপআপে + বাটন সেখানেই থামবে। স্টক ০-এর (গোনা) প্রোডাক্টে চাপলে "<নাম>: Stock Out"।
12. সুইচ অফ করে স্টকের বাইরে প্রথম বিক্রি হলে: POS Orders-এ সেই অর্ডারে লাল BEYOND STOCK ব্যাজ, আর Stock → Sold Beyond Stock-এ প্রোডাক্টটা দেখা যাবে।

## Firebase চাবি বদলানো (ডিপ্লয়ের আগের চেকে `200` এলে)

1. Firebase console → আপনার প্রজেক্ট → Project settings → Service accounts → **Generate new private key**। একটা নতুন JSON ফাইল নামবে।
2. অ্যাডমিন → Settings → Notification-এ নতুন ফাইলটা দিন, তারপর Save। এবার এটা গোপন ফোল্ডারে যাবে।
3. Google Cloud console → IAM & Admin → Service accounts → ওই service account → Keys-এ গিয়ে **পুরনো** key-টা Delete করুন। এর আগ পর্যন্ত পুরনো চাবি দিয়ে কেউ আপনার অ্যাপের নামে notification পাঠাতে পারত।

## জানা দরকার

- নতুন করে বানানো ছবির ঠিকানা (URL) একই থাকে। শুধু যেগুলোর নাম বদলায় তাদের ঠিকানা বদলায়, আর তখন সাইটের API cache নিজেই খালি হয়ে যায়।
- JPEG আর WebP ৮৫% কোয়ালিটিতে আবার সেভ হয়, চোখে পার্থক্য বোঝা যায় না। iPhone-এর কিছু ছবির রঙের প্রোফাইল (Display P3) বাদ পড়ে, তাই খুব রঙিন ছবি সামান্য ফিকে লাগতে পারে।
- `.txt` করা ফাইলগুলো মোছা হয়নি। চাইলে পরে দেখে মুছে দেওয়া যায়।
- PHOTO-PRIVACY আগে দেওয়া হয়ে থাকলে তার পরে আপলোড হওয়া কাস্টমার ছবিও `photos:scrub` একবার আবার বানাবে (তাদের গায়ে চিহ্ন ছিল না)। এতে ক্ষতি নেই।
- স্টাফের আগের আপলোডগুলোর নাম বদলানো হয়নি, শুধু নতুনগুলো। চেক ৭-এ কিছু এলে সেগুলো আলাদা করে দেখব।
- `/storage`-এর জন্য বাড়তি `.htaccess` সুরক্ষা দেওয়া হয়নি। এই হোস্টে `/storage` কীভাবে সার্ভ হয় (symlink না কপি) নিশ্চিত না হয়ে বদলালে সব ছবি দেখানো বন্ধ হয়ে যেতে পারে।
- SOLD-BEYOND-STOCK-এর জানা কথা: সুইচ অফ থাকলে ফিড আর Google-এ স্টক ০-এর প্রোডাক্টও "in stock" যায়।
