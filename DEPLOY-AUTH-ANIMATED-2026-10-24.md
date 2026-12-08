# DEPLOY — অ্যানিমেটেড Sign In / Sign Up পেজ (AUTH-ANIMATED, 2026-10-24)

ZIP: `suglow-AUTH-ANIMATED-2026-10-24.zip` (পুরো কোডবেস)। ডাটাবেস মাইগ্রেশন নেই, নতুন composer প্যাকেজ নেই।
নতুন বিল্ড: `app-B8LQbNiv.js`। লাইভে এখন SHOP-FIXES (`app-D8vkgzqw.js`) — এই জিপ তার উপরে শুধু লগইন/সাইনআপ
পেজের নতুন ডিজাইন যোগ করে।

## কী বদলেছে

ছয়টা পেজ — Sign In, Sign Up, সাইনআপের কোড, Forgot Password, তার কোড, নতুন পাসওয়ার্ড — এক ডিজাইনে:

1. **Higgsfield দিয়ে বানানো দুইটা নতুন ছবি**, সুগ্লো লোগোর রঙে (ব্লাশ, রোজ, সোনালি):
   Sign In-এ সিরাম-ক্রিম-লিপস্টিক-গোলাপের ফ্ল্যাট-লে; Sign Up-এ "ওয়েলকাম গিফট" বক্স।
   ফাইল: `public/images/art/auth-signin.webp`, `auth-signup.webp` (নতুন নাম, তাই CDN পুরনো ছবি দেখাবে না)।
2. **ছবিতে অ্যানিমেশন:** ছবি ধীরে জুম-ড্রিফট করে; উপর থেকে গোলাপের পাপড়ি উল্টে-পাল্টে ঝরে পড়ে; সোনালি-সাদা
   ঝিকিমিকি তারা জ্বলে-নেভে ("glow"); মাঝে মাঝে আলোর রেখা ছবির উপর দিয়ে যায়; নিচে কাচের মতো চিপে
   "১০০% অরিজিনাল · ক্যাশ অন ডেলিভারি"।
3. **ফর্মে অ্যানিমেশন:** কার্ডটা হালকা উঠে আসে, ফিল্ডগুলো একে একে আসে, ঘরে ক্লিক করলে রোজ রঙের আভা,
   বোতাম রোজ গ্রেডিয়েন্ট — হোভারে আলো বয়ে যায়, চাপলে একটু দাবে।
4. **ফোনে:** আগে ফোনে ছবি দেখাতই না; এখন ফর্মের উপরে ছোট একটা ব্যান্ড (১৫০px), পাপড়ি-ঝিকিমিকি সহ।
5. যাঁদের ফোনে "Reduce motion" চালু, তাঁদের সব অ্যানিমেশন বন্ধ থাকে (শুধু ছবি)।

সব অ্যানিমেশন শুধু transform/opacity — পেজ ভারী হয় না, লগইন ফর্ম আগের মতোই কাজ করে।

## ডিপ্লয় (SSH) — এক লাইনে

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-AUTH-ANIMATED-2026-10-24.zip && rm suglow-AUTH-ANIMATED-2026-10-24.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up
```

## ডিপ্লয় (SSH) — এক এক করে

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-AUTH-ANIMATED-2026-10-24.zip
rm suglow-AUTH-ANIMATED-2026-10-24.zip
composer dump-autoload
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan up
```

## ডিপ্লয়ের পর চেক

```
curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
```
`build/assets/app-B8LQbNiv.js` এলে নতুন বিল্ড লাইভ। `app-D8vkgzqw.js` এলে unzip হয়নি।

```
curl -s -o /dev/null -w "%{http_code}\n" https://suglow.com/images/art/auth-signin.webp
```
`200` এলে নতুন ছবি সার্ভারে আছে।

তারপর ফোনে https://suglow.com/login আর https://suglow.com/signup খুলে দেখুন।

## মনে করিয়ে দেওয়া: ১০টা প্রোডাক্টের ছবি আবার আপলোড

SHOP-FIXES-এর তালিকার ১০টা প্রোডাক্টের ছবির ফাইল সার্ভারে নেই — অ্যাডমিন → Products → প্রোডাক্ট খুলে →
Images ট্যাবে নতুন ছবি দিন (তালিকা `DEPLOY-SHOP-FIXES-2026-10-24.md`-এ)।
