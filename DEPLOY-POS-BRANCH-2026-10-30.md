# DEPLOY — কর্মীর ব্রাঞ্চ অ্যাক্সেস + POS/ক্যাশ ব্রাঞ্চ-ভিত্তিক (POS-BRANCH, 2026-10-30)

ZIP: `suglow-POS-BRANCH-2026-10-30.zip` (পুরো কোডবেস)। নতুন বিল্ড: `app-Dd_FUTFa.js`।
টেস্ট: PHPUnit ৯৯৯/৯৯৯ (৯,২৫১ অ্যাসারশন, ২টা স্কিপ BootApiTest-এর, কারণ এই PC-তে অন্য সেশনের Vite dev server চালু আছে — public/hot zip-এ যায় না), npm ২০৬/২০৬ — সব পাস। নতুন composer প্যাকেজ নেই।
**একটা নতুন মাইগ্রেশন আছে** (`outlet_user` টেবিল + users টেবিলে `can_login` কলাম) — unzip-এর পরপরই
`php artisan migrate --force` চালাতে হবে।

ফোল্ডারে অন্য সেশনগুলোর যা কাজ আছে (SEARCH, CUSTOMER-FOLLOW-UP-V2, BRAND-ADD-FIX ইত্যাদি) সবই এই
zip-এ আছে — এটা তার উপরে আজকের ব্রাঞ্চের কাজ যোগ করে।

## কী বদলেছে

1. **Employees পেজে নতুন দুটো ঘর (Add/Edit ফর্মে):**
   - **Branch access** — যে ব্রাঞ্চগুলোতে এই কর্মী কাজ করবেন সেগুলো টিক দিন। কিছু টিক না দিলে আগের
     মতোই সব ব্রাঞ্চ। তালিকা আর ডিটেইল পেজে "Branches" কলামে দেখা যায়।
   - **Login access** — "Can sign in to the admin panel" (আগের মতো), অথবা **"Sales tracking only"**:
     এই কর্মী POS-এর **Sale By** তালিকায় থাকবেন (বিক্রি তার নামে উঠবে), কিন্তু সাইটে/অ্যাডমিনে লগইন
     করতে পারবেন না। এতে পাসওয়ার্ডও লাগে না। পরে কাউকে "Sales tracking only" করলে তার চালু লগইন
     সঙ্গে সঙ্গে কেটে যায়। তালিকায় রোলের পাশে ছোট "NO LOGIN" ট্যাগ দেখায়।
2. **POS ব্রাঞ্চ-ভিত্তিক:** যে কর্মীকে ব্রাঞ্চ দেওয়া আছে (যেমন `stuff-ramc` → RAMC) তিনি POS খুললে
   শুধু নিজের ব্রাঞ্চই পান। একটা ব্রাঞ্চ হলে সেটা নিজে থেকেই সিলেক্ট হয়ে **লক** থাকে (ড্রপডাউনের জায়গায়
   ব্রাঞ্চের নাম + তালা) — রিলোড লাগে না। একাধিক ব্রাঞ্চ দেওয়া থাকলে ড্রপডাউনে শুধু সেগুলোই।
   **Sale By** তালিকায় শুধু ওই ব্রাঞ্চের লোক (যাদের ওই ব্রাঞ্চ দেওয়া, বা যাদের কোনো ব্রাঞ্চ দেওয়া নেই)।
3. **সার্ভারে তালা:** ব্রাঞ্চ দেওয়া কর্মী অন্য ব্রাঞ্চের id দিয়ে API-তে কিছু করতে গেলে **403** — বিক্রি,
   POS প্রোডাক্ট/স্টক, ক্যাশ পেজের সব কাজ (summary, add, withdraw, count, PIN…), স্টক লুকআপ/অ্যাডজাস্টমেন্ট/
   force total, purchase, store sales report, POS অর্ডার দেখা/Reverse — সবখানে। তালিকাগুলোও (ব্রাঞ্চ, POS
   অর্ডার, স্টক পেজের ব্রাঞ্চ কলাম, ড্যাশবোর্ডের ব্রাঞ্চ সামারি, স্টোর সেলস রিপোর্ট) শুধু নিজের ব্রাঞ্চ দেখায়।
   **Admin রোল আর যাদের ব্রাঞ্চ দেওয়া নেই — আগের মতোই সব দেখেন।**
