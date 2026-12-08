# ডিপ্লয়: হোমপেজের চওড়া ব্যানার পুরোটা দেখানো (BANNER-FIT) — ২০২৬-১১-০৩

ZIP: `suglow-BANNER-FIT-2026-11-03.zip` (পুরো কোডবেস)। নতুন বিল্ড: `app-DT08dneY.js`।

বেস: `suglow-TRUST-PAGES-2026-11-03.zip` + শুধু ২টা ফাইল (ব্যানার আর তার টেস্ট)।

**TRUST-PAGES এখনো লাইভ হয়নি** (লাইভ আছে CHATGPT-VISIBILITY, বিল্ড `app-DpVPUJ5d.js`)। About us / Legal / Support পেজ এখনো প্রায় ফাঁকা, আর হোমপেজে এখনো পুরনো Facebook share লিংক আছে। এই zip-এ TRUST-PAGES-এর সব কাজও আছে, তাই:

- **শুধু এই zip দিলেই চলবে** — TRUST-PAGES আলাদা করে দিতে হবে না।
- **`php artisan migrate --force` চালাতেই হবে** (TRUST-PAGES-এর দুটো মাইগ্রেশন: About us / Legal / Support পেজের লেখা বসায়, আর Facebook / Instagram লিংক ঠিক করে)। তার আগে phpMyAdmin থেকে ডাটাবেস export করে নিন।
- এর পরে পুরনো কোনো zip (TRUST-PAGES, CHATGPT-VISIBILITY, UPLOAD-SAFETY ইত্যাদি) আর দেবেন না — দিলে ব্যানার আবার কাটা দেখাবে।

TRUST-PAGES-এর বিস্তারিত zip-এর ভেতরের `DEPLOY-TRUST-PAGES-2026-11-03.md`-এ।

টেস্ট (পরিষ্কার কপিতে, এই zip-এর কোড দিয়ে): PHPUnit ১২৩৮/১২৩৮ (১০,৩৯১ অ্যাসারশন), npm ২৮০/২৮০ — সব পাস। নতুন composer প্যাকেজ নেই।

## কী বদলাল

**ব্যানার (এই কাজ)**

- হোমপেজে হিরোর নিচের চওড়া ব্যানার ("শীত আসছে, ত্বক রেডি তো?") কম্পিউটার আর ট্যাবে উপর-নিচে কাটা যাচ্ছিল: উপরের "PRE-WINTER OFFER" লেখা, নিচের "৮০% ছাড়" সিল, আর একদম নিচের ব্র্যান্ডের সারি (NIVEA, VASELINE, ANUA…) দেখা যাচ্ছিল না।
- কারণ: ২০২৬-১০-২৩ থেকে এই ব্যানার ৩০০px উঁচু একটা চিকন পট্টিতে মাঝখান থেকে কেটে দেখানো হতো। অথচ অ্যাডমিন ব্যানার চায় ১৬৮৯×৬০০ মাপে, তাই ছবির উপর-নিচের প্রায় এক-চতুর্থাংশ কাটা পড়ত।
- এখন ব্যানার সব স্ক্রিনে পুরোটা দেখায়, যে মাপে বানানো হয়েছে সেই মাপেই (কম্পিউটারে প্রায় ১১২০×৩৯৮, ট্যাবে ৭২১×২৫৬, ফোনে আগের মতোই পুরোটা)। পেজ লোডের সময় ব্যানারের জায়গা আগে থেকেই রাখা থাকে, তাই ছবি আসার পর নিচের অংশ লাফায় না।
- ফলে ব্যানারটা কম্পিউটারে আগের চেয়ে একটু উঁচু (৩০০px-এর জায়গায় প্রায় ৪০০px)। নতুন ব্যানার আগের মতোই ১৬৮৯×৬০০ মাপে বানান — জরুরি লেখা কিনারার কাছে থাকলেও কাটবে না।

**TRUST-PAGES (এই zip-এ আছে)** — About us, Legal আর Support পেজে আসল লেখা বসে (শুধু যেটা এখন ফাঁকা), Facebook লিংক share লিংক থেকে `facebook.com/suglow01` হয়, Instagram `instagram.com/suglow00` বসে। আপনার নিজে লেখা কিছু বদলায় না।

## কমান্ড — এক লাইনে (SSH)

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-BANNER-FIT-2026-11-03.zip && rm suglow-BANNER-FIT-2026-11-03.zip && composer dump-autoload && php artisan optimize:clear && php artisan migrate --force && php artisan route:cache && php artisan view:cache && php artisan sitemap:generate ; php artisan up
```

## কমান্ড — একটা একটা করে

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-BANNER-FIT-2026-11-03.zip
rm suglow-BANNER-FIT-2026-11-03.zip
composer dump-autoload
php artisan optimize:clear
php artisan migrate --force
php artisan route:cache
php artisan view:cache
php artisan sitemap:generate
php artisan up
```

## ডিপ্লয়ের পর চেক

1. বিল্ড লাইভ কিনা:
   ```
   curl -s -A "Mozilla/5.0" https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
   ```
   `build/assets/app-DT08dneY.js` আসা উচিত। পুরনো নাম এলে zip ঠিকমতো unzip হয়নি।
2. মাইগ্রেশন চলেছে কিনা:
   ```
   php artisan migrate:status | grep -E "2026_11_03|pending" -i
   ```
   দুটো `2026_11_03_…` লাইনেই `Ran`, আর কোনো লাইনে `Pending` থাকবে না।
3. About us পেজে লেখা এসেছে কিনা:
   ```
   curl -s -A "Mozilla/5.0" https://suglow.com/page/about-us | grep -c "Who we are"
   ```
   ১ বা তার বেশি আসা উচিত। ব্রাউজারে /page/about-us, /page/legal, /page/support খুলেও দেখুন।
4. Facebook লিংক ঠিক হয়েছে কিনা:
   ```
   curl -s -A "Mozilla/5.0" https://suglow.com/ | grep -o '"sameAs":\[[^]]*\]'
   ```
   `facebook.com/suglow01` আর `instagram.com/suglow00` থাকবে, কোনো `share/` লিংক থাকবে না।
5. ব্রাউজারে suglow.com খুলে (Ctrl+F5) হিরোর নিচের ব্যানার দেখুন: উপরে "PRE-WINTER OFFER", বাঁয়ে পুরো "৮০% ছাড়" সিল, আর একদম নিচে ব্র্যান্ডের নামের সারি — সব পুরোটা দেখা যাবে।
