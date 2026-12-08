# ডিপ্লয়: কাস্টমারের ছবির সুরক্ষা (PHOTO-PRIVACY) — ২০২৬-১১-০১

ZIP: `suglow-PHOTO-PRIVACY-2026-11-01.zip` (পুরো কোডবেস)। বিল্ড বদলায়নি: `app-BpUSZjL6.js` — বেস zip-এর বিল্ডটাই, কারণ এই কাজে কোনো ফ্রন্টএন্ড ফাইল বদলায়নি।

বেস: `suglow-SOLD-BEYOND-STOCK-V2-2026-11-01.zip` + শুধু এই কাজের ৫টা ফাইল। বেসের ভেতরে REVIEWS আর SOLD-BEYOND-STOCK দুটোর কাজই আছে, আর দুটোই এখনো ডিপ্লয় হয়নি। লাইভ এখন `suglow-ADMIN-AUDIT-2026-10-31.zip` (`app-BEe1nwJw.js`)। তাই:

- **শুধু এই zip দিলেই চলবে।** এর ভেতরে REVIEWS আর SOLD-BEYOND-STOCK V2-এর সব কাজও আছে। নিচের কমান্ড আর চেকে তিনটারই ধাপ আছে।
- এর পরে পুরনো কোনো zip (ADMIN-AUDIT, REVIEWS, SOLD-BEYOND-STOCK V1 বা V2, বা তার আগের কোনোটা) আর দেবেন না। দিলে এই সুরক্ষা মুছে যাবে।

টেস্ট (পরিষ্কার কপিতে, এই zip-এর কোড দিয়ে): PHPUnit ১১৯৬/১১৯৬ (১০,২৬০ অ্যাসারশন), npm ২৭৫/২৭৫ — সব পাস। নতুন composer প্যাকেজ নেই, নতুন ভাষার key নেই।

মাইগ্রেশন: এই কাজের নিজের কোনো মাইগ্রেশন নেই। কিন্তু বেসের দুটো মাইগ্রেশন সার্ভারে এখনো চলেনি, তাই `migrate --force` লাগবে (একটা কমান্ডেই দুটো চলবে):

- `2026_10_31_000002_add_review_reminder_to_orders` — REVIEWS-এর
- `2026_10_31_100001_add_beyond_stock_to_stocks_table` — SOLD-BEYOND-STOCK-এর

পুরনো কোনো ডেটা বদলায় না। তবু আগে phpMyAdmin থেকে ডাটাবেস export করে নিন, তারপর `migrate --force`।

## কী বদলাল

- **রিটার্ন রিকোয়েস্টের ছবি আর প্রোফাইল ছবির নাম।** এগুলো এতদিন কাস্টমারের দেওয়া ফাইলের নামেই সেভ হতো। কেউ একটা আসল PNG ছবিকে `photo.html` নাম দিয়ে আপলোড করলে সেটা suglow.com-এ ওয়েব পেজ হয়ে খুলত। ভেতরে লুকানো স্ক্রিপ্ট দিয়ে অ্যাডমিনের নামে কাজ করানো যেত (stored XSS)। এখন প্রতিটা ছবি এলোমেলো নামে আর ছবির আসল ধরনের এক্সটেনশনে (.jpg / .png / .webp) সেভ হয়। রিভিউর ছবিতে এটা আগেই REVIEWS-এ ঠিক হয়েছিল।
- **ছবির ভেতরের লোকেশন মোছা।** কাস্টমারের সব ছবি এখন সার্ভারেই পিক্সেল থেকে নতুন করে বানানো হয়:
  - রিভিউর ছবি: পুরনো রিভিউ লেখার পেজ, পরে ছবি যোগ করা, `/rate/` লিংক, আর অ্যাপ/API থেকে আসা ছবি
  - রিটার্ন রিকোয়েস্টের ছবি
  - প্রোফাইল ছবি

  ফলে ছবির ভেতরের GPS লোকেশন (প্রায়ই কাস্টমারের বাসার জায়গা), ফোনের মডেল, তারিখ আর অন্য সব লুকানো তথ্য মুছে যায়। ছবির পেছনে লুকানো কোনো স্ক্রিপ্টও থাকে না। আগে এটা মুছত শুধু নতুন রিভিউ ফর্ম, তাও ব্রাউজারে, যা এড়িয়ে পাঠানো যেত।
- ফোন ঘুরিয়ে তোলা ছবি আগে সোজা করে তারপর তথ্য মোছা হয়, তাই ছবি আগের মতোই সোজা দেখাবে।
- **"পিক্সেল বোমা" ঠেকানো।** খুব ছোট একটা ফাইল নিজেকে বিশাল ছবি (যেমন ১০০০০×১০০০০) বলে দাবি করলে থাম্বনেইল বানাতে গিয়ে সার্ভারের মেমরি ফুরিয়ে রিকোয়েস্ট ক্র্যাশ করত (500 error)। টেস্টে এটা দেখা গেছে। এখন এমন ছবি সাথে সাথে ফেরত যায়: "The photo failed to upload."
- প্রোফাইল ছবি বদলালে পুরনো ছবি মোছা হয় নতুনটা সেভ হওয়ার পরে। নতুনটা ফেরত গেলে পুরনোটা থেকে যায়।
- স্টাফের আপলোড (প্রোডাক্ট, ব্যানার, লোগো ইত্যাদি) আগের মতোই থাকে। সেগুলোর কোয়ালিটি বা রং বদলায় না।

