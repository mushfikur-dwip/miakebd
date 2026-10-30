# DEPLOY — অডিটের ১৭টি বাগ + POS/Stock পারমিশন ফিক্স (BUGFIX, 2026-10-24)

ZIP: `suglow-BUGFIX-2026-10-24.zip` (পুরো কোডবেস)। **ডাটাবেস মাইগ্রেশন আছে** — `otps` ও
`password_reset_tokens` টেবিলে নতুন `proof` কলাম — তাই এবার `php artisan migrate --force` লাগবে।
নতুন composer প্যাকেজ নেই। নতুন বিল্ড: `app-BPAFw_jx.js`।
টেস্ট: PHPUnit ৮৭৭/৮৭৭ পাস। npm ১৯৭/২০১ — বাকি ৪টা অন্য সেশনের নতুন লেখা টেস্ট (Customer Follow-up ও Customer
Message-এর পরের ফিচার, `customerFollowUp.test.js` / `customerMessageAudience.test.js`), যার কোড এখনো লেখা হয়নি;
এই zip-এর কোনো ফিক্সের সাথে সম্পর্ক নেই।

## সিকিউরিটি (P1)

1. **স্টাফ অ্যাডমিনের পাসওয়ার্ড বদলাতে পারত।** অ্যাডমিন প্যানেলের Customers পেজের এন্ডপয়েন্টগুলো যে-কোনো
   user id নিত, আর "এটা কাস্টমার তো?" চেকটা ছিল ধ্রুবকের সাথে ধ্রুবকের তুলনা (সব সময় সত্য)। এখন টার্গেট
   অ্যাকাউন্টের আসল রোল দেখা হয়: **শুধু Customer রোল** থাকলেই প্রোফাইল/পাসওয়ার্ড/ছবি/ডিলিট/দেখা যায়;
   অ্যাডমিন, ম্যানেজার, স্টাফ — সবার জন্য 422 "permission denied"। (`CustomerService`)
2. **ভেরিফাই করা OTP অন্য সেশন থেকে ব্যবহার করা যেত।** কোড ভেরিফাই হলে শুধু একটা ফ্ল্যাগ বসত, আর পরের
   ধাপগুলো (register, login-verify, reset-password) শুধু ফ্ল্যাগ দেখত — মাঝের সময়ে নম্বর জানা যে-কেউ লগইন
   টোকেন নিতে বা পাসওয়ার্ড বদলাতে পারত। এখন verify-phone / verify-email একটা **one-time `proof`** ফেরত
   দেয় (ডাটাবেসে শুধু তার হ্যাশ থাকে); register, login-verify ও reset-password সেটা ছাড়া চলে না; শেষ ধাপে
   হ্যাশ মিলিয়ে row মুছে ফেলা হয়, তাই একই proof দুইবার কাজ করে না (রেস হলেও একটাই জেতে)। ফ্রন্টএন্ড
   (সাইনআপ ভেরিফাই ও রিসেট স্ক্রিন) proof নিজেই পাঠায়। (`App\Support\OtpProof`, মাইগ্রেশন
   `2026_10_24_000002_add_proof_to_otp_tables`)
3. **ফোন ভেরিফিকেশন বন্ধ থাকলে অন্যের গেস্ট অ্যাকাউন্ট দখল।** কারও নম্বর দিয়ে নিজের ইমেইল-পাসওয়ার্ডে সাইনআপ
   করলে তার গেস্ট অ্যাকাউন্ট ও অর্ডার-হিস্ট্রি হাতে এসে যেত। এখন গেস্ট row শুধু **কোডে প্রমাণিত নম্বরে** (উপরের
   proof) মার্জ হয়; না হলে সাইনআপ আলাদা অ্যাকাউন্ট পায়, গেস্ট row ও তার অর্ডার যেমন ছিল তেমনই থাকে।
