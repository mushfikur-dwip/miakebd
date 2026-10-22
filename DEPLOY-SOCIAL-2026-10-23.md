# DEPLOY — হেডারের ডান কোণে সোশ্যাল মিডিয়া আইকন + TikTok (SOCIAL, 2026-10-23)

ZIP: `suglow-SOCIAL-2026-10-23.zip` (পুরো কোডবেস)। **ডাটাবেস মাইগ্রেশন নেই, নতুন composer প্যাকেজ নেই।**
JS বিল্ড বদলেছে: ডিপ্লয়ের পরে `app-CGGKylAt.js` আসবে (এখন লাইভে `app-8x9S_Yjv.js`, মানে BUY-NOW-V2 বসানো আছে; ২৩ অক্টোবর চেক করা)।

## কী বদলেছে

- **হেডারের উপরে ডান কোণে সোশ্যাল মিডিয়া আইকন** (কম্পিউটারে), পাঠানো ছবির মতো গোল বর্ডারওয়ালা আইকন: Facebook, Instagram, YouTube, TikTok (আর X থাকলে)।
  মাউস নিলে গোলাপি হয়, চাপলে নতুন ট্যাবে খোলে। ফোনের হেডারে জায়গা নেই, তাই ফোনে আইকনগুলো মেনুতে আর পেজের নিচে (footer) থাকে।
- **TikTok যোগ হলো:** অ্যাডমিন → Settings → Social Media-তে নতুন "TikTok" ঘর। সঠিক লিংক না হলে (যেমন শুধু @suglow) সেভ হয় না, ভুল দেখায়।
  Google-এর জন্য দোকানের পরিচয়েও (Organization schema) TikTok যুক্ত হয়।
- footer আর ফোনের মেনুতেও এখন একই আইকন, একই ক্রমে, TikTok সহ।
- হেডারের কার্ট আইকন গাঢ় বাদামি থেকে গোলাপি (বাকি বাটনের মতো)।

**ডিপ্লয়ের পরে একবার করুন:** অ্যাডমিন → Settings → Social Media-তে Instagram আর TikTok-এর পুরো লিংক দিয়ে Save
(যেমন `https://www.tiktok.com/@...`)। এখন শুধু Facebook আর YouTube সেভ করা আছে, তাই সেভ না করা পর্যন্ত হেডারে দুটো আইকনই দেখাবে।

## যাচাই

- JS টেস্ট: ১৫৪/১৫৪ পাস (`npm test`), এর মধ্যে সোশ্যাল আইকনের ৬টা টেস্ট (ক্রম, শুধু সঠিক লিংক, নতুন ট্যাব, হেডারের ডান কোণে, footer ও মেনুতে, অ্যাডমিনের TikTok ঘর)।
- PHPUnit পুরো স্যুট পাস, নতুন `SocialMediaTikTokTest` সহ: TikTok সেভ হয় আর দোকানে পৌঁছায়, ভুল লিংক আটকায়, পুরনো সেটিংসে (TikTok ছাড়া) সাইট ঠিক চলে, schema-তে TikTok।
- `npm run build` ঠিক আছে; জিপ `scripts/test-release.ps1` দিয়ে যাচাই করা।
- আসল হেডার আর footer আসল CSS দিয়ে Chrome-এ দেখা (১২৮০ আর ১০২৪ px)।

## ডিপ্লয় (SSH)

জিপটা `~/domains/suglow.com/public_html`-এ আপলোড করে এক লাইনে:

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o -q suglow-SOCIAL-2026-10-23.zip && rm suglow-SOCIAL-2026-10-23.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up ; ls public/build/assets/app-CGGKylAt.js
```

একটা একটা করে:

```
cd ~/domains/suglow.com/public_html
php artisan down --retry=60
unzip -o -q suglow-SOCIAL-2026-10-23.zip
rm suglow-SOCIAL-2026-10-23.zip
composer dump-autoload
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan up
ls public/build/assets/app-CGGKylAt.js
```

`bash scripts/deploy.sh` চালাবেন না (এই হোস্টে sodium নেই)। সার্ভারে কখনো `config:cache`, `optimize` বা `storage:link` চালাবেন না, আর cPanel File Manager দিয়ে আনজিপ করবেন না।

## ডিপ্লয়ের পরে চেক

1. নতুন বিল্ড এসেছে (`build/assets/app-CGGKylAt.js` আসা উচিত):
   ```
   curl -s -L https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
   ```
2. রুট ক্যাশ ঠিক আছে (401 আসা উচিত):
   ```
   curl -s -L -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" https://suglow.com/api/admin/product
   ```
3. ব্রাউজারে Ctrl+Shift+R, তারপর:
   - কম্পিউটারে হেডারের ডান কোণে গোল Facebook আর YouTube আইকন; চাপলে নতুন ট্যাবে পেজ খোলে।
   - অ্যাডমিন → Settings → Social Media: নিচে নতুন TikTok ঘর। Instagram আর TikTok লিংক দিয়ে Save, তারপর দোকানের পেজ রিফ্রেশ করলে চারটে আইকন।
   - ফোনে মেনু খুলুন আর পেজের নিচে যান: একই আইকন।

## ফিরিয়ে নিতে চাইলে

আগের `suglow-BUY-NOW-V2-2026-10-23.zip` একই কমান্ডে বসালে আগের অবস্থা। সেভ করা TikTok লিংক ডাটাবেসে থেকে যাবে, কোনো ক্ষতি নেই।
