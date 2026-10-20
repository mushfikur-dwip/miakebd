# সাইটের গতি, পিক্সেল ট্র্যাকিং ও সিকিউরিটি — 2026-10-20

ZIP: `suglow-SPEED-PIXEL-SECURITY-2026-10-20.zip` (পুরো কোডবেস)। ডাটাবেস মাইগ্রেশন নেই, নতুন composer প্যাকেজ নেই।

## কী বদলাল

**পিক্সেল / রিটার্গেটিং (Facebook ও TikTok অ্যাডের জন্য)**
- আগে পিক্সেল লোড হতো পেজ পুরো লোড হওয়ার পরে (ধীর ফোনে ৩-৫ সেকেন্ড)। এর আগে যারা চলে যেত, তারা কোনো অডিয়েন্সে ঢুকত না।
- এখন পেজ খোলার সাথে সাথেই সার্ভার Meta-কে PageView পাঠায়। প্রোডাক্ট পেজে Meta ও TikTok দুটোকেই ViewContent পাঠায়, সাথে অ্যাড-ক্লিকের আইডি (fbclid/ttclid) থাকে। ব্রাউজারের কপি একই event id নিয়ে যায়, তাই কিছু দুবার গোনা হয় না।
- বট, ক্রলার আর লিংক-প্রিভিউ (Facebook, WhatsApp, Google) গোনা হয় না।
- `/api/frontend/track`-এর আলাদা রেট-লিমিট আছে (সিকিউরিটি সেশন থেকে)। ট্র্যাকিং কলের কারণে আর অর্ডার/লগইন/কুপনে "Too Many Attempts" আসবে না।

**গতি (ধীর 4G ফোনে মাপা, আগে → পরে)**
- হোম পেজে মূল ব্যানার দেখা যায়: 5.0 সেকেন্ড → 3.2 সেকেন্ড। লেআউট সরে যাওয়া (CLS): 0.26 → 0.045।
- প্রোডাক্ট পেজে মূল ছবি দেখা যায়: 4.9 সেকেন্ড → 4.0 সেকেন্ড।
- কারণ: ব্যানার আর প্রোডাক্টের প্রথম ছবি এখন JS-এর সাথে একসাথে ডাউনলোড শুরু হয়। হিরো ব্যানারের fade-in বাদ দেওয়া হয়েছে। ফোনে ফুটার আর উপর থেকে নিচে লাফায় না।

**সিকিউরিটি (সিকিউরিটি সেশনের কাজ, এই ZIP-এ আছে)**
- প্রতিটা রেট-লিমিটের এখন আলাদা কাউন্টার। আগে সবগুলো মিলে একটা কাউন্টার ছিল।
- প্রোফাইল আপডেট, পাসওয়ার্ড বদল আর ছবি আপলোডে রেট-লিমিট।
- গেস্ট-ক্লেইমে ভুল OTP এখন ৫ বারের সীমায় গোনা হয়।
- পাসওয়ার্ড-রিসেটের "আবার কোড পাঠাও" শুধু রেজিস্টার্ড অ্যাকাউন্টে যায়।

**এর আগের, এখনো লাইভ না হওয়া কাজ** (একই ZIP-এ): ব্র্যান্ড লোগো (`brands:attach-art`), CMS পেজের স্টাইল, llms.txt।

পরীক্ষা: PHPUnit 606/606, `npm test` 51/51 পাস।

## ডিপ্লয় — এক ক্লিকে

ZIP-টা `artisan`-এর পাশে আপলোড করে SSH-এ একবারে পেস্ট করো:

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-SPEED-PIXEL-SECURITY-2026-10-20.zip && rm suglow-SPEED-PIXEL-SECURITY-2026-10-20.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache && php artisan brands:attach-art && php artisan seo:llms && php artisan sitemap:generate ; php artisan up
```

## অথবা এক লাইন করে

```
cd ~/domains/suglow.com/public_html
php artisan down --retry=60
unzip -o suglow-SPEED-PIXEL-SECURITY-2026-10-20.zip
rm suglow-SPEED-PIXEL-SECURITY-2026-10-20.zip
composer dump-autoload
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan brands:attach-art
php artisan seo:llms
php artisan sitemap:generate
php artisan up
```

`bash scripts/deploy.sh` চালাবে না (এই হোস্টিং-এ sodium নেই)। `config:cache` / `optimize` / `storage:link` চালাবে না।

## ডিপ্লয়ের পর যাচাই

1. নতুন বিল্ড চলছে কিনা (`build/assets/app-5Eh2W8fw.js` আসা উচিত, অন্য নাম মানে পুরনো বিল্ড):
   `curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1`
2. পিক্সেল event id পাচ্ছে কিনা (1 আসা উচিত)। 0 এলে হয় ভিউ ক্যাশ পুরনো (আবার `php artisan view:cache` চালাও), নয়তো সার্ভারের .env-এ `META_CAPI_TOKEN` নেই:
   `curl -s -A "Mozilla/5.0 (Linux; Android 13) Chrome/130.0 Mobile" https://suglow.com/ | grep -c "PageView', {}, {eventID"`
3. হোম পেজে ব্যানার preload হচ্ছে কিনা (1 বা 2 আসা উচিত):
   `curl -s https://suglow.com/ | grep -c 'rel="preload" as="image" href="https://suglow.com/storage'`
4. ফোনে সাইটটা কয়েকবার খোলো, তারপর সার্ভার থেকে PageView জমা হচ্ছে কিনা দেখো (0-এর বেশি আসা উচিত):
   `php artisan tinker --execute="echo DB::table('meta_events')->where('event_name','PageView')->where('created_at','>',now()->subMinutes(15))->count();"`
5. Meta Events Manager → পিক্সেল 1570304934158671 → Overview → PageView: কয়েক ঘণ্টা পর connection method-এ "Browser • Server" দেখাবে, আর deduplication চালু দেখাবে।
6. ব্র্যান্ড লোগো (৮০+ আসা উচিত):
   `curl -s "https://suglow.com/api/frontend/product-brand?paginate=0&status=5" | grep -o '"cover":"[^"]*' | grep -vc images/default`
7. রেট-লিমিটের কাউন্টার আলাদা হয়েছে কিনা। দুই লাইন একই মেশিন থেকে এক মিনিটের মধ্যে চালাও:
   ```
   curl -s -o /dev/null -D - -H "Accept: application/json" https://suglow.com/api/refresh-token | grep -i x-ratelimit-remaining
   curl -s -o /dev/null -D - -H "Accept: application/json" -X POST https://suglow.com/api/auth/login | grep -i x-ratelimit-remaining
   ```
   দুটোতেই 9 এলে ঠিক আছে (আলাদা কাউন্টার)। দ্বিতীয়টা প্রথমটার চেয়ে ১ কম এলে পুরনো কোড চলছে (একটাই কাউন্টার), মানে route আবার ক্যাশ হয়নি। তখন `php artisan route:cache` আবার চালাও।
