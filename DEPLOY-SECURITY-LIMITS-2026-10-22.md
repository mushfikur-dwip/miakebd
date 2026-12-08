# DEPLOY — SMS কোড আর ভুল পাসওয়ার্ডের সীমা (SECURITY-LIMITS, 2026-10-22)

ZIP: `suglow-SECURITY-LIMITS-2026-10-22.zip` (পুরো কোডবেস)। ডাটাবেস মাইগ্রেশন নেই, নতুন composer প্যাকেজ নেই।
JS বিল্ড বদলায়নি: লাইভে যা আছে সেটাই থাকবে, `app-DHOO72-p.js`।

এই জিপটা লাইভ GUEST-COUPON জিপ থেকে বানানো, শুধু এই পরিবর্তনটা যোগ করে। ফোল্ডারে অন্য সেশনের দুটো কাজ আছে
যা এখনো লাইভে যায়নি, সেগুলো এই জিপে **নেই**:
- ব্লগ ভিডিও (নতুন মাইগ্রেশনসহ)
- অ্যাডমিনে প্রোডাক্ট সেভের ভুল দেখানো (ProductRequest, ProductCreateComponent)

## কী বদলেছে

**১. একটা নম্বরে SMS কোডের সীমা**
- একই নম্বরে ১৫ মিনিটে সর্বোচ্চ ৩টা কোড, আর ২৪ ঘণ্টায় সর্বোচ্চ ৮টা কোড যাবে।
- সাইনআপ, চেকআউটের "এক ক্লিকে অ্যাকাউন্ট", অর্ডারের পরে অ্যাকাউন্ট খোলা আর ফরগট পাসওয়ার্ড: সব মিলিয়ে এই গণনা।
- নম্বর যেভাবেই লেখা হোক (01712…, 1712…, 8801712…), একই নম্বর ধরা হয়।
- সীমা পার হলে নতুন কোড যায় না। ক্রেতা দেখবেন: "এই নম্বরে অনেকবার কোড পাঠানো হয়েছে। ১৫ মিনিট পরে আবার চেষ্টা করুন।"
  ইংরেজিতে: "Too many codes were sent to this number. Please try again in 15 minutes."
- আগে পাঠানো কোডটা তখনও কাজ করে।
- কেন: আগে যে কেউ যেকোনো নম্বরে বারবার কোড পাঠাতে পারত। তাতে ওই মানুষকে SMS দিয়ে জ্বালানো যেত, আর দোকানের SMS বিল বাড়ত।

**২. একটা অ্যাকাউন্টে ভুল পাসওয়ার্ডের সীমা**
- একই অ্যাকাউন্টে ১৫ মিনিটে ১০ বার ভুল পাসওয়ার্ড দিলে ওই অ্যাকাউন্টে ১৫ মিনিট লগইন বন্ধ থাকবে। তখন ঠিক পাসওয়ার্ডও নেবে না।
- বার্তা: "এই অ্যাকাউন্টে অনেকবার ভুল পাসওয়ার্ড দেওয়া হয়েছে। ১৫ মিনিট পরে আবার চেষ্টা করুন, অথবা পাসওয়ার্ড রিসেট করুন।"
- ভুলগুলো যে IP থেকেই আসুক, গোনা হয় অ্যাকাউন্ট ধরে। স্টাফ/অ্যাডমিন অ্যাকাউন্টেও একই নিয়ম।
- ১০ বারের আগে ঠিক পাসওয়ার্ড দিলে গণনা আবার শূন্য থেকে শুরু হয়।
- ফরগট পাসওয়ার্ড দিয়ে পাসওয়ার্ড রিসেট করলে লক সাথে সাথে খুলে যায়।
- খেয়াল রাখবেন: কেউ ইচ্ছে করে কারও ইমেইল বা নম্বরে ১০ বার ভুল পাসওয়ার্ড দিলে আসল মালিক ১৫ মিনিট পাসওয়ার্ড দিয়ে
  ঢুকতে পারবেন না। ফরগট পাসওয়ার্ড দিয়ে তখনও ঢোকা যাবে।

