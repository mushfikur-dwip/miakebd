# DEPLOY — গেস্ট কুপন দেখতে পাবে, ব্যবহারে অ্যাকাউন্ট লাগবে (GUEST-COUPON, 2026-10-21)

ZIP: `suglow-GUEST-COUPON-2026-10-21.zip` (পুরো কোডবেস)। ডাটাবেস মাইগ্রেশন নেই, নতুন composer প্যাকেজ নেই,
সার্ভারের PHP কোডে কোনো পরিবর্তন নেই। নতুন বিল্ড: `app-DHOO72-p.js`। এখন লাইভ আছে `app-Ceme7KOB.js` (CHECKOUT-BANNER)।

এই জিপটা লাইভ CHECKOUT-BANNER জিপ থেকে বানানো, শুধু এই পরিবর্তনটা যোগ করে। ফোল্ডারে অন্য একটা সেশনের
আধা-শেষ ব্লগ-ভিডিও কাজ (নতুন মাইগ্রেশনসহ) আছে, সেটা এই জিপে **নেই**।

## কী বদলেছে

গেস্ট হিসেবে চেকআউট করলে পেমেন্ট পেজে কুপন বক্স আবার দেখা যায়: কোড লেখার ঘর আর দোকানের কোডগুলো
(যেমন SUGLOW15)। নিয়ম আগের মতোই: **কুপন ব্যবহার করতে অ্যাকাউন্ট লাগে।**

- গেস্ট কোড লিখে (বা কোডে চাপ দিয়ে) Apply চাপলে কুপন সাথে সাথে লাগে না। বক্সে লেখা আসে "Coupons are
  used from an account. Create yours below in one click and SUGLOW15 is applied right after." আর নিচের
  "Create your account in one click" প্যানেলটা স্ক্রিনে এসে হালকা ঝলক দেয়।
- টিক দিয়ে "Create my account" → ফোনে SMS কোড → কোড দিলে অ্যাকাউন্ট তৈরি হয় আর গেস্টের লেখা কুপনটা
  নিজে থেকেই লেগে যায় (ডিসকাউন্ট টোটালে দেখা যায়), আবার লিখতে হয় না।
- লগইন করা ক্রেতার জন্য কিছু বদলায়নি: Apply চাপলেই কুপন লাগে।
- সার্ভার আগের মতোই গেস্টের কুপন নেয় না (কেউ সরাসরি API দিয়ে চেষ্টা করলেও)। এই নিয়মের জন্য এখন টেস্ট আছে।

## টেস্ট

- PHPUnit পুরো স্যুট 633/633 + JS টেস্ট 90/90, এই জিপের কোড দিয়েই চালানো।
- লাইভ ডাটা দিয়ে আসল Chrome-এ (নতুন বিল্ড বসিয়ে, সব POST নকল, দোকানে কিছু যায়নি) 19/19 চেক: গেস্ট
  কুপন বক্স আর SUGLOW15 দেখে, Apply চাপলে কোনো কুপন রিকোয়েস্ট যায় না, বার্তা আসে, প্যানেল সামনে আসে →
  অ্যাকাউন্ট তৈরি → SUGLOW15 নিজে থেকেই লাগে; গেস্টের অর্ডারে কুপন যায় না; লগইন করা ক্রেতার Apply সাথে সাথে কাজ করে।

## ডিপ্লয় (SSH) — এক লাইনে

জিপটা আগে `~/domains/suglow.com/public_html`-এ আপলোড করুন। শেষ লাইনে `app-DHOO72-p.js` দেখালে ডিপ্লয় সফল।

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o -q suglow-GUEST-COUPON-2026-10-21.zip && rm suglow-GUEST-COUPON-2026-10-21.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up ; grep -o 'app-[A-Za-z0-9_-]*[.]js' public/build/manifest.json | head -1
```

## ডিপ্লয় (SSH) — এক এক করে

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o -q suglow-GUEST-COUPON-2026-10-21.zip
rm suglow-GUEST-COUPON-2026-10-21.zip
composer dump-autoload
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan up
grep -o 'app-[A-Za-z0-9_-]*[.]js' public/build/manifest.json | head -1
```

## ডিপ্লয়ের পরে চেক

```
curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
```
`build/assets/app-DHOO72-p.js` এলে নতুন বিল্ড লাইভ। `app-Ceme7KOB.js` এলে জিপ খোলেনি (জিপ `public_html`-এ ছিল কিনা দেখুন)।

ফোনে: গেস্ট হিসেবে চেকআউট করে পেমেন্ট পেজে কুপন বক্স আর SUGLOW15 দেখা যায়। Apply চাপলে বার্তা আসে আর
অ্যাকাউন্ট প্যানেল সামনে আসে। নিজের নম্বর দিয়ে অ্যাকাউন্ট খুললে কুপনটা নিজে থেকেই লাগে।
