# DEPLOY — স্টক পেজ: স্ক্যানের পর আগের কোড আর দেখাবে না (STOCK-SCAN, 2026-10-31)

> **⚠ এই zip আর ডিপ্লয় করবেন না (13:30)।** `suglow-ADMIN-AUDIT-2026-10-31.zip` (`app-BEe1nwJw.js`) এখন লাইভ, আর তাতে এই
> বদল (চিপ সরানো) আগেই আছে — লাইভ স্টক পেজে চিপ নেই। এটা এখন দিলে অডিটের সব কাজ মুছে যাবে। তাই zip-টার নাম বদলে
> `suglow-STOCK-SCAN-2026-10-31.SUPERSEDED-do-not-deploy.zip` করা হয়েছে (SUPERSEDED); নিচের কমান্ডগুলো শুধু রেকর্ডের জন্য।

ZIP: `suglow-STOCK-SCAN-2026-10-31.zip` (পুরো কোডবেস)। নতুন বিল্ড: `app-DdvcmD38.js`।
টেস্ট (পরিষ্কার কপিতে, এই zip-এর কোড দিয়ে): PHPUnit ১০৫০/১০৫০ (৯,৭১৬ অ্যাসারশন, কোনো স্কিপ নেই), npm ২২৫/২২৫ — সব পাস। নতুন composer প্যাকেজ নেই।

**ডিপ্লয়ের ক্রম:** POS-STOCK (লাইভ) → POS-SPLIT → **এই STOCK-SCAN** → ADMIN-AUDIT।
এই zip `suglow-POS-SPLIT-PAYMENT-2026-10-31.zip`-এর উপরে বানানো (সেটা লাইভ POS-STOCK-এর উপরে)। প্রতিটা zip পুরো
কোডবেস, তাই শেষে যেটা ডিপ্লয় হয় সেটাই সার্ভারে থাকে। **এটা দিলে POS split payment আর এই বদল দুটোই লাইভ হয় —
আলাদা করে POS-SPLIT দেওয়ার দরকার নেই।** স্টক/ক্যাশ/কাস্টমার অডিটের zip (`suglow-ADMIN-AUDIT-2026-10-31.zip`)
এটার উপরে বানানো হচ্ছে — ওটা এলে **এটার পরে** দেবেন। এর পরে POS-SPLIT বা POS-STOCK zip আর দেবেন না, দিলে স্টক
পেজের পুরনো চিপ ফিরে আসবে।

এই নোট লেখার সময় (13:10) লাইভে POS-SPLIT (`app-D6DMghwk.js`) — অর্থাৎ এই zip ঠিক লাইভ কোডের উপরে বসে। POS-SPLIT-এর
মাইগ্রেশন তখন চলে থাকলে `migrate --force` শুধু "Nothing to migrate" বলবে — তবু কমান্ডটা রাখুন।

POS-SPLIT-এর **নতুন মাইগ্রেশন** (`2026_10_31_000001_create_pos_payments_table`) এতে আছে, তাই `migrate --force`
লাগবে — আগে phpMyAdmin থেকে ডাটাবেসের একটা export নিয়ে রাখুন। migrate না চালালে Cash Calculation পেজ ভাঙবে।

## কী বদলেছে (এই zip-এর নিজের কাজ)

স্টক পেজের স্ক্যান ঘরের পাশে আগের স্ক্যান করা কোডের যে চিপটা (✕ সহ) থাকত, সেটা সরানো হয়েছে:

- বারকোড স্ক্যান করে প্রোডাক্ট পেলে তালিকায় সেই প্রোডাক্ট দেখায় আর ঘর খালি হয় — কোড কোথাও থেকে যায় না।
- নতুন বারকোড স্ক্যান করলে নতুন প্রোডাক্ট দেখায়।
- প্রোডাক্ট না পেলে কোডটা ঘরেই থাকে, যাতে দেখে ঠিক করা যায়।
- পুরো তালিকা আবার দেখতে: ঘর খালি রেখে **Enter** চাপুন (অথবা Filter → Clear)।

POS split payment-এর বিবরণ আর চেক তার নিজের নোটে: `DEPLOY-POS-SPLIT-PAYMENT-2026-10-31.md`।

## ডিপ্লয় (SSH) — এক লাইনে

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-STOCK-SCAN-2026-10-31.zip && rm suglow-STOCK-SCAN-2026-10-31.zip && composer dump-autoload && php artisan migrate --force && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up
```

## ডিপ্লয় (SSH) — এক এক করে

আগে phpMyAdmin থেকে ডাটাবেসের একটা export নিয়ে রাখুন (POS-SPLIT-এর মাইগ্রেশন চলবে)।

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-STOCK-SCAN-2026-10-31.zip
rm suglow-STOCK-SCAN-2026-10-31.zip
composer dump-autoload
php artisan migrate --force
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan up
```

(`config:cache` / `optimize` / `storage:link` কখনো চালাবেন না।)

## ডিপ্লয়ের পর চেক

```
curl -s -A "Mozilla/5.0" https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
```
`build/assets/app-DdvcmD38.js` এলে এই বিল্ড লাইভ। POS-SPLIT-এর `app-D6DMghwk.js` এলে unzip হয়নি।

```
php artisan migrate:status | grep pos_payments
```
লাইনে `Ran` থাকা চাই। `Pending` থাকলে: `php artisan migrate --force`।

তারপর অ্যাডমিনে **Stock** পেজে একটা বারকোড স্ক্যান করুন — প্রোডাক্ট দেখাবে, ঘর খালি হবে, পাশে কোনো কোড বা চিপ থাকবে
না। আরেকটা স্ক্যান করুন — নতুন প্রোডাক্ট দেখাবে। ঘর খালি রেখে Enter — পুরো তালিকা। **Cash Calculation** পেজ
খুলে দেখুন ঠিকমতো আসছে (migrate হয়েছে কি না বোঝা যায়)। POS split payment-এর চেকগুলো তার নোটে।

স্টক পেজটা আসল Chrome-এ (headless) নকল API দিয়ে চালিয়ে দেখা হয়েছে — ৩২টা চেক পাস (পরপর দুটো স্ক্যান, না পাওয়া
কোড, খালি ঘরে Enter, ১৩৬৬px / ১৯২০px / বাংলা হেডার)। লাইভ অ্যাডমিনে লগইন করে দেখা হয়নি।