গণনাগুলো সার্ভারের cache-এ থাকে। ডিপ্লয়ের `php artisan optimize:clear` সব গণনা শূন্য করে দেয়, এতে কোনো সমস্যা নেই।

## টেস্ট

- নতুন `tests/Feature/AccountAbuseLimitsTest.php`: ১৪টা টেস্ট। এর মধ্যে সীমার ৭টা টেস্ট পুরনো কোডে ফেল করে, নতুন কোডে পাস করে।
- PHPUnit পুরো স্যুট 680/680 আর JS টেস্ট 103/103। ফোল্ডারের পুরো কোড দিয়ে চালানো, যেখানে এই পরিবর্তন আর উপরের
  দুটো লাইভে-না-যাওয়া কাজও আছে।

## ডিপ্লয় (SSH) — এক লাইনে

জিপটা আগে `~/domains/suglow.com/public_html`-এ আপলোড করুন, তারপর এটা একবার পেস্ট করুন:

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o -q suglow-SECURITY-LIMITS-2026-10-22.zip && rm suglow-SECURITY-LIMITS-2026-10-22.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up ; ls app/Support/LoginLock.php app/Support/OtpSendLimit.php
```

শেষের `; php artisan up` ইচ্ছা করেই `&&` নয়: মাঝের কোনো ধাপ ব্যর্থ হলেও সাইট আবার চালু হবে।
শেষ লাইনে দুটো ফাইলের নাম দেখালে নতুন কোড বসেছে।

## ডিপ্লয় (SSH) — এক এক করে

```
cd ~/domains/suglow.com/public_html
php artisan down --retry=60
unzip -o -q suglow-SECURITY-LIMITS-2026-10-22.zip
rm suglow-SECURITY-LIMITS-2026-10-22.zip
composer dump-autoload
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan up
ls app/Support/LoginLock.php app/Support/OtpSendLimit.php
```

`bash scripts/deploy.sh` চালাবেন না (এই হোস্টিং-এ sodium নেই)। `config:cache` / `optimize` / `storage:link`-ও চালাবেন না।

## ডিপ্লয়ের পরে চেক

1. সাইট চলছে আর বিল্ড আগেরটাই আছে (`build/assets/app-DHOO72-p.js` আসা উচিত):
   ```
   curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
   ```
2. নতুন কোড বসেছে কিনা দেখতে সার্ভারে চালান (2 বা তার বেশি আসা উচিত, 0 মানে LoginController পুরনো):
   ```
   grep -c LoginLock app/Http/Controllers/Auth/LoginController.php
   ```
3. ভাষার লেখা এসেছে কিনা দেখতে (2 আসা উচিত):
   ```
   grep -c "otp_send_limit\|login_too_many_attempts" lang/bn/all.php
   ```
4. আগের রেট-লিমিট চেক এখনো ঠিক আছে কিনা। দুই লাইন একই মেশিন থেকে এক মিনিটের মধ্যে চালান, দুটোতেই 9 আসা উচিত:
   ```
   curl -s -o /dev/null -D - -H "Accept: application/json" https://suglow.com/api/refresh-token | grep -i x-ratelimit-remaining
   curl -s -o /dev/null -D - -H "Accept: application/json" -X POST https://suglow.com/api/auth/login | grep -i x-ratelimit-remaining
   ```
5. চাইলে ফোনে পরীক্ষা করুন (৩টা আসল SMS খরচ হবে): নিজের নম্বর দিয়ে সাইনআপ পেজে ১৫ মিনিটের মধ্যে ৪ বার কোড চান।
   চতুর্থবার কোড আসবে না, "১৫ মিনিট পরে আবার চেষ্টা করুন" বার্তা দেখাবে।