4. **ওয়ালেট এক অর্ডারে দুইবার কাটা যেত।** পেমেন্ট পেজ খোলা ব্রাউজার থেকে ফর্ম আবার সাবমিট করলে পেইড অর্ডারেও
   আবার ডেবিট হত (৫০০→৪০০→৩০০, ট্রানজ্যাকশন একটাই)। এখন (ক) `PaymentController` পেইড অর্ডারের পেমেন্ট
   সাবমিট নিলেই অর্ডার পেজে ফেরায় — সব গেটওয়ের জন্য; (খ) ওয়ালেট গেটওয়ে অর্ডার row লক করে পেইড/active/
   ট্রানজ্যাকশন আছে কি না আবার দেখে, থাকলে কিছুই কাটে না।
5. **ওয়ালেটে পুরো টাকা দিয়ে চেকআউট মাঝপথে ছাড়লে টাকা হারানো।** আগে অর্ডারটা শুধু success পেজে active হত;
   পেজ না খুললে inactive পড়ে থাকত, পরের চেকআউট সেটা মুছে দিত — টাকা কাটা, ফেরত নেই। এখন ডেবিটের মুহূর্তেই
   অর্ডার **active + PAID**, স্টক কাটা (গেটওয়ের success-এর মতোই)। আর আগের কোডের রেখে-যাওয়া পুরনো inactive
   ওয়ালেট অর্ডার পরের চেকআউটে মুছে যাওয়ার সময় **টাকা ফেরত** দেয়, লেজারে `cash_back` (+) লাইনসহ।
6. **স্টক প্রটেকশন থাকলেও ওভারসেলিং (COD)।** ১টা স্টকে দুই কাস্টমার আগে ড্রাফট করে রাখলে দুজনের COD কনফার্মই
   নেওয়া হত, স্টক −১। এখন COD কনফার্মে অর্ডার ও প্রোডাক্টের row লক করে স্টক **আবার** চেক হয় (বিদ্যমান
   `StockGuard` দিয়ে); "stock cannot be zero" সুইচ অন থাকলে দ্বিতীয় কনফার্ম রিফিউজ — অর্ডার ড্রাফটই থাকে,
   কাস্টমার পেমেন্ট পেজে ফিরে এরর দেখে। সুইচ অফ থাকলে আগের মতোই যায় (স্টক পেজে "billed beyond stock")।

## অন্যান্য (P2)

7. **idle-expired টোকেন refresh করা যেত** → `/api/refresh-token` এখন idle-expiry দেখে, মেয়াদোত্তীর্ণ টোকেন
   মুছে 422 দেয়।
8. **নতুন রিভিউ লিখলে পুরনোটা overwrite** → রিভিউ A-র এডিট ছেড়ে গেলে স্টোরে A-র id থেকে যেত। এখন ফর্ম খোলা ও
   বন্ধ হওয়ার সময় এডিট-স্টেট রিসেট হয়।
9. **ছবিওয়ালা রিভিউ এডিটে 422** → পুরনো ছবির URL আপলোড হিসেবে যেত। এখন শুধু নতুন বাছা File-ই পাঠানো হয়
   (পুরনো ছবি আগের মতো আলাদা add/remove এন্ডপয়েন্টে)।
10. **ক্যাটাগরি/ব্র্যান্ড/সার্চ বদলালে পুরনো ফিল্টার থেকে যেত** (পেজ নম্বর, দাম, ভ্যারিয়েশন) → নতুন লিস্টিং
    page 1, দাম/ভ্যারিয়েশন/ব্র্যান্ড টিক পরিষ্কার করে শুরু হয়।
11. **রিটার্ন রিকোয়েস্টে "Select All" একই প্রোডাক্টের এক ভ্যারিয়েন্ট ফেলে দিত** → লাইন এখন প্রোডাক্ট + ভ্যারিয়েশন
    দিয়ে মেলানো হয় (quantity বদলও ঠিক লাইনে লাগে)।
