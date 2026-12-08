# DEPLOY — ফোনে প্রোডাক্টের ছবি ছোট সাইজে (PHONE-PHOTOS, 2026-10-21)

ZIP: `suglow-PHONE-PHOTOS-2026-10-21.zip` (পুরো কোডবেস)। ডাটাবেস মাইগ্রেশন নেই, নতুন composer প্যাকেজ নেই।
নতুন বিল্ড: `app-CH94uHXl.js`।

**শুধু এই জিপটাই আপলোড করুন।** এতে আজকের আগের তিনটা জিপের সব কিছু আছে (`FIRST-PAINT`, `FIRST-SCREEN`,
`QUICK-UPDATE`)। ওগুলোর কোনোটাই এখনো লাইভ হয়নি, আলাদা করে দেওয়ার দরকার নেই।

## কী বদলেছে

ফোনে প্রোডাক্ট পেজের ছবি (বড় ছবি আর নিচের ছোট থাম্বনেইল) এখন 600px চওড়া কপি থেকে আসে। এখন পর্যন্ত আসত
CDN-এর 800px কপি থেকে। দেখতে প্রায় একই (2.75x ফোনের স্ক্রিনশটে পাশাপাশি মিলিয়ে দেখা হয়েছে), কিন্তু ছবির
ডাটা ~৩৩% কম। ছবিতে চাপ দিলে জুম আগের মতো পুরো বড় ছবি দেখায়। কম্পিউটারে কিছু বদলায়নি।

- **নতুন আপলোড:** অ্যাডমিনে প্রোডাক্টের ছবি আপলোড করলে সার্ভার সাথে সাথে 600px কপিটাও বানিয়ে নেয়
  (thumb/cover/preview-এর মতো)। আপনাকে কিছু করতে হবে না।
- **পুরনো ছবি (~৯০০টা):** ডিপ্লয়ের পর নিচের কমান্ডটা একবার চালালে সবগুলোর 600px কপি তৈরি হবে।
  কমান্ড শেষ না হওয়া পর্যন্ত যেসব ছবির কপি নেই সেগুলো আগের মতোই দেখায়, কিছু ভাঙে না।

মাপা ফলাফল (৭ বারের মিডিয়ান, শুধু এই পরিবর্তনের ফল): সাধারণ 4G ফোনে ছবি ~০.০৪–০.০৬ সেকেন্ড আগে আসে।
দুর্বল নেটে (0.75 Mbps) ~০.১৫ সেকেন্ড আগে। প্রতিটা প্রোডাক্ট পেজে ১৫–৪০ KB ডাটা কম লাগে।

আগের FIRST-SCREEN ফলাফল (লাইভ বনাম নতুন, এই জিপেও আছে): হোম 3.22s → 2.41s, প্রোডাক্ট 3.69s → 2.90s,
ব্র্যান্ড 3.53s → 2.90s (মূল ছবি/লেখা দেখা পর্যন্ত, ধীর 4G ফোনে)।

## ডিপ্লয় (SSH) — এক লাইনে

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-PHONE-PHOTOS-2026-10-21.zip && rm suglow-PHONE-PHOTOS-2026-10-21.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up
```

## ডিপ্লয় (SSH) — এক এক করে

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-PHONE-PHOTOS-2026-10-21.zip
rm suglow-PHONE-PHOTOS-2026-10-21.zip
composer dump-autoload
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan up
```

## তারপর একবার: পুরনো ছবির ফোন-কপি বানানো

সাইট চালু থাকা অবস্থাতেই চালানো যায় (`php artisan up`-এর পরে)। সময় লাগবে ~১০–২০ মিনিট, সার্ভারে ~৩৮০ MB
জায়গা বাড়বে। শুধু নতুন 600px কপি বানায়, আগের কোনো ছবি বদলায় বা মোছে না।

```
cd ~/domains/suglow.com/public_html
php -d memory_limit=1024M artisan media-library:regenerate "App\Models\Product" --only=phone --only-missing --force
```

মাঝপথে বন্ধ হয়ে গেলে (SSH কেটে গেলে) একই কমান্ড আবার চালান। `--only-missing` থাকায় যেগুলো হয়ে গেছে
সেগুলো বাদ দিয়ে বাকিগুলো করবে।

## চেক

```
curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
```
`build/assets/app-CH94uHXl.js` এলে নতুন বিল্ড লাইভ। `app-BgaI3_qW.js` এলে unzip হয়নি।

ফোন-কপি কমান্ড শেষ হওয়ার পর (১ মিনিট অপেক্ষা করে):
```
curl -s https://suglow.com/api/frontend/product/show/johnsons-active-kids-shiny-drops-shampoo-200ml | grep -o '"phone_images":\["[^"]*"'
```
শেষে `-phone.png"` থাকলে ঠিক আছে। `-preview.png"` থাকলে কমান্ডটা এখনো এই ছবি পর্যন্ত পৌঁছায়নি বা চলেনি।

```
curl -s https://suglow.com/product/johnsons-active-kids-shiny-drops-shampoo-200ml | grep -o '<link rel="preload" as="image" href="[^"]*" media="[^"]*">'
```
দুইটা লাইন আসবে: `-phone.png` (max-width: 639px) আর `-preview.png` (min-width: 640px)।

তারপর ফোনে একটা প্রোডাক্ট পেজ খুলে দেখুন: ছবি পরিষ্কার, থাম্বনেইলে চাপলে বড় ছবি বদলায়, বড় ছবিতে চাপলে জুম হয়।
অ্যাডমিনে একটা নতুন প্রোডাক্টে ছবি আপলোড করে উপরের `phone_images` চেকটা ওই প্রোডাক্টের slug দিয়ে করলেও
`-phone.` দেখা যাবে।
