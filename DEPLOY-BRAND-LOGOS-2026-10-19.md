# Suglow — ব্র্যান্ড লোগো (২০২৬-১০-১৯)

**zip:** `suglow-BRAND-LOGOS-2026-10-19.zip` (পুরো কোডবেস — আগের BRAND-DIRECTORY ও PAGES-SEO রিলিজের সব পরিবর্তনও এতে আছে)

## কী আসছে

- ৮২টা ব্র্যান্ডের ছবি `public/images/art/brands/<slug>.webp` — সব একই মাপ (600×375, ব্র্যান্ড টাইলের আকার)।
  - ৫৩টা **আসল অফিসিয়াল লোগো** (Wikipedia/Wikimedia Commons বা ব্র্যান্ডের নিজের ওয়েবসাইট থেকে)।
    ছোট লোগোগুলো (COSRX, Sensodyne, Olay, Cetaphil, Isntree, Garnier, APLB, Anua) Higgsfield দিয়ে
    upscale করে ঝকঝকে করা হয়েছে; অক্ষরের আকার বদলায়নি।
  - ২৯টা ব্র্যান্ডের অফিসিয়াল লোগো অনলাইনে পাওয়া যায়নি — এগুলো দোকানের ফন্টে সঠিক বানানে নামের কার্ড।
- নতুন কমান্ড `php artisan brands:attach-art` — যে ব্র্যান্ডের এখনো ছবি নেই শুধু সেগুলোতে ছবি বসায়
  (Admin → Brands-এ আপলোড করা ছবি কখনো বদলায় না)। দ্বিতীয়বার চালালে কিছুই বদলায় না।
  `--dry-run` দিলে শুধু দেখায় কী হবে।
- কোনো নতুন migration নেই। কোনো নতুন composer প্যাকেজ নেই (composer.lock-এ শুধু ৬টা symfony
  প্যাকেজের ভার্সন PHP 8.3-এর জন্য পিন করা), তাই `composer dump-autoload`-ই যথেষ্ট।

## এক ক্লিকে ডিপ্লয় (SSH-এ একবার পেস্ট করো)

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-BRAND-LOGOS-2026-10-19.zip && rm suglow-BRAND-LOGOS-2026-10-19.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache && php artisan brands:attach-art && php artisan seo:llms && php artisan sitemap:generate; php artisan up
```

শেষের `; php artisan up` ইচ্ছা করে `&&` নয় — মাঝের কোনো ধাপ ব্যর্থ হলেও সাইট আবার চালু হবে
(কোন ধাপে আটকেছে সেটা স্ক্রিনে দেখা যাবে, সেটা আমাকে পাঠাও)।

## একই কাজ, এক লাইনে এক কমান্ড

```
cd ~/domains/suglow.com/public_html
php artisan down --retry=60
unzip -o suglow-BRAND-LOGOS-2026-10-19.zip
rm suglow-BRAND-LOGOS-2026-10-19.zip
composer dump-autoload
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan brands:attach-art
php artisan seo:llms
php artisan sitemap:generate
php artisan up
```

`bash scripts/deploy.sh` চালাবে না (এই হোস্টিং-এ sodium নেই)। `config:cache` / `optimize` চালাবে না।

## ডিপ্লয়ের পর যাচাই

1. সাইট চালু আছে কিনা (200 আসা উচিত):
   `curl -s -o /dev/null -w "%{http_code}\n" https://suglow.com/`
2. কতগুলো ব্র্যান্ডের নিজের ছবি আছে (৮০+ আসা উচিত; ০ মানে `brands:attach-art` চলেনি):
   `curl -s "https://suglow.com/api/frontend/product-brand?paginate=0&status=5" | grep -o '"cover":"[^"]*' | grep -vc images/default`
3. ব্রাউজারে https://suglow.com/brands খুলে দেখো — প্রতিটা টাইলে লোগো।

## পরে ঠিক করার মতো (Admin → Brands)

কিছু ব্র্যান্ডের নামের বানান ভুল/ডুপ্লিকেট: cadbary → Cadbury, listering → Listerine,
HIMALOYA → Himalaya, THA ORDINARY ও the ordinary (একই), seba med → Sebamed, JOHNSON''S → Johnson's,
dahing → Dashing, BRIBRI ও BRIBRIB (একই), WISH CARE ও Wishcare (একই), LAIKO → LAIKOU।
লোগোতে সঠিক বানানই আছে; নাম বদলালেও লোগো থেকে যাবে।
