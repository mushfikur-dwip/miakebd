# DEPLOY — POS থেকে "Today at this branch" সরানো + স্টক পেজে Sort by + স্ক্যানের পর ঘর খালি (POS-STOCK, 2026-10-31)

ZIP: `suglow-POS-STOCK-2026-10-31.zip` (পুরো কোডবেস)। নতুন বিল্ড: `app-BfZR-3ND.js`।
টেস্ট: PHPUnit ১০২৩/১০২৩ (৯,৫৩২ অ্যাসারশন, কোনো স্কিপ নেই), npm ২১৫/২১৫ — সব পাস। নতুন composer প্যাকেজ নেই। **নতুন মাইগ্রেশন নেই।**

লাইভে এখন `suglow-RANGPUR-KOREAN-V2-2026-10-30.zip` (`app-DbsjXKgM.js`)। এই zip ঠিক সেটার উপরে শুধু আজকের
এই কাজটা যোগ করে — কমিট `2fc5607`-এর পরিষ্কার কপি থেকে বানানো। একই ফোল্ডারে এখন অন্য দুটো সেশনের অসমাপ্ত কাজ
চলছে (POS split payment — নতুন মাইগ্রেশনসহ, আর স্টক/ক্যাশ অডিট) — সেগুলো **এই zip-এ নেই**।

## কী বদলেছে

1. **POS:** Sale By-এর নিচের **"TODAY AT THIS BRANCH"** ঘরটা (আজকের বিক্রির সংখ্যা, মোট টাকা, Cash/Card/MFS)
   সরানো হয়েছে। আজকের হিসাব আগের মতোই **Cash Calculation** পেজে আছে (Today's sale, কয়টা বিক্রি, লাভ,
   Cash/Card/MFS ভাগ, মাসের হিসাব) — ওই পেজে কোনো বদল নেই। ঘরটার জন্য বানানো API (`api/admin/pos/summary`)-ও
   সরানো হয়েছে, আর কেউ ওটা ব্যবহার করত না।
2. **স্টক পেজে "Sort by":** Filter বোতামের পাশে — **Newest first** (আগের মতো, ডিফল্ট), **Stock: low to high**,
   **Stock: high to low**, **Name: A to Z**। সার্ভার পুরো তালিকা সাজিয়ে তারপর পাতা ভাগ করে, তাই "low to high"-এর
   প্রথম পাতায় পুরো দোকানের সবচেয়ে কম স্টকের প্রোডাক্টগুলো আসে। ব্রাঞ্চ ফিল্টার দিলে সেই ব্রাঞ্চের সংখ্যা ধরে
   সাজায়। Excel export-ও একই ক্রমে আসে।
3. **স্টক পেজের স্ক্যান ঘর:** বারকোড স্ক্যান করে প্রোডাক্ট পেলে ঘরটা **খালি হয়ে যায়** — পরের স্ক্যান সোজা করা
   যায়, আগের কোড মুছতে হয় না। যে কোডের প্রোডাক্ট দেখাচ্ছে সেটা ঘরের পাশে ছোট একটা চিপে থাকে; চিপের ✕ চাপলে
   পুরো তালিকা ফিরে আসে। প্রোডাক্ট **না পেলে** কোডটা ঘরেই থাকে, যাতে দেখে ঠিক করা যায়।
4. **"Stock Cannot Be Zero: On" বোতামের তালা আইকন** এতদিন ফাঁকা দেখাত (Iconly ফন্টে বন্ধ তালা নেই) — এখন
   POS-এর মতো Font Awesome-এর তালা।

POS-এর **Barcode** ঘরটা কোড অনুযায়ী আগে থেকেই প্রোডাক্ট পেলে খালি হয়ে যায়, তাই ওখানে বদল লাগেনি।
POS-এ যদি স্ক্যানের পর কোড থেকে যায়, একটা স্ক্রিনশট দিন — তখন ওটা দেখব।

## ডিপ্লয় (SSH) — এক লাইনে

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-POS-STOCK-2026-10-31.zip && rm suglow-POS-STOCK-2026-10-31.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up
```

## ডিপ্লয় (SSH) — এক এক করে

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-POS-STOCK-2026-10-31.zip
rm suglow-POS-STOCK-2026-10-31.zip
composer dump-autoload
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan up
```

(এবার `migrate --force` নেই — নতুন মাইগ্রেশন নেই। `config:cache` / `optimize` / `storage:link` কখনো চালাবেন না।)

## ডিপ্লয়ের পর চেক

```
curl -s -A "Mozilla/5.0" https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
```
`build/assets/app-BfZR-3ND.js` এলে নতুন বিল্ড লাইভ। `app-DbsjXKgM.js` এলে unzip হয়নি।

```
curl -s -o /dev/null -w "%{http_code}\n" -A "Mozilla/5.0" -H "Accept: application/json" "https://suglow.com/api/admin/pos/summary?outlet_id=1"
```
`404` = নতুন রুট বসেছে (POS-এর পুরনো সামারি রুট নেই)। `401` = `route:cache` আবার চলেনি।

```
grep -c "byStock" app/Services/StockService.php
```
`4` এলে নতুন স্টক-সাজানোর কোড বসেছে। `0` এলে unzip হয়নি।

তারপর অ্যাডমিনে:
- **POS** খুলুন — Sale By-এর নিচে "TODAY AT THIS BRANCH" ঘরটা আর থাকবে না।
- **Cash Calculation** — আজকের বিক্রি আগের মতো দেখাবে।
- **Stock** — Filter-এর পাশে **Sort by** → "Stock: low to high" দিন, সবচেয়ে কম স্টক আগে আসবে। একটা প্রোডাক্টের
  বারকোড স্ক্যান করুন — প্রোডাক্টটা দেখাবে, ঘর খালি হবে, কোডটা পাশের চিপে থাকবে; ✕ চাপলে পুরো তালিকা।
  "Stock Cannot Be Zero: On" বোতামে তালার ছবি দেখা যাবে।

পেজগুলো আসল Chrome-এ (headless) নকল API দিয়ে চালিয়ে দেখা হয়েছে — ১৩৬৬px, ১৯২০px আর বাংলায়
হেডার কোথাও বাইরে যায় না; Sort by, স্ক্যান খুঁজে পাওয়া/না পাওয়া, চিপের ✕ — ৩১টা চেক পাস। লাইভ ডাটাবেসে
লগইন করে দেখা হয়নি — কোথাও অন্যরকম দেখালে স্ক্রিনশট দিন।
