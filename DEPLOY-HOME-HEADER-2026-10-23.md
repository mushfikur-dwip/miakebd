# DEPLOY — হোমপেজ সাজানো + হেডারে কল ও সোশ্যাল আইকন (HOME-HEADER, 2026-10-23)

ZIP: `suglow-HOME-HEADER-2026-10-23.zip` (পুরো কোডবেস)। ডাটাবেস মাইগ্রেশন নেই, নতুন composer প্যাকেজ নেই।
নতুন বিল্ড: `app-DgvTwOBp.js`।

**এটাই দিন।** একটু আগের `suglow-HOME-LAYOUT-2026-10-23.zip`-এর সবকিছু এতে আছে — ওটা আর লাগবে না।
ভিত্তি: লাইভের SOCIAL রিলিজ (`app-CGGKylAt.js`); SEO সেশনের চলমান অসমাপ্ত কাজ ইচ্ছা করেই এতে নেই।
বদলেছে মোট ৬টা সোর্স ফাইল + নতুন বিল্ড: HomeComponent, SliderComponent, HomeBannerComponent,
FrontendNavBarComponent, resources/css/app.css, tests/js/socialLinks.test.js।

## কী বদলেছে

1. **লেখা এখন ব্যানারের নিচে, ছোট স্ট্রিপ-কার্ডে।** "Find your everyday glow." + Explore All Products
   হিরোর নিচে হালকা গ্রেডিয়েন্ট কার্ডে — কম্পিউটারে লেখা বাঁয়ে বোতাম ডানে (~১২০px), ফোনে আরও ছোট
   (~১১০px; বিবরণ লাইনটা শুধু বড় স্ক্রিনে)। অ্যাডমিনের তিনটা লাইন (Settings → Site → Homepage
   introduction) আর h1 আগের মতোই (SEO অক্ষুণ্ণ)।
2. **নিচের ফিক্সড ব্যানার স্লিম।** কম্পিউটারে ~৩০০px (আগে ~৪০০px), মাঝ থেকে ক্রপ — পূজা ব্যানারের হেডলাইন
   ও নিচের লেখা আস্ত থাকে (যাচাই করা)। **ভবিষ্যতে এই ঘরে ~১৬৮৯×৩০০ বা আরও পাতলা আর্টওয়ার্ক দিলে তা না
   কেটে আস্তই দেখাবে।** ফোনে পুরো ব্যানার, আগের মতো।
3. **ফোন হেডারে কল + সোশ্যাল আইকন।** লোগোর ডানের ফাঁকা জায়গায়: 📞 (ট্যাপেই ২৪/৭ নম্বরে কল), Facebook,
   YouTube, তারপর সার্চ — সব ৪০px টাচ-টার্গেট। সোশ্যাল আইকন সর্বোচ্চ ২টা দেখায় (বাকিগুলো মেনু আর ফুটারে),
   তাই ৩৬০px ফোনেও হেডার ভাঙে না। নতুন প্রোফাইল Admin → Settings → Social Media-তে দিলেই আসবে।
4. **ছোট ফিক্স:** ডেস্কটপ হেডারের 24/7 SUPPORT-এর ফোন আইকনটা এতদিন নিঃশব্দে খালি ছিল (ফন্টে `lab-line-call`
   নামের আইকনই নেই) — এখন দেখা যায়।
5. **ক্যারোসেল-সুরক্ষা।** Swiper-এর মূল লেআউট নিয়মের কপি মেইন স্টাইলশিটে — CDN থেকে একটা CSS ফাইল কখনো
   লোড না হলেও হিরো আর ভেঙে ছড়িয়ে পড়বে না।

টেস্ট: npm test ১৫৫/১৫৫ পাস (এই রিলিজের ফোল্ডারে)। PHP ফাইল লাইভের সাথে বাইট-সমান — PHP আচরণ বদলায়নি।

## ডিপ্লয় (SSH) — এক লাইনে

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-HOME-HEADER-2026-10-23.zip && rm suglow-HOME-HEADER-2026-10-23.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up
```

## ডিপ্লয় (SSH) — এক এক করে

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-HOME-HEADER-2026-10-23.zip
rm suglow-HOME-HEADER-2026-10-23.zip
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
`build/assets/app-DgvTwOBp.js` এলে নতুন বিল্ড লাইভ। `app-CGGKylAt.js` এলে unzip হয়নি।

তারপর ফোনে suglow.com (Ctrl+F5 / রিফ্রেশ):
- হেডারে 📞-তে চাপলে 01709786330 ডায়াল হয়; f আর ▶ নিজ নিজ পেজ খোলে
- ব্যানার সবার আগে, নিচে ছোট কার্ডে লেখা + Explore All Products
- পূজা ব্যানার পাতলা, লেখা কাটা পড়েনি; হিরো ঘুরছে, ডট কাজ করছে
