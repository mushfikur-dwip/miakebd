# DEPLOY — ফলো-আপ তালিকা আলাদা বাকেট + সর্ট (CUSTOMER-FOLLOW-UP-V2, 2026-10-29)

ZIP: `suglow-CUSTOMER-FOLLOW-UP-V2-2026-10-29.zip` (পুরো কোডবেস)। নতুন বিল্ড: `app-DqvvibJN.js`।
টেস্ট: PHPUnit ৮৮৭/৮৮৭, npm ২০১/২০১ — সব পাস। নতুন composer প্যাকেজ নেই, নতুন মাইগ্রেশন নেই।

লাইভে এখন BUGFIX zip-এর বিল্ড (`app-BPAFw_jx.js`) — ২৪ তারিখের `suglow-CUSTOMER-FOLLOW-UP-2026-10-24.zip`
ডিপ্লয় হয়নি। এই zip সেটাকেও বাতিল করে: ওই zip-এর সব কিছু + আজকের বদল এখানে আছে। **শুধু এটাই ডিপ্লয় করুন।**

## কী বদলেছে

1. **এক নম্বর এক তালিকায়।** আগে ৭ দিনের তালিকায় ১৪ আর ৩০ দিনের লোকও থাকত। এখন তিনটা তালিকা আলাদা
   বাকেট, শেষ কেনার সময় ধরে:
   - **7–14 days** — শেষ কিনেছে ৭ থেকে ১৪ দিন আগে
   - **14–30 days** — শেষ কিনেছে ১৪ থেকে ৩০ দিন আগে
   - **30+ days** — শেষ কিনেছে ৩০ দিনের বেশি আগে
   - **Regular** — আগের মতোই, শেষ ৩০ দিনে ২ বার বা বেশি
   ট্যাবের সংখ্যাগুলোও এখন আলাদা-আলাদা, যোগ করলে মোট লোক পাওয়া যায়। Customer Message-এর "Send to"
   গ্রুপগুলোও একই নিয়মে — "Last bought 7–14 days ago" ইত্যাদি, তাই এক গ্রুপে SMS দিলে অন্য গ্রুপের কেউ পায় না।
2. **Sort by:** সার্চের পাশে নতুন ঘর — **Longest gap first** (আগের মতো, ডিফল্ট), **Most spent first**
   (সবচেয়ে বেশি টাকার কাস্টমার আগে), **Most purchases first**। Excel এক্সপোর্টও একই ক্রমে নামে।

## ডিপ্লয় (SSH) — এক লাইনে

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-CUSTOMER-FOLLOW-UP-V2-2026-10-29.zip && rm suglow-CUSTOMER-FOLLOW-UP-V2-2026-10-29.zip && composer dump-autoload && php artisan migrate --force && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up
```

## ডিপ্লয় (SSH) — এক এক করে

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-CUSTOMER-FOLLOW-UP-V2-2026-10-29.zip
rm suglow-CUSTOMER-FOLLOW-UP-V2-2026-10-29.zip
composer dump-autoload
php artisan migrate --force
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan up
```

(`migrate --force` রাখা আছে নিরাপত্তার জন্য — ফলো-আপের তিনটা মাইগ্রেশন আগে না চলে থাকলে এবার চলবে, চলে
থাকলে কিছু করবে না।)

## ডিপ্লয়ের পর চেক

```
curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
```
`build/assets/app-DqvvibJN.js` এলে নতুন বিল্ড লাইভ। `app-BPAFw_jx.js` এলে unzip হয়নি।

```
php artisan migrate:status | grep -E 'customer_follow_up|add_audience_to_sms_campaigns'
```
তিন লাইনেই `Ran` থাকা চাই।

```
curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" "https://suglow.com/api/admin/customer-follow-up?group=lapsed_7&sort=spent"
```
`401` = রুট আছে (লগইন চায়)। `404` = route:cache হয়নি।

তারপর অ্যাডমিনে **Customers → Customer Follow-up** খুলে দেখুন: তিন ট্যাবে একই নম্বর দুইবার নেই, আর "Sort by"-তে
"Most spent first" দিলে সবচেয়ে বেশি টাকার কাস্টমার উপরে আসে। এই কোয়েরি লাইভ MySQL-এ প্রথম চলছে — লাল
error এলে স্ক্রিনশট দিন।

## মনে করিয়ে দেওয়া

SHOP-FIXES-এর তালিকার ১০টা প্রোডাক্টের ছবি এখনো আবার আপলোড করতে হবে (`DEPLOY-SHOP-FIXES-2026-10-24.md`)।
