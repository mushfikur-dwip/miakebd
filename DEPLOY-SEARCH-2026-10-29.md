# DEPLOY — বাংলা / বাংলিশ / ভুল বানানে প্রোডাক্ট সার্চ (SEARCH, 2026-10-29)

ZIP: `suglow-SEARCH-2026-10-29.zip` (পুরো কোডবেস)। নতুন বিল্ড: `app-DX1hOxQ2.js`।
টেস্ট: PHPUnit ৯৮১/৯৮১ (৯,০৮৭ অ্যাসারশন), npm ২০১/২০১ — সব পাস। নতুন composer প্যাকেজ নেই।
**তিনটা নতুন মাইগ্রেশন আছে** — unzip-এর পরপরই `php artisan migrate --force` চালাতে হবে (নিচের ক্রমেই)।

লাইভে এখন CUSTOMER-FOLLOW-UP-V2 zip-এর বিল্ড (`app-DqvvibJN.js`) — ওই zip ডিপ্লয় হয়ে গেছে। এই zip তার
উপরে আজকের সার্চের কাজ যোগ করে; ফোল্ডারে যা আছে সবই এতে আছে।

## কী বদলেছে

1. **সার্চ এখন বাংলা, বাংলিশ আর ভুল বানান বোঝে।** কাস্টমার `নিভিয়া ক্রিম`, `nivia crim`, `fes wash`,
   `sanskrin`, `sampu`, `chuler tel` — যেভাবেই লিখুক, আসল প্রোডাক্ট আসে। হেডার সার্চের রেজাল্ট পেজ আর
   মোবাইলের লাইভ সাজেশন দুটোতেই। সাজেশনে সবচেয়ে কাছের ৮টা দেখায়। আগে যা ঠিক নামে পাওয়া যেত, এখনও
   পাওয়া যায় এবং সেগুলোই আগে থাকে। সাইজ (`250ml`, `spf 50`) ঠিকঠাক মিললে তবেই আসে, আন্দাজে না।
2. **নতুন প্রোডাক্ট যোগ করলে সঙ্গে সঙ্গে কাজ করে** — ব্র্যান্ড, ক্যাটাগরি, প্রোডাক্টের ধরন (cream, face wash,
   shampoo…) আর নামের শব্দ থেকেই মিলায়; আপনাকে আলাদা কিছু লিখতে বা চালাতে হয় না। অ্যাডমিনে কোনো কিছু
   সেভ হলে পরের সার্চে ইনডেক্স নিজে নতুন হয় (এক সেকেন্ডের কম)।
3. **প্রোডাক্ট ফর্মে নতুন ঘর "Search words"** (Tags-এর নিচে): কাস্টমার যে নামে খোঁজে — বাংলা, বাংলিশ বা
   ছোট নাম — কমা দিয়ে লিখে দিন (যেমন `নিভিয়া সফট, nivia soft`)। সেভ করলেই সার্চে লাগে।
4. **অ্যাডমিনে নতুন পেজ Customer Searches** (সাইডবারে Products-এর পাশে): কাস্টমার সার্চ পেজে কী লিখেছে,
   কতবার, কত রেজাল্ট, শেষ কবে, আর সাইট কীভাবে মিলিয়েছে — **Exact** (ঠিক মিলেছে), **Guessed** (শব্দের
   ধ্বনি/বানান থেকে আন্দাজ), **Nothing** (কিছু পায়নি)। ডিফল্টে শুধু Guessed আর Nothing দেখায় — এগুলোই
   দেখে প্রোডাক্টের Search words-এ শব্দ যোগ করুন। "Try it" চাপলে সাইটে সেই সার্চ খোলে। সর্বোচ্চ ২,০০০টা
   শব্দ রাখে, বাকি পুরোনো রাতে নিজে মুছে যায়। সংখ্যাগুলো আনুমানিক (এক মিনিটের ক্যাশের মধ্যে একই সার্চ
   একবার গোনা হয়)।

