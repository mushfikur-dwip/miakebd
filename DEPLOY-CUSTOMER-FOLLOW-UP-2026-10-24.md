# DEPLOY — কাস্টমার ফলো-আপ পেজ + গ্রুপে SMS (CUSTOMER-FOLLOW-UP, 2026-10-24)

ZIP: `suglow-CUSTOMER-FOLLOW-UP-2026-10-24.zip` (পুরো কোডবেস)। নতুন বিল্ড: `app-fr0jkbaL.js`।
টেস্ট: PHPUnit ৮৮৫/৮৮৫, npm ২০১/২০১ — সব পাস। নতুন composer প্যাকেজ নেই।

**এই zip দুইটা BUGFIX zip-কেই বাতিল করে।** লাইভে এখন প্রথম BUGFIX (`app-ILF0BSBg.js`) — সেখানে
Customer Follow-up-এর মেনু আর API ছিল কিন্তু পেজটা ছিল না (তাই 404)। পরের BUGFIX zip (21:13) বানানো হয়েছিল
আমাদের শেষ ফিক্সের মাঝপথে। এই zip-এ সব আছে: BUGFIX-এর সব ফিক্স (দুই রাউন্ড), অ্যানিমেটেড লগইন/সাইনআপ, আর
পুরো শেষ করা ফলো-আপ পেজ। **শুধু এই zip-টাই ডিপ্লয় করুন**, BUGFIX zip-গুলো মুছে দিতে পারেন।

## কী নতুন

**অ্যাডমিন → Customers সেকশন → "Customer Follow-up"**

- চারটা ট্যাব, প্রতিটায় সংখ্যা: **৭ দিন · ১৪ দিন · ৩০ দিন · Regular**। ৭ দিনের তালিকা = আগে কিনেছে কিন্তু শেষ
  ৭ দিনে কেনেনি (১৪, ৩০ একইভাবে)। Regular = শেষ ৩০ দিনে অন্তত ২ বার কিনেছে। নিচে "Never bought: N"।
- প্রতি সারিতে: নাম (Guest হলে ছোট ব্যাজ), ফোন — **কল আইকন** (ট্যাপে কল) আর **WhatsApp আইকন**, শেষ কেনা,
  কত দিন হলো, কতবার কিনেছে, মোট টাকা, শেষ নোট, শেষ SMS, আর **নোট** বোতাম। সবচেয়ে পুরোনো আগে।
- **নোট:** কীভাবে যোগাযোগ (Call / WhatsApp / SMS / Other) + কী বললেন; নিচে আগের সব নোট আর কে লিখেছে।
- **Excel** বোতাম: এই ট্যাবের পুরো তালিকা (ফোন নম্বর টেক্সট হিসেবে, `+880` সহ)। Print-ও আছে।
- **"Send SMS to this group"** → Customer Message পেজ খোলে ওই গ্রুপ বাছাই করা অবস্থায়।
- কেনা ধরা হয়: POS-এর পেইড বিক্রি + অনলাইনের আসল অর্ডার (পেন্ডিং/কনফার্মসহ)। ক্যানসেল/রিজেক্ট আর ফেলে-যাওয়া
  চেকআউট বাদ। "Walking Customer", স্টাফ আর ব্লক করা কাস্টমার কোনো তালিকায় নেই।
- **একজন মানুষ = এক সারি।** গেস্ট চেকআউট প্রতিবার নতুন অ্যাকাউন্ট বানায়, তাই একই নম্বরের কয়েকটা অ্যাকাউন্ট
  থাকে — এখন সেগুলো ফোন নম্বর ধরে এক করা হয়। ফলে যে ২ দিন আগে নতুন অ্যাকাউন্টে কিনেছে, তার পুরোনো
  অ্যাকাউন্ট দেখে তাকে "৩০ দিন কেনেনি" ধরা হয় না, তাকে SMS-ও যায় না।

**Customer Message (SMS) পেজ**

