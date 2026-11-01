# DEPLOY — POS স্প্লিট পেমেন্ট: এক বিক্রিতে নগদ + কার্ড / MFS / অন্যান্য (POS-SPLIT-PAYMENT, 2026-10-31)

ZIP: `suglow-POS-SPLIT-PAYMENT-2026-10-31.zip` (পুরো কোডবেস)। নতুন বিল্ড: `app-D6DMghwk.js`।
টেস্ট (পরিষ্কার কপিতে): PHPUnit ১০৫০/১০৫০ (৯,৭১৬ অ্যাসারশন), npm ২২৪/২২৪ — সব পাস। নতুন composer প্যাকেজ নেই।
**নতুন মাইগ্রেশন আছে:** `pos_payments` টেবিল → `php artisan migrate --force` লাগবে (আগে phpMyAdmin থেকে DB export নিয়ে রাখুন)।

## কোন zip-এর উপরে বানানো (চেইন)

লাইভে এখন `suglow-POS-STOCK-2026-10-31.zip` (`app-BfZR-3ND.js`, 2026-10-31 রাতে deploy হয়েছে)। এই zip বানানো
হয়েছে ঠিক সেই POS-STOCK zip-এর পরিষ্কার কপির উপরে — তাই POS-STOCK-এর সব কাজ এর ভেতরেই আছে, আর এটা সোজা
লাইভের উপরে deploy করা যায়।

- এই zip deploy করার **পরে আর কখনো POS-STOCK deploy করবেন না** — করলে স্প্লিট পেমেন্ট মুছে যাবে, কিন্তু
  `pos_payments` টেবিল থেকে যাবে।
- আজকের বাকি দুটো zip এই zip-এর **পরে**, এই ক্রমে: `suglow-ADMIN-AUDIT-2026-10-31.zip` (স্টক/ক্যাশ/কাস্টমার অডিট —
  POS-SPLIT-এর উপরে বানানো), তারপর `suglow-STOCK-SCAN-2026-10-31.zip` (স্টক পেজের স্ক্যান ঘরের ছোট বদল —
  ADMIN-AUDIT-এর উপরে বানানো)। সব zip পুরো কোডবেস, তাই সবশেষে যেটা deploy হয় সেটাই সার্ভারের কোড ঠিক করে; ওই
  দুটো zip-এর ভেতরেও স্প্লিট পেমেন্ট থাকবে, তাই ওগুলোতেও `php artisan migrate --force` থাকবে।

## কী বদলেছে

1. **POS পেমেন্ট উইন্ডো:** Cash / Card / MFS / Other ট্যাবের নিচে **"Split payment"** টিক বক্স। টিক দিলে চারটা সারি
   আসে — Cash, Card, MFS, Other — প্রতিটায় কত টাকা। টাকা লিখলেই Card-এ শেষ ৪ ডিজিট, MFS-এ Transaction ID,
   Other-এ নোটের ঘর আসে। প্রতিটা সারির পাশে **Rest** বোতাম: যত টাকা এখনো বাকি, সেটা ওই সারিতে বসায়
   (যেমন কার্ডে ৩০০০ লিখে Cash-এর Rest চাপলে বাকি ২৫৮৯ নগদে চলে যায়)। নিচে লাইভ হিসাব:
   **Remaining** (কমলা), **✓ Adds up to the total** (সবুজ), **Over by** (লাল)।
2. **নগদ অংশের ভাংতি:** নগদ অংশ থাকলে **Cash received** ঘর (নগদ অংশ দিয়ে আগে থেকে ভরা; Exact / ১০০ / ৫০০ / ১০০০
   টাকার নোটের চিপ) আর **Change due** — ভাংতি শুধু নগদ অংশের উপর হিসাব হয়, কার্ড/MFS-এর টাকার উপর না।
   স্ক্রিনের নাম্বার প্যাড যে ঘরে শেষ টাচ করা হয়েছে সেখানে লেখে।
3. **Confirm** তখনই চালু হয় যখন অংশগুলো মোট টাকার সমান, প্রতিটা নন-ক্যাশ অংশের রেফারেন্স দেওয়া, আর Cash received
   নগদ অংশের চেয়ে কম না। একটা মাত্র সারিতে পুরো টাকা দিলে সেটা স্প্লিট না — ওই একটা মেথড হিসেবেই যায়।
4. **সার্ভারও আবার হিসাব মেলায়** (`App\Support\PosTenders`): যোগফল মোটের সাথে ০.০১ টাকার মধ্যে না মিললে (কত কম /
   কত বেশি বলে), কোনো মেথড দুবার থাকলে, অন্তত দুটো অংশ না থাকলে, কার্ডের ৪ ডিজিট / TrxID / নোট না থাকলে, বা নগদ
   কম নেওয়া হলে — 422, কিছুই সেভ হয় না। স্প্লিট বিক্রিতে `pos_payment_method = 25 (Split)`, অংশগুলো
   `pos_payments` টেবিলে; অর্ডারের নোটে পড়ার মতো সারাংশ ("Cash 2589.00৳ + Card 3000.00৳ (1234)")।