4. **ক্যাশ ক্যালকুলেশন ব্রাঞ্চ-ভিত্তিক:** ব্রাঞ্চ দেওয়া কর্মী Cash Calculation পেজে শুধু নিজের ব্রাঞ্চের
   ট্যাব পান; "Counted by" তালিকায়ও শুধু ওই ব্রাঞ্চের লোক।
5. **POS আরও মসৃণ:**
   - ব্রাঞ্চের নিচে **"Today at this branch"** — আজ কয়টা বিক্রি হলো; প্রতিটা বিক্রির পর নিজে থেকেই আপডেট
     হয় (রিলোড নেই)। **টাকার অঙ্ক (মোট + Cash/Card/MFS ভাগ) শুধু তারাই দেখেন যাদের
     `cash-calculation_balance` পারমিশন আছে** — ক্যাশিয়ার শুধু সংখ্যা দেখেন, যাতে ক্যাশ গোনা "blind" থাকে।
   - পেমেন্ট উইন্ডো: ক্যাশের ঘরে কার্সর নিজে থেকেই যায়, **Enter** চাপলেই কনফার্ম; **Change due** (ফেরত
     কত) সবুজে দেখায়; টাকা কম হলে "Short by" আর কনফার্ম বাটন বন্ধ থাকে; "Exact"/১০০/৫০০/১০০০-এর
     এক-ট্যাপ বাটন; ফোনে সংখ্যার কিবোর্ড আসে।

## ডিপ্লয়ের পর আপনাকে যা করতে হবে

Employees → `stuff-ramc` → Edit → **Branch access**-এ RAMC টিক → Save। (প্রতিটা ব্রাঞ্চের অ্যাকাউন্টের
জন্য একইভাবে।) `stuff-ramc` যদি **Admin** রোলের হয় তাহলে কাজ করবে না — Admin কখনো সীমাবদ্ধ হয় না;
সেক্ষেত্রে রোল Manager/POS Operator/Stuff করে দরকারি পারমিশন দিন।
POS-এর "Today" স্ট্রিপে টাকার অঙ্ক দেখাতে চাইলে ওই রোলে `cash-calculation_balance` পারমিশন দিন।

## ডিপ্লয় (SSH) — এক লাইনে

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-POS-BRANCH-2026-10-30.zip && rm suglow-POS-BRANCH-2026-10-30.zip && composer dump-autoload && php artisan migrate --force && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up
```

## ডিপ্লয় (SSH) — এক এক করে

আগে phpMyAdmin থেকে ডাটাবেসের একটা export নিয়ে রাখুন (মাইগ্রেশন আছে)।

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-POS-BRANCH-2026-10-30.zip
rm suglow-POS-BRANCH-2026-10-30.zip
composer dump-autoload
php artisan migrate --force
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan up
```

`migrate --force` এই মাইগ্রেশন চালায়: `2026_10_30_000001_add_branch_access_and_login_flag_to_users`
(নতুন `outlet_user` টেবিল, users-এ `can_login` ডিফল্ট ১)। অন্য সেশনের আগের মাইগ্রেশন বাকি থাকলে
সেগুলোও একসাথে চলবে। migrate না চালালে Employees পেজ আর লগইন error দেবে — তাই unzip-এর সঙ্গে সঙ্গেই।

## ডিপ্লয়ের পর চেক

```
curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
```
`build/assets/app-Dd_FUTFa.js` এলে নতুন বিল্ড লাইভ। পুরোনো নাম এলে unzip হয়নি।

```
php artisan migrate:status | grep branch_access
```
লাইনে `Ran` থাকা চাই।

```
curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" "https://suglow.com/api/admin/pos/summary?outlet_id=1"
```
`401` = নতুন রুট আছে (লগইন চায়)। `404` = route:cache হয়নি।

তারপর: Employees-এ `stuff-ramc` এডিট করে RAMC টিক দিন → ওই অ্যাকাউন্টে লগইন করে POS খুলুন — ব্রাঞ্চের
জায়গায় "RAMC" লক করা দেখা চাই, প্রোডাক্টের স্টক RAMC-এর, Sale By-তে RAMC-এর লোক, নিচে "Today at this
branch"। একটা বিক্রি করুন — স্ট্রিপের সংখ্যা নিজে বাড়া চাই। Cash Calculation পেজে শুধু RAMC ট্যাব।

পেজগুলো ব্রাউজারে ক্লিক করে দেখা হয়নি (API, কম্পোনেন্ট লজিক আর টেমপ্লেট কম্পাইল টেস্টে ঢাকা) — কোথাও ভুল
দেখালে স্ক্রিনশট দিন।
