# DEPLOY — কার্ডে Add to Cart আর Buy Now দুটোই, নতুন বাটন-রঙ, দুটো ঠিক করা (BUY-NOW-V2, 2026-10-23)

ZIP: `suglow-BUY-NOW-V2-2026-10-23.zip` (পুরো কোডবেস)। **ডাটাবেস মাইগ্রেশন নেই, নতুন composer প্যাকেজ নেই, PHP বদলায়নি।**
JS বিল্ড বদলেছে: ডিপ্লয়ের পরে `app-8x9S_Yjv.js` আসবে (এখন লাইভে `app-DoeCPeJb.js`, মানে আগের BUY-NOW জিপ বসানো আছে; ২৩ অক্টোবর চেক করা)।

আগের BUY-NOW জিপের উপরে বদলানো ফাইল: প্রোডাক্ট কার্ড (`ProductListComponent.vue`), প্রোডাক্ট পেজ (`ProductDetailsComponent.vue`), কার্ডের লোডিং-কঙ্কাল, `app.css`-এর রঙের মান, দুটো টেস্ট ফাইল, আর নতুন বিল্ড।

**ডিপ্লয়ের পরে ব্রাউজারে Ctrl+Shift+R (ফোনে রিফ্রেশ) দিন।**

## কী বদলেছে

1. **কার্ডে দুটো বাটনই লেখাসহ:** উপরে "Add to Cart", নিচে "Buy Now"। পাশাপাশি দিলে ফোনের কার্ডে বাংলা "কার্টে যোগ করুন" আঁটে না, তাই একটার নিচে আরেকটা। ফোনে ব্যাগ আইকন লুকানো থাকে যাতে ৩২০ px ফোনেও লেখা এক লাইনে থাকে; কম্পিউটারে আইকন দেখা যায়।
   শেড/সাইজওয়ালা প্রোডাক্টে দুটো বাটনই প্রোডাক্ট পেজ খোলে। স্টক শেষ হলে শুধু "Stock Out"।