12. **মোবাইল মেনুর Best Selling / New Arrivals / Special Offers কোনো ফিল্টার করত না** → Best Selling →
    `/most-popular`, Special Offers → `/offers`, New Arrivals → `/product?sort=newest` (লিস্টিং এখন `?sort=`
    পড়ে)।
13. **Maximum purchase quantity বাইপাস** → লিমিট এখন প্রোডাক্ট-প্রতি মোট quantity-র উপর, লাইন-প্রতি নয়।
14. **inactive/ডিলিট প্রোডাক্ট অর্ডার হত** → চেকআউটে ও COD কনফার্মে 422 ("no longer available")।
15. **ব্লগ সেভ "failed" দেখায় কিন্তু পোস্ট সেভ হয়ে যায়** → ট্যাগ আগে ভ্যালিডেট, পোস্ট + ট্যাগ এক ট্রানজ্যাকশনে;
    ট্যাগ না থাকলে কিছুই সেভ হয় না (422 "concern/tag no longer exists")।
16. **ড্যাশবোর্ড daily average ভুল** → দিন গোনা inclusive (১–২ তারিখ = ২ দিন); এক দিনের রেঞ্জ আর special-case না।
17. **হোমপেজ ও অন্য পেজের meta description** এ এখনও "Imported from Malaysia, Thailand & Indonesia" ছিল
    (সিবলিং সেশনের নোটে "found, not fixed") → এখন "South Korea, Japan, Malaysia, Thailand & Indonesia"
    (`master.blade.php` ২ জায়গা + `RootController`)।
18. **pos / stock পারমিশনওয়ালা স্টাফ পুরো কাজ করতে পারত না।** দুটো লিস্ট অন্য পারমিশন চাইত, পেজ 403 চুপচাপ গিলে
    ফাঁকা ড্রপডাউন দেখাত:
    - **ব্রাঞ্চ লিস্ট** (`/api/admin/setting/outlet`) শুধু `settings` চাইত → POS, POS Orders, Stock, Stock
      Adjustment, Purchase, Store Sales Report — সব পেজে ব্রাঞ্চ ড্রপডাউন ফাঁকা। এখন `settings|pos|pos-orders|
      stock|purchase|store-sales-report` যে-কোনোটায় পড়া যায় (এই তথ্য স্টোরফ্রন্টে এমনিতেই পাবলিক)। ব্রাঞ্চ
      তৈরি/এডিট/ডিলিট আগের মতোই শুধু `settings`।
    - **POS-এর কাস্টমার বক্স** (`/api/admin/users`) শুধু `customers` চাইত → কাস্টমার নেই, বিক্রিও নেই। এখন
      `pos` বা `pos-orders` থাকলেও আসে; কিন্তু `customers` পারমিশন না থাকলে লিস্টে **শুধু কাস্টমার** — স্টাফ/
      অ্যাডমিন অ্যাকাউন্ট কখনো না।
    - বাকি সব POS ও Stock এন্ডপয়েন্ট আগে থেকেই `pos` / `stock` দিয়ে খোলা ছিল (প্রোডাক্ট, ক্যাটাগরি, ব্র্যান্ড,
      ভ্যারিয়েশন, স্টক লিস্ট/এডিট/অ্যাডজাস্টমেন্ট)। **PIN-লক কাজ আগের মতোই PIN চায়:** stock-cannot-be-zero সুইচ,
      force total correction, POS sale reverse ও payment method change।
    (`OutletController`, `SimpleUserController`; টেস্ট `PosBranchListTest`, `PosCustomerPickerTest`)