5. **Cash Calculation ঠিক ঠিক মেলে:** স্প্লিটের নগদ অংশ **Cash drawer**-এ, কার্ড অংশ **Card (POS)**-এ, MFS অংশ
   **MFS payment (POS)**-এ — একই বিক্রির এক মুভমেন্টে (একই group_ref)। দিনের ও মাসের Cash / Card / MFS / Other
   ভাগে স্প্লিটের অংশগুলো যার যার মেথডে যোগ হয়, তাই **Cash + Card + MFS + Other = Total** থাকে। "Other" অংশ আগের
   মতোই কোনো অ্যাকাউন্টে যায় না (শুধু বিক্রির ভাগে দেখায়)। পুরোনো যেসব বিক্রিতে মেথড লেখা ছিল না সেগুলো আগের
   মতোই শুধু মোটে থাকে।
6. **Reverse** স্প্লিট বিক্রিতে আগের মতোই (ব্রাঞ্চ পিন): দুই অ্যাকাউন্ট থেকেই টাকা ফেরত যায়, স্টক ফেরে, রেকর্ডে
   "Split (…)" থাকে। **Change payment method**-এ এখন **Split** অপশন (পেমেন্ট-মেথড পিন): স্প্লিট → একটা মেথড,
   একটা মেথড → স্প্লিট, বা স্প্লিটের অংশ বদল — টাকা মেথড-মুভ (POS_METHOD_IN/OUT) হিসেবে সরে, বিক্রি ফেরত হিসেবে
   না; একই অংশ আবার দিলে refuse। Telegram অ্যালার্ট ও অর্ডার পেজের ইতিহাসে "Split (…) → Cash" লেখা আসে।
7. **রসিদ:** Payment Type: Split, তার নিচে প্রতিটা অংশ আলাদা লাইনে (Cash 2589.00৳, Card (1234) 3000.00৳), তারপর
   Received ও Change। POS Orders → অর্ডার পেজে অংশগুলো দেখায়। Sales Report ও Store Sales Report-এর তালিকায়
   "Split"-এর নিচে ছোট করে ভাগ; Excel / PDF এক্সপোর্টে "Split (Cash … + Card … (1234))"; নতুন POS অর্ডারের
   Telegram বার্তায়ও তাই।
8. ভাষা: en / bn / ar-এ নতুন লেবেল (split, split_payment, split_help, remaining, rest_amount, adds_up, over_by,
   cash_received); `lang/*/posPaymentMethod.php`-এ Split / স্প্লিট / مقسّم।

## Deploy (SSH) — এক ক্লিকে

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-POS-SPLIT-PAYMENT-2026-10-31.zip && rm suglow-POS-SPLIT-PAYMENT-2026-10-31.zip && composer dump-autoload && php artisan optimize:clear && php artisan migrate --force && php artisan route:cache && php artisan view:cache ; php artisan up
```

## Deploy (SSH) — লাইন ধরে ধরে

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-POS-SPLIT-PAYMENT-2026-10-31.zip
rm suglow-POS-SPLIT-PAYMENT-2026-10-31.zip
composer dump-autoload
php artisan optimize:clear
php artisan migrate --force
php artisan route:cache
php artisan view:cache
php artisan up
```

(`bash scripts/deploy.sh` চালাবেন না — হোস্টিংয়ে sodium নেই; `config:cache` / `optimize` / `storage:link`-ও না।)

## Deploy-এর পরে যাচাই

- `curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1` → `app-D6DMghwk.js` এলে নতুন বিল্ড লাইভ।
- `curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" https://suglow.com/api/admin/pos-order` → `401` = রুট ক্যাশ ঠিক আছে (404 হলে `php artisan route:cache` আবার)।
- `curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" "https://suglow.com/api/admin/pos/summary?outlet_id=1"` → `404` = POS-STOCK-এর অংশও লাইভ (রুটটা সরানো); `401` এলে পুরোনো রুট ক্যাশ রয়ে গেছে।
- phpMyAdmin-এ `pos_payments` টেবিল আছে কি না (মাইগ্রেশন চলেছে)।
- টিলে একটা ছোট স্প্লিট বিক্রি করুন (যেমন ১০০ কার্ড + Rest নগদ): রসিদে দুই অংশ ও Change দেখাবে; Cash Calculation
  পেজে আজকের Cash ও Card ভাগে ঠিক ঠিক যোগ হবে; দরকার হলে POS Orders থেকে Reverse (ব্রাঞ্চ পিন) করে ফেরত নিন — দুই
  অ্যাকাউন্ট থেকেই টাকা ফেরত যাবে।
