# DEPLOY — প্রোডাক্ট পেজ থেকে নতুন ব্র্যান্ড যোগ করা যাচ্ছিল না (BRAND-ADD-FIX, 2026-10-30)

ZIP: `suglow-BRAND-ADD-FIX-2026-10-30.zip` (পুরো কোডবেস)। বিল্ড: `app-DX1hOxQ2.js`।
টেস্ট: PHPUnit ৯৮৬/৯৮৬ (৯,১০৪ অ্যাসারশন), npm ২০১/২০১ — সব পাস। নতুন composer প্যাকেজ নেই, নতুন মাইগ্রেশন নেই।

লাইভে এখন SEARCH zip-এর বিল্ড (`app-DX1hOxQ2.js`) — `suglow-SEARCH-2026-10-29.zip` ডিপ্লয় হয়ে গেছে
(search-log আর customer-follow-up — দুটো অ্যাডমিন রুটই 401 দিচ্ছে, মানে আছে)। এই zip তার উপরে শুধু
আজকের ব্র্যান্ড-ফিক্স যোগ করে। পুরোনো `suglow-CUSTOMER-FOLLOW-UP-V2-2026-10-29.zip` আর লাগবে না।

## সমস্যা কী ছিল

প্রোডাক্ট যোগ/এডিট ফর্মের **"+ Add brand"** ঘরটা যাদের **Products → Create** পারমিশন আছে তারা সবাই দেখে।
কিন্তু ঘরটা যে API-তে সেভ পাঠায় (`admin/setting/product-brand`), সেটা শুধু **Settings** পারমিশনে খুলত।
তাই Settings ছাড়া স্টাফ "+ Add brand"-এ নাম লিখে সেভ দিলে নিচে লাল লেখা আসত
"User does not have the right permissions." — ব্র্যান্ড যোগ হতো না। Admin-এর নিজের অ্যাকাউন্টে
(Settings আছে) আগেও কাজ করত।

## কী বদলেছে

1. `app/Http/Controllers/Admin/ProductBrandController.php` — ব্র্যান্ড **যোগ** করার অনুমতি এখন
   **Settings অথবা Products Create** — যেকোনো একটা থাকলেই হবে।
2. ব্র্যান্ড **এডিট / ডিলিট** আগের মতোই শুধু Settings-এ। POS অপারেটর আগের মতো ব্র্যান্ডের তালিকা দেখে,
   যোগ করতে পারে না।
3. নতুন টেস্ট `tests/Feature/ProductBrandStoreTest.php` (৫টা): Products Create স্টাফ যোগ করতে পারে;
   Settings-এর ব্র্যান্ড ফর্ম আগের মতো কাজ করে; একই নাম দ্বিতীয়বার দিলে name ফিল্ডে এরর; ক্যাশিয়ার
   যোগ করতে পারে না; Products স্টাফ এডিট/ডিলিট পারে না।
4. Vue/JS-এ কোনো বদল নেই — বিল্ড SEARCH-এর সমানই।

## এই zip-এ আর কী যাচ্ছে

লাইভে থাকা `suglow-SEARCH-2026-10-29.zip`-এর সাথে মিলিয়ে দেখা (RELEASE-MANIFEST sha256 ধরে): এই zip-এ বদল **মাত্র তিনটা ফাইল** —

- `app/Http/Controllers/Admin/ProductBrandController.php` — বদলেছে (পারমিশন)
- `tests/Feature/ProductBrandStoreTest.php` — নতুন
- `DEPLOY-BRAND-ADD-FIX-2026-10-30.md` — এই নোট (SEARCH-এর নোটটা এই zip-এ নেই, প্রতিটা zip নিজের নোট নেয়)

বাকি ২,৫১১টা ফাইল SEARCH zip-এর সাথে বাইটে-বাইটে এক। `git status`-এ ফোল্ডারে ১৫৫টা লাইনের
uncommitted কাজ দেখায় (customer follow-up, বাংলা সার্চ, auth art, security ইত্যাদি) — সেগুলো সবই SEARCH
zip-এ ছিল এবং এখন লাইভে আছে; অন্য কোনো সেশনের নতুন, না-শিপ-করা কাজ এই zip-এ ঢোকেনি।

## ডিপ্লয় (SSH) — এক লাইনে

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-BRAND-ADD-FIX-2026-10-30.zip && rm suglow-BRAND-ADD-FIX-2026-10-30.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up
```

## ডিপ্লয় (SSH) — এক এক করে

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-BRAND-ADD-FIX-2026-10-30.zip
rm suglow-BRAND-ADD-FIX-2026-10-30.zip
composer dump-autoload
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan up
```

(এবার `migrate --force` নেই — নতুন মাইগ্রেশন নেই। `config:cache` / `optimize` / `storage:link` কখনো চালাবেন না।)

## ডিপ্লয়ের পর চেক

```
grep -c "products_create" app/Http/Controllers/Admin/ProductBrandController.php
```
`1` এলে নতুন ফাইল বসেছে। `0` এলে unzip হয়নি।

```
curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
```
`build/assets/app-DX1hOxQ2.js` থাকবে — এবার JS বদলায়নি, তাই বিল্ডের নাম দেখে ডিপ্লয় বোঝা যাবে না; উপরের grep-টাই আসল চেক।

```
php artisan migrate:status | grep -E 'search_terms|search_logs|customer_searches_menu'
```
SEARCH-এর তিনটা মাইগ্রেশন — তিন লাইনেই `Ran` থাকা চাই। কোনোটায় `Pending` থাকলে: `php artisan migrate --force`।

তারপর অ্যাডমিনে: **Settings পারমিশন নেই কিন্তু Products Create আছে** এমন স্টাফ দিয়ে লগইন করে
**Products → Add → "+ Add brand"**-এ নতুন নাম লিখে সেভ দিন — ব্র্যান্ডটা ড্রপডাউনে বসে যাবে আর সিলেক্ট হয়ে
থাকবে। একই নাম আবার দিলে "The name has already been taken." আসবে — সেটা ঠিক আছে। লাল
"User does not have the right permissions." আর আসার কথা না; এলে স্ক্রিনশট দিন।