2. **নতুন বাটন আর আইকনের রঙ (অন্য সাইট দেখে):**
   - Shajgoj: প্রোডাক্ট পেজে গোলাপি ভরাট "ADD TO CART" (#FF3D71), কার্ডেও ভরাট বাটন।
   - Daraz: "Buy Now" আর "Add to Cart" দুটো সমান, দুটো আলাদা উজ্জ্বল রঙ।
   - তাই গাঢ় বাদামি বাটন বাদ। এখন **Add to Cart = লোগোর হালকা গোলাপি (blush), গাঢ় গোলাপি লেখা**; **Buy Now = উজ্জ্বল গোলাপি #C15246, সাদা লেখা**।
     আগের ধূসরাটে গোলাপি #AB5D55-এর চেয়ে প্রাণবন্ত, তবু লোগোর একই রঙ-পরিবারে; সাদা লেখা ৪.৬:১ (WCAG AA পাস)।
   - **হার্ট বাটন** গোলাপি (সেভ হলে গাঢ় গোলাপি আর ভরা হার্ট); **পরিমাণের − + আইকন** গোলাপি (আগে কালো)।
   - দাম, লিংক, ছাড়ের ব্যাজও নতুন গোলাপিতে। শিরোনাম আর footer লোগোর বাদামিই থাকছে। অ্যাডমিন প্যানেল আগের মতো।
3. **ঠিক করা ১:** রিভিউয়ের নিচে "Read more"-এর তীর আইকন দেখা যেত না (আইকন ফন্টে ওই নাম নেই)। এখন নিচমুখী তীর দেখা যায়।
4. **ঠিক করা ২:** বাংলায় "ফ্ল্যাশ বিক্রয়" ব্যাজ ফোনের কার্ডে হার্টের নিচে ঢুকে যেত। এখন ব্যাজ ছবির নিচে বাঁয়ে, ছাড়ের ব্যাজের ঠিক উপরে।

## যাচাই

- JS টেস্ট: ১৪৮/১৪৮ পাস (`npm test`)। নতুন টেস্ট দেখে: কার্ডে দুটো বাটনের লেখা আছে, ফ্ল্যাশ ব্যাজ হার্টের পাশে বসে না, কার্ড আর প্রোডাক্ট পেজের প্রতিটা আইকন ফন্টে আছে।
- PHPUnit পুরো স্যুট পাস (in-memory sqlite, config ক্যাশ ছাড়া)।
- `npm run build` ঠিক আছে; জিপ `scripts/test-release.ps1` দিয়ে যাচাই করা।
- আসল কম্পোনেন্ট আর আসল CSS দিয়ে Chrome-এ দেখা: কার্ড ৩২০ ও ৩৬০ px ফোনে আর ডেস্কটপে (বাংলা ও ইংরেজি), "Added" অবস্থা, প্রোডাক্ট পেজের সারি ফোনে, ফোনের নিচের বার।

## ডিপ্লয় (SSH)

জিপটা `~/domains/suglow.com/public_html`-এ আপলোড করে এক লাইনে:

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o -q suglow-BUY-NOW-V2-2026-10-23.zip && rm suglow-BUY-NOW-V2-2026-10-23.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up ; ls public/build/assets/app-8x9S_Yjv.js
```

শেষের `; php artisan up` ইচ্ছে করেই `&&` না: মাঝের কোনো ধাপ ফেল করলেও সাইট ফিরে আসবে। শেষ কমান্ড ফাইলের নাম দেখালে নতুন বিল্ড বসেছে; "No such file" দেখালে বসেনি।

একটা একটা করে:

```
cd ~/domains/suglow.com/public_html
php artisan down --retry=60
unzip -o -q suglow-BUY-NOW-V2-2026-10-23.zip
rm suglow-BUY-NOW-V2-2026-10-23.zip
composer dump-autoload
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan up
ls public/build/assets/app-8x9S_Yjv.js
```

`bash scripts/deploy.sh` চালাবেন না (এই হোস্টে sodium নেই)। সার্ভারে কখনো `config:cache`, `optimize` বা `storage:link` চালাবেন না, আর cPanel File Manager দিয়ে আনজিপ করবেন না।

## ডিপ্লয়ের পরে চেক

1. নতুন বিল্ড এসেছে (`build/assets/app-8x9S_Yjv.js` আসা উচিত):
   ```
   curl -s -L https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
   ```
2. রুট ক্যাশ ঠিক আছে (401 আসা উচিত; 404 মানে route:cache হয়নি):
   ```
   curl -s -L -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" https://suglow.com/api/admin/product
   ```
3. ব্রাউজারে Ctrl+Shift+R, তারপর:
   - হোম পেজের কার্ড: হালকা গোলাপি "Add to Cart", তার নিচে উজ্জ্বল গোলাপি "Buy Now"। Add to Cart চাপলে সবুজ "Added", পেজেই থাকে। Buy Now চাপলে চেকআউট।
   - ফোনে বাংলায়: দুটো বাটনের লেখা এক লাইনে; ফ্ল্যাশ সেলের প্রোডাক্টে "ফ্ল্যাশ বিক্রয়" ব্যাজ ছবির নিচে বাঁয়ে, হার্টের সাথে লাগে না।
   - প্রোডাক্ট পেজ: গোলাপি হার্ট বাটন, গোলাপি − +, হালকা গোলাপি Add to Cart আর উজ্জ্বল গোলাপি Buy Now; রিভিউয়ের নিচে "Read more"-এর পাশে তীর।
   - অ্যাডমিন প্যানেল: রঙ আগের মতোই।

## ফিরিয়ে নিতে চাইলে

আগের `suglow-BUY-NOW-2026-10-23.zip` একই কমান্ডে বসালে আগের অবস্থা (ডাটাবেসে কিছু বদলায়নি)।