19. **স্টাফকে stock পারমিশন দিলেও Stock পেজ দেখাত না।** অ্যাডমিনের সাইডবার মেনু আর কোন পেজ খোলা যাবে — দুটোই
    ব্রাউজারে আসত শুধু **লগইনের সময়**, তারপর ব্রাউজারেই সেভ থাকত। মালিক রোলে নতুন পারমিশন দিলে, আগে থেকে লগইন
    করা স্টাফ পুরনো মেনুই দেখত — রিলোড করলেও না, শুধু লগআউট-লগইনে ঠিক হত। সার্ভারের দিক ঠিক ছিল (রোল সেভ হলে
    পারমিশন ক্যাশও মুছে যায়)। এখন:
    - নতুন `GET /api/profile/access` — বর্তমান মেনু ও পারমিশন, লগইনের মতো করেই বানানো।
    - অ্যাডমিন পেজ প্রতি লোডে একবার এটা আনে (ব্যাকগ্রাউন্ডে, পেজ আটকায় না); মেনু সাথে সাথে আপডেট হয়।
    - কোনো পেজ "অনুমতি নেই" হলে এরর দেখানোর আগে সার্ভারকে আরেকবার জিজ্ঞেস করে।
    - পারমিশন কেড়ে নিলেও একইভাবে মেনু থেকে সরে যায় (API আগের মতোই রিফিউজ করে)।
    (`ProfileController::access`, `services/accessRefresh.js`, `router/index.js`, store `authAccess`; টেস্ট
    `StaffAccessRefreshTest`, `tests/js/accessRefresh.test.js`)

20. **Customer Follow-up খুললে 404।** লাইভে API আছে (`/api/admin/customer-follow-up` → 401, মানে রুট আছে, লগইন
    চায়) আর সাইডবার লিংকও আছে, কিন্তু লাইভ JavaScript (`app-ILF0BSBg.js`)-এ ওই পেজের রুটই নেই — তাই অ্যাপ নিজের
    "404 not found" দেখায়। কারণ: আগের BUGFIX zip-এর বিল্ড (`npm run build`) হয়েছিল Follow-up সেশন তাদের Vue পেজ
    যোগ করার **আগে**, কিন্তু zip-এ তাদের PHP আর মেনু ঢুকে গিয়েছিল। এই zip-এর বিল্ড `app-BPAFw_jx.js`-এ পেজটা আছে।
    আর যেন না হয়:
    - `make-zip.ps1` এখন রিফিউজ করে যদি `resources/js`, `resources/css` বা vite/tailwind/postcss কনফিগের কোনো
      ফাইল শেষ বিল্ডের চেয়ে নতুন হয় ("run npm run build first")।
    - নতুন টেস্ট `tests/js/adminMenuRoutes.test.js`: সাইডবারের প্রতিটা লিংকের (seeder + মাইগ্রেশন) জন্য Vue রুট
      থাকতেই হবে, আর প্রতিটা রুট মডিউল রাউটারে রেজিস্টার্ড।

## নোটে ছিল, করা হয়নি

- কুকি নোটিশের **Decline** বোতাম পছন্দ সেভ করে কিন্তু পিক্সেল থামায় না — নোটে লেখা "আলাদা কাজ লাগবে"; নোটিশ
  এখন বন্ধ, তাই কারও উপর প্রভাব নেই। আলাদা টাস্কে করা ভালো (পিক্সেল সার্ভার-সাইডে ইনজেক্ট হয়)।
- অনলাইন পেমেন্ট মাস্টার সুইচ OFF — এটা সেটিং, বাগ নয়।

## সাবধান

- **এই zip-এ শেয়ার্ড ওয়ার্কিং ট্রি-র অন্য সেশনগুলোর আনকমিটেড কাজও যাচ্ছে** (যা এখন ট্রিতে আছে): SMS
  campaign audience (+ তার মাইগ্রেশন `add_audience_to_sms_campaigns_table`), Customer Follow-up পেজ (+ মাইগ্রেশন),
  auth পেজের অ্যানিমেটেড আর্ট, shop fixes (DEPLOY-SHOP-FIXES / DEPLOY-AUTH-ANIMATED নোট দেখুন)। PHPUnit
  পুরো সুইট পাস করেছে, কিন্তু ওই কাজ শেষ কি না সেই সেশনগুলো জানে।