**REVIEWS আর SOLD-BEYOND-STOCK V2-এর কাজ (এই zip-এ আছে)।** বিস্তারিত zip-এর ভেতরের `DEPLOY-REVIEWS-2026-10-31.md` আর `DEPLOY-SOLD-BEYOND-STOCK-V2-2026-11-01.md`-এ। তাদের দরকারি চেকগুলো নিচেও দেওয়া আছে।

## কমান্ড — এক লাইনে (SSH)

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-PHOTO-PRIVACY-2026-11-01.zip && rm suglow-PHOTO-PRIVACY-2026-11-01.zip && composer dump-autoload && php artisan optimize:clear && php artisan migrate --force && php artisan route:cache && php artisan view:cache ; php artisan up
```

## কমান্ড — একটা একটা করে

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-PHOTO-PRIVACY-2026-11-01.zip
rm suglow-PHOTO-PRIVACY-2026-11-01.zip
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
2. দুটো মাইগ্রেশনই চলেছে কিনা:
   ```
   php artisan migrate:status | grep -E "beyond_stock|review_reminder"
   ```
   দুটো লাইনেই `Ran` থাকতে হবে।
3. Sold Beyond Stock রিপোর্টের API চালু কিনা:
   ```
   curl -s -o /dev/null -w "%{http_code}\n" -A "Mozilla/5.0" -H "Accept: application/json" https://suglow.com/api/admin/stock/sold-beyond-stock
   ```
   `401` আসা উচিত (আছে, লগইন লাগে)। `404` মানে রুট আসেনি।
4. REVIEWS-এর চেক:
   ```
   grep ^APP_URL .env
   php artisan reviews:remind --dry-run
   ```
   `APP_URL=https://suglow.com`, আর `Sent 0 review reminder(s), skipped 0.`
5. সার্ভারের PHP ছবি নতুন করে বানাতে পারে কিনা:
   ```
   php -i | grep -iE "^(JPEG|PNG|WebP) Support"
   ```
   তিনটা লাইনেই `enabled` থাকতে হবে।
6. আগে কেউ ছবির নামে ওয়েব পেজ রেখে গেছে কিনা (শুধু তালিকা দেখায়, কিছু বদলায় না):
   ```
   find storage/app/public public/storage -type f \( -iname '*.htm*' -o -iname '*.svg' -o -iname '*.xml' -o -iname '*.js' -o -iname '*.php*' -o -iname '*.phtml' \) 2>/dev/null | head -20
   ```
   কিছু না আসাই ঠিক। কিছু এলে ফাইলগুলো ব্রাউজারে খুলবেন না, তালিকাটা আমাকে পাঠান।
7. আসল একটা পরীক্ষা: সাইটে কাস্টমার অ্যাকাউন্টে ঢুকে ফোনে তোলা একটা ছবি (লোকেশন চালু রেখে তোলা) প্রোফাইল ছবি হিসেবে দিন। তারপর ৩০ মিনিটের মধ্যে:
   ```
   f=$(find storage/app/public -type f -mmin -30 -iname '*.jp*g' ! -path '*/conversions/*' | head -1); echo "$f"; [ -n "$f" ] && grep -c -a Exif "$f"
   ```
   ফাইলের নাম ৪০ অক্ষরের এলোমেলো নাম হবে, আর শেষে `0` আসবে (ভেতরে EXIF/GPS নেই)। ছবিটা সাইটে সোজা দেখাবে।
8. অ্যাডমিন → Stock: উপরে লাল **Sold Beyond Stock** বাটন। চাপলে November 2026 খুলবে, "No Data Found!" — এখনো কোনো বিক্রি চিহ্নিত হয়নি, এটাই ঠিক।
9. "Stock Cannot Be Zero" সুইচ অন অবস্থায় POS-এ এমন একটা প্রোডাক্টে চাপুন যার এই ব্রাঞ্চে স্টক ২-৩টা: পপআপে + বাটন সেখানেই থামবে। স্টক ০-এর (গোনা) প্রোডাক্টে চাপলে "<নাম>: Stock Out"।
10. সুইচ অফ করে স্টকের বাইরে প্রথম বিক্রি হলে: POS Orders-এ সেই অর্ডারে লাল BEYOND STOCK ব্যাজ, আর Stock → Sold Beyond Stock-এ প্রোডাক্টটা দেখা যাবে।

## জানা দরকার

- এই ডিপ্লয়ের আগে আপলোড হওয়া ছবিগুলো যেমন ছিল তেমনই আছে। তাদের ভেতরের GPS মোছা হয়নি। চাইলে পরের একটা কাজে সেগুলোও পরিষ্কার করা যাবে।
- সার্ভারে নতুন করে বানানো JPEG আর WebP ৮৫% কোয়ালিটিতে সেভ হয় (নতুন রিভিউ ফর্মও ব্রাউজারে তাই করে)। চোখে পার্থক্য বোঝা যায় না।
- iPhone-এর কিছু ছবির রঙের প্রোফাইল (Display P3) বাদ পড়ে, তাই খুব রঙিন ছবি সামান্য ফিকে লাগতে পারে।
- স্টাফ যখন অ্যাডমিন থেকে কাস্টমার, কর্মী বা অ্যাডমিনের ছবি দেয় (change image), সেগুলো এখনো ফাইলের নামেই সেভ হয়। এটা শুধু স্টাফ করতে পারে, তাই এই কাজে ধরা হয়নি। পরে ঠিক করা যায়।
- SOLD-BEYOND-STOCK-এর জানা কথা: সুইচ অফ থাকলে ফিড আর Google-এ স্টক ০-এর প্রোডাক্টও "in stock" যায়।
