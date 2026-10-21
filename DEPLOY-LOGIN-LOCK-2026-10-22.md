# DEPLOY — অন্য কেউ আর মালিককে লগইন থেকে আটকাতে পারবে না (LOGIN-LOCK, 2026-10-22)

ZIP: `suglow-LOGIN-LOCK-2026-10-22.zip` (পুরো কোডবেস)। ডাটাবেস মাইগ্রেশন নেই, নতুন composer প্যাকেজ নেই।
JS বিল্ড বদলায়নি: লাইভে যা আছে সেটাই থাকবে, `app-DHOO72-p.js`।

**এই জিপে আগের SECURITY-LIMITS-এর সব কাজও আছে।** SECURITY-LIMITS জিপ এখনো ডিপ্লয় না করে থাকলে সেটা বাদ দিন,
শুধু এটা ডিপ্লয় করুন।

এই জিপটা লাইভ GUEST-COUPON জিপ থেকে বানানো, শুধু SECURITY-LIMITS আর এই পরিবর্তন যোগ করে। ফোল্ডারে অন্য সেশনের দুটো কাজ
আছে যা এখনো লাইভে যায়নি, সেগুলো এই জিপে **নেই**:
- ব্লগ ভিডিও (নতুন মাইগ্রেশনসহ)
- অ্যাডমিনে প্রোডাক্ট সেভের ভুল দেখানো

## কী বদলেছে

আগের নিয়মে একটা অ্যাকাউন্টে ১০ বার ভুল পাসওয়ার্ড দিলে অ্যাকাউন্টটাই ১৫ মিনিট বন্ধ হয়ে যেত। তাই কারও ইমেইল বা নম্বর
জানলেই যে কেউ আসল মালিককে আটকে দিতে পারত। এখন নিয়ম তিন স্তরে:

1. **একটা ঠিকানা (IP) থেকে ১০ বার ভুল** দিলে শুধু সেই ঠিকানা ওই অ্যাকাউন্টে ১৫ মিনিট ঢুকতে পারবে না। যে ভুল দিচ্ছে, আটকায় সে নিজেই।
   মালিক অন্য ফোন বা ওয়াই-ফাই থেকে ঠিকই ঢুকতে পারবেন।
2. **সব ঠিকানা মিলিয়ে ৫০ বার ভুল** দিলে অ্যাকাউন্টটা ১৫ মিনিট বন্ধ থাকবে। এর জন্য অনেক ঠিকানা থেকে সত্যিকারের আক্রমণ লাগে।
3. **চেনা ডিভাইস:** যে ব্রাউজার থেকে অ্যাকাউন্টে একবার ঠিকভাবে লগইন হয়েছে (বা পাসওয়ার্ড রিসেট হয়েছে), সেটা ৯০ দিন চেনা থাকে।
   চেনা ব্রাউজার উপরের দুটো লক এড়িয়ে যায়, শুধু তার নিজের ১০ বারের সীমা থাকে। তাই মালিক নিজের রোজকার ফোন বা কম্পিউটার থেকে
   কোনো অবস্থাতেই অন্যের কারণে আটকাবেন না, আক্রমণের সময়ও না, একই মোবাইল-অপারেটর IP-তেও না।
   - এটা একটা সুরক্ষিত কুকি (`suglow_known_device`): HttpOnly, Secure, শুধু `/api/auth`-এ যায়। সার্ভারের APP_KEY দিয়ে সই করা,
     তাই কেউ নকল বানাতে পারবে না।
   - একটা ব্রাউজার একাধিক অ্যাকাউন্ট চিনতে পারে (দোকানের শেয়ার করা PC), সর্বোচ্চ ১০টা।
   - ইমেইল দিয়ে লগইন করলে একই অ্যাকাউন্টের ফোন নম্বর দিয়ে লগইনও চেনা ধরা হয়।
- পাসওয়ার্ড রিসেট করলে মালিকের নিজের ঠিকানার আর পুরো অ্যাকাউন্টের লক খুলে যায়। যে ঠিকানাগুলো থেকে ভুল আসছিল সেগুলো আটকেই থাকে।
- লগইন পেজ বা বার্তা কিছুই বদলায়নি। ক্রেতার কিছু করতে হবে না।
- ডিপ্লয়ের পরে প্রথমবার লগইন করলে তবেই একটা ব্রাউজার চেনা হয়, তার আগে নয়।

SMS কোডের সীমা (একটা নম্বরে ১৫ মিনিটে ৩টা, দিনে ৮টা) আগের মতোই আছে।

## টেস্ট

- `tests/Feature/AccountAbuseLimitsTest.php`: ২১টা টেস্ট। নতুন লক-এর ১০টা টেস্ট আগের SECURITY-LIMITS কোডে ফেল করে, এখন পাস করে।
- PHPUnit পুরো স্যুট আর JS টেস্ট 103/103। ফোল্ডারের পুরো কোড দিয়ে চালানো, যেখানে উপরের দুটো লাইভে-না-যাওয়া কাজও আছে।

## ডিপ্লয় (SSH) — এক লাইনে

জিপটা আগে `~/domains/suglow.com/public_html`-এ আপলোড করুন, তারপর এটা একবার পেস্ট করুন:

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o -q suglow-LOGIN-LOCK-2026-10-22.zip && rm suglow-LOGIN-LOCK-2026-10-22.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up ; grep -c trustDevice app/Http/Controllers/Auth/LoginController.php
```

শেষের `; php artisan up` ইচ্ছা করেই `&&` নয়: মাঝের কোনো ধাপ ব্যর্থ হলেও সাইট আবার চালু হবে।
শেষ লাইনে `1` দেখালে নতুন কোড বসেছে, `0` বা error দেখালে পুরনো কোড।

## ডিপ্লয় (SSH) — এক এক করে

```
cd ~/domains/suglow.com/public_html
php artisan down --retry=60
unzip -o -q suglow-LOGIN-LOCK-2026-10-22.zip
rm suglow-LOGIN-LOCK-2026-10-22.zip
composer dump-autoload
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan up
grep -c trustDevice app/Http/Controllers/Auth/LoginController.php
```

`bash scripts/deploy.sh` চালাবেন না (এই হোস্টিং-এ sodium নেই)। `config:cache` / `optimize` / `storage:link`-ও চালাবেন না।

## ডিপ্লয়ের পরে চেক

1. সাইট চলছে আর বিল্ড আগেরটাই আছে (`build/assets/app-DHOO72-p.js` আসা উচিত):
   ```
   curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
   ```
2. SMS আর লগইন-লকের কোড আছে কিনা দেখতে সার্ভারে চালান (দুটো ফাইলের নাম দেখানো উচিত):
   ```
   ls app/Support/LoginLock.php app/Support/OtpSendLimit.php
   ```
3. আগের রেট-লিমিট ঠিক আছে কিনা। এক মিনিটের মধ্যে একই মেশিন থেকে দুই লাইন চালান, দুটোতেই 9 আসা উচিত:
   ```
   curl -s -o /dev/null -D - -H "Accept: application/json" https://suglow.com/api/refresh-token | grep -i x-ratelimit-remaining
   curl -s -o /dev/null -D - -H "Accept: application/json" -X POST https://suglow.com/api/auth/login | grep -i x-ratelimit-remaining
   ```
4. ব্রাউজারে: suglow.com-এ লগইন করুন, তারপর Chrome-এ F12 → Application → Cookies → suglow.com।
   `suglow_known_device` নামে একটা কুকি থাকবে (Path `/api/auth`, HttpOnly আর Secure-এ টিক)।