- `migrate --force` চালালে ওই মাইগ্রেশনগুলোও চলবে।
- ডিপ্লয়ের পর যে ট্যাবে পুরনো JS খোলা, সেখানে সাইনআপ-OTP / পাসওয়ার্ড-রিসেট proof ছাড়া যাবে → 422। রিলোড
  করলেই ঠিক। চলমান চেকআউটে প্রভাব নেই।

## ডিপ্লয় (SSH) — এক লাইনে

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-BUGFIX-2026-10-24.zip && rm suglow-BUGFIX-2026-10-24.zip && composer dump-autoload && php artisan migrate --force && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up
```

## ডিপ্লয় (SSH) — এক এক করে

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-BUGFIX-2026-10-24.zip
rm suglow-BUGFIX-2026-10-24.zip
composer dump-autoload
php artisan migrate --force
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan up
```

## ডিপ্লয়ের পর চেক

```
curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
```
`build/assets/app-BPAFw_jx.js` এলে নতুন বিল্ড লাইভ। অন্য নাম এলে unzip হয়নি।

```
curl -s https://suglow.com/build/assets/app-BPAFw_jx.js | grep -c customer-follow-up
```
`1` এলে Customer Follow-up পেজ লাইভ বিল্ডে আছে (আগেরটায় `0`)।

```
curl -s https://suglow.com/ | grep -o 'Imported from [^.]*' | head -1
```
`Imported from South Korea, Japan, Malaysia, Thailand &amp; Indonesia` আসবে।

```
php artisan migrate:status | grep -E 'add_proof_to_otp_tables|add_audience_to_sms_campaigns'
```
দুটোই `Ran` দেখাবে।

হাতে চেক (৫ মিনিট):
1. নতুন নম্বর দিয়ে **সাইনআপ** (OTP সহ) → কোড দিলে অ্যাকাউন্ট তৈরি + লগইন হবে। **Forgot password** → কোড →
   নতুন পাসওয়ার্ড → লগইন। (proof ফ্লো ঠিক আছে কি না)
2. স্টাফ অ্যাকাউন্টে (শুধু customers পারমিশন) অ্যাডমিন ড্যাশবোর্ড → Customers → অ্যাডমিন user-এর change
   password → 422 "permission denied"। সাধারণ কাস্টমারে আগের মতো কাজ করবে।
3. ড্যাশবোর্ডে ২ দিনের রেঞ্জ দিলে avg/day = total ÷ 2।
4. ওয়ালেট ব্যালেন্সওয়ালা কাস্টমারে একটা অর্ডার ওয়ালেট দিয়ে কনফার্ম → Order history-তে সাথে সাথেই PAID; ব্যালেন্স
   একবারই কাটা; পেমেন্ট পেজে Back করে আবার সাবমিট করলে আর কাটে না।
5. Manager অ্যাকাউন্টে (pos + stock পারমিশন, settings/customers নেই) লগইন → POS → ব্রাঞ্চ ড্রপডাউনে ব্রাঞ্চ
   দেখা যাবে ও সিলেক্ট হবে, কাস্টমার বক্সে কাস্টমার আসবে, একটা বিক্রি করা যাবে। Stock পেজে ব্রাঞ্চ ফিল্টার কাজ
   করবে, স্টক এডিট/অ্যাডজাস্টমেন্ট করা যাবে; সুইচ ও force total-এ PIN চাইবে।
6. স্টাফ লগইন অবস্থায় থাকুক → মালিক Settings → Role & Permissions-এ ওই রোলে Stock টিক দিয়ে সেভ → স্টাফ পেজ
   রিলোড (F5) করলেই সাইডবারে Product & Stock → Stock আসবে, পেজ খুলবে। লগআউট লাগবে না।
   **ডিপ্লয়ের পর প্রথমবার:** নতুন JS লোড হতে স্টাফদের একবার রিলোড করতে হবে।
