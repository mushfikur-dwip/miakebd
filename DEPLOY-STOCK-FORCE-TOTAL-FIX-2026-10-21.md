# DEPLOY — জরুরি ফিক্স: সাইটে ডাটা/ছবি আসছে না (2026-10-21)

ZIP: `suglow-STOCK-FORCE-TOTAL-FIX-2026-10-21.zip` (পুরো কোডবেস)। ডাটাবেস মাইগ্রেশন নেই, নতুন composer প্যাকেজ নেই।

## কী হয়েছিল

`suglow-STOCK-FORCE-TOTAL-2026-10-21.zip`-এর ফ্রন্টএন্ড বিল্ড `.env` ছাড়া বানানো হয়েছিল, তাই ব্রাউজার
সব API কল `https://suglow.com/undefined/api/...`-তে পাঠাচ্ছিল (404) — প্রোডাক্ট, ব্যানার, ক্যাটাগরি কিছুই আসছিল না।
ডাটাবেস বা সার্ভারের কোনো ডাটা নষ্ট হয়নি।

এই জিপে একই ফিচার (Stock → Edit → Force Total Correction), কিন্তু বিল্ডে সঠিক সাইট ঠিকানা আর API key আছে —
শেষ ভালো বিল্ডের (`app-5Eh2W8fw.js`) সাথে হুবহু মেলানো হয়েছে।

## ডিপ্লয় (SSH) — এক লাইনে

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-STOCK-FORCE-TOTAL-FIX-2026-10-21.zip && rm suglow-STOCK-FORCE-TOTAL-FIX-2026-10-21.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up
```

## ডিপ্লয় (SSH) — এক এক করে

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-STOCK-FORCE-TOTAL-FIX-2026-10-21.zip
rm suglow-STOCK-FORCE-TOTAL-FIX-2026-10-21.zip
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
`build/assets/app-BgaI3_qW.js` এলে ফিক্স লাইভ। `app-C5a4UWPe.js` এলে (ভাঙা বিল্ড) unzip হয়নি।

তারপর ব্রাউজারে suglow.com খুলে Ctrl+F5 — প্রোডাক্ট, ব্যানার, ছবি আবার দেখা যাবে।