- নতুন **"Send to"** ঘর: All customers / Not bought in 7 · 14 · 30 days / Regular customers। বাছাই
  বদলালে রিসিপিয়েন্ট সংখ্যা নতুন করে আসে; যে গ্রুপ বাছাই করা, শুধু তার সংখ্যা এলেই Send চালু হয় (দ্রুত বদলালেও
  ভুল গ্রুপের সংখ্যা দেখিয়ে পাঠাবে না)। কনফার্ম ডায়ালগে গ্রুপের নাম থাকে। পাঠানো চলাকালীন গ্রুপ বদলানো যায় না।
- ইতিহাসে নতুন কলাম "Send to" — কোন গ্রুপে গেছে। "All customers" আগের মতোই সবাইকে পাঠায়।

## ডাটাবেস

তিনটা নতুন মাইগ্রেশন (নোটের টেবিল, `sms_campaigns.audience`, মেনু)। প্রথম BUGFIX zip-এর সাথে এগুলো সম্ভবত
আগেই চলে গেছে; আবার `migrate --force` চালালে শুধু বাকি থাকাগুলো চলবে, ক্ষতি নেই। আগে phpMyAdmin থেকে
একটা export রাখুন।

## ডিপ্লয় (SSH) — এক লাইনে

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-CUSTOMER-FOLLOW-UP-2026-10-24.zip && rm suglow-CUSTOMER-FOLLOW-UP-2026-10-24.zip && composer dump-autoload && php artisan migrate --force && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up
```

## ডিপ্লয় (SSH) — এক এক করে

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-CUSTOMER-FOLLOW-UP-2026-10-24.zip
rm suglow-CUSTOMER-FOLLOW-UP-2026-10-24.zip
composer dump-autoload
php artisan migrate --force
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan up
```

`composer dump-autoload` বাদ দেবেন না — নতুন Excel এক্সপোর্ট ক্লাসটা ওটা ছাড়া খুঁজে পাবে না।

## ডিপ্লয়ের পর চেক

```
curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
```
`build/assets/app-fr0jkbaL.js` এলে নতুন বিল্ড লাইভ। `app-ILF0BSBg.js` বা `app-BPAFw_jx.js` এলে unzip হয়নি।

```
php artisan migrate:status | grep -E 'customer_follow_up|add_audience_to_sms_campaigns|add_proof_to_otp_tables'
```
সব লাইনে `Ran` থাকলে ডাটাবেস ঠিক আছে।

```
curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" https://suglow.com/api/admin/customer-follow-up/summary
```
`401` = রুট আছে (লগইন চায়)। `404` = route:cache হয়নি।

তারপর অ্যাডমিনে লগইন করে **Customers → Customer Follow-up** খুলুন: ট্যাবে সংখ্যা আসছে কিনা, একটা নোট লিখে
সেভ হয় কিনা, আর Excel নামে কিনা দেখুন। এই প্রথম কোয়েরিটা লাইভ MySQL-এ চলবে (টেস্ট sqlite-এ) — পেজ
খুললে কোনো লাল error এলে আমাকে স্ক্রিনশট দিন। Customer Message-এ "Send to"-তে একটা গ্রুপ বাছাই করে
রিসিপিয়েন্ট সংখ্যা দেখুন — পাঠানোর আগে নিজের নম্বরে টেস্ট SMS দিয়ে নিন।

## জেনে রাখুন

- নাম দিয়ে সার্চ করলে শুধু ওই মানুষের সবচেয়ে নতুন অ্যাকাউন্টের নাম মেলে; ফোন নম্বর দিয়ে সার্চ সব সময় কাজ করে।
- পুরোনো কিছু নম্বর কান্ট্রি কোড ছাড়া "017…" হিসেবে সেভ থাকলে আর নতুনটা "+880 17…" হলে সেগুলো আলাদা মানুষ ধরা হয়।
- মেনুটা সব স্টাফ দেখে, কিন্তু খুলতে পারে শুধু যার Customers দেখার পারমিশন আছে (Customer Message-এর মতো)।
- "All customers" SMS আগের মতোই — তাতে "Walking Customer"-এর ডেমো নম্বরও থাকে (আগেও ছিল)।

## মনে করিয়ে দেওয়া

SHOP-FIXES-এর তালিকার ১০টা প্রোডাক্টের ছবি এখনো আবার আপলোড করতে হবে (`DEPLOY-SHOP-FIXES-2026-10-24.md`)।