অ্যাডমিন/POS-এর প্রোডাক্ট লিস্টের সার্চ আগের মতোই (ঠিক নাম)।

## ডিপ্লয় (SSH) — এক লাইনে

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-SEARCH-2026-10-29.zip && rm suglow-SEARCH-2026-10-29.zip && composer dump-autoload && php artisan migrate --force && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up
```

## ডিপ্লয় (SSH) — এক এক করে

আগে phpMyAdmin থেকে ডাটাবেসের একটা export নিয়ে রাখুন (মাইগ্রেশন আছে)।

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-SEARCH-2026-10-29.zip
rm suglow-SEARCH-2026-10-29.zip
composer dump-autoload
php artisan migrate --force
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan up
```

`migrate --force` তিনটা মাইগ্রেশন চালায়: products টেবিলে `search_terms` কলাম, নতুন `search_logs` টেবিল,
আর সাইডবারের "Customer Searches" মেনু। unzip থেকে migrate-এর মাঝের সময়টুকুতে সার্চ চলবে (কলাম ছাড়াই
ইনডেক্স বানায়), কিন্তু প্রোডাক্ট সেভ করতে গেলে error আসবে — তাই migrate সঙ্গে সঙ্গেই।

## ডিপ্লয়ের পর চেক

```
curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
```
`build/assets/app-DX1hOxQ2.js` এলে নতুন বিল্ড লাইভ। `app-DqvvibJN.js` এলে unzip হয়নি।

```
php artisan migrate:status | grep -E 'search_terms|search_logs|customer_searches'
```
তিন লাইনেই `Ran` থাকা চাই।

```
curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" https://suglow.com/api/admin/search-log
```
`401` = রুট আছে (লগইন চায়)। `404` = route:cache হয়নি।

তারপর সাইটে সার্চ করুন: `nivia crim`, `ফেস ওয়াশ`, `sanskrin`, `chuler tel` — আসল প্রোডাক্ট আসা চাই।
মোবাইলে সার্চ শিট খুলে `sampu` লিখুন — শ্যাম্পু সাজেশনে আসা চাই।

অ্যাডমিনে **Customer Searches** পেজ খুলুন (সাইডবারে Products-এর পাশে) — আপনার এই সার্চগুলো তালিকায়
আসা চাই; আর কোনো প্রোডাক্ট এডিটে গিয়ে Tags-এর নিচে **Search words** ঘরটা দেখুন। পেজটা ব্রাউজারে ক্লিক
করে দেখা হয়নি (API, মেনু আর বিল্ড টেস্টে ঢাকা) — কোথাও ভুল দেখালে স্ক্রিনশট দিন।

একবার দেখে রাখুন (ঐচ্ছিক):
```
du -sh storage/framework/cache/data
```
সার্চ ইনডেক্স এক জায়গায়ই লেখে (নতুন করে জমে না), কিন্তু পাবলিক রেসপন্স ক্যাশের পুরোনো ফাইল আগে থেকেই
জমে — এটা বড় দেখালে পরের কাজে সপ্তাহে একবার `cache:clear` শিডিউলে দেব।

## মনে করিয়ে দেওয়া

- Customer Searches-এ Guessed/Nothing দেখলে সেই প্রোডাক্টের Search words-এ শব্দটা লিখে দিন — এটাই
  সার্চ শেখানোর উপায়।
- ইনডেক্স প্রতিটি অ্যাডমিন লেখায় (POS বিলসহ) পরের সার্চে নতুন হয়; খরচ এক সেকেন্ডের কম, সমস্যা হবার কথা
  নয়। সার্চ ধীর লাগলে জানান।
- সার্চ পেজে কেউ জাঙ্ক শব্দ ভরলে Customer Searches ভরে যেতে পারে (২,০০০-এ আটকে); এমন দেখলে পরে
  সার্চে throttle বসাব।
