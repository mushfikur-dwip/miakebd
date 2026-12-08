# DEPLOY — প্রোডাক্ট সেভ ফিক্স + বাংলা Shipping & Return + নতুন ফুটার (SHOP-FIXES, 2026-10-24)

ZIP: `suglow-SHOP-FIXES-2026-10-24.zip` (পুরো কোডবেস)। ডাটাবেস মাইগ্রেশন নেই, নতুন composer প্যাকেজ নেই।
নতুন বিল্ড: `app-D8vkgzqw.js`। টেস্ট: PHPUnit ৮০১/৮০১, npm ১৬২/১৬২ — সব পাস।

## কী বদলেছে

1. **ডিলিট করা প্রোডাক্ট আবার অ্যাড করা যায় (422 ফিক্স)।** ডিলিট করলে প্রোডাক্ট শুধু লুকিয়ে থাকত, কিন্তু তার
   বারকোড/SKU আটকে থাকত — তাই একই বারকোডে আবার সেভ করলে "sku already taken" (422)। এখন একই বারকোড
   আবার দিলে সেভ হয়; ডিলিট করা পুরনো প্রোডাক্টটা থেকে যায়, শুধু তার SKU-র শেষে `-deleted-<id>` বসে
   (পুরনো অর্ডারে পড়া যায়)। চালু থাকা প্রোডাক্টের বারকোড আগের মতোই দ্বিতীয়বার নেওয়া যায় না।
2. **সব প্রোডাক্টে বাংলা Shipping & Return** (ফাঁকা ট্যাবের বদলে): ক্যাশ অন ডেলিভারি; রংপুর ৳৫০ / ঢাকা ৳৯৫ /
   অন্যান্য ৳১২০; কনফার্মের পর **৪৮ ঘণ্টার মধ্যে ডেলিভারি**; রিটার্নে **আনবক্সিং ভিডিও বাধ্যতামূলক**, ৩ দিনের
   মধ্যে জানাতে হবে; ০১৭০৯৭৮৬৩৩০ (ট্যাপে কল)। "৭২ ঘণ্টায় উত্তর" বাদ। কোনো প্রোডাক্টে অ্যাডমিনে নিজে লিখলে
   সেটাই দেখাবে। লেখাটা এক জায়গায়: `app/Support/ShippingReturnText.php`।
3. **ফুটারের উপরে ট্রাস্ট স্ট্রিপ:** নিশ্চিন্তে কেনাকাটা (১০০% অরিজিনাল পণ্য) · সারা বাংলাদেশে ডেলিভারি ·
   পাশে আছি সবসময় — একই ধাঁচের নতুন আইকন, হালকা অ্যানিমেশন (টিক-চিহ্ন আঁকা হয়, হোভারে আইকন রঙিন হয়)।
   ফোনে তিনটা পাশাপাশি এক সারিতে, নিচে ছোট এক লাইন।
4. **ফুটারে শুধু WhatsApp বোতাম:** নম্বরের বোতাম সরানো; সবুজ "WhatsApp-এ মেসেজ করুন" — চাপলেই WhatsApp-এ
   শপের নম্বরে চ্যাট খোলে।
5. **অদৃশ্য তীর-আইকন ঠিক:** "Explore All Products", হিরোর "Shop now", ব্লগ কার্ডে তীর এতদিন ফাঁকা ছিল
   (আইকন-ফন্টে ওই নামের আইকনই নেই) — এখন দেখা যায়। ফুটারের দোকানের ফোন আইকনও।

## ডিপ্লয় (SSH) — এক লাইনে

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o suglow-SHOP-FIXES-2026-10-24.zip && rm suglow-SHOP-FIXES-2026-10-24.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up
```

## ডিপ্লয় (SSH) — এক এক করে

```
cd ~/domains/suglow.com/public_html
php artisan down
unzip -o suglow-SHOP-FIXES-2026-10-24.zip
rm suglow-SHOP-FIXES-2026-10-24.zip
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
`build/assets/app-D8vkgzqw.js` এলে নতুন বিল্ড লাইভ। `app-udsesgko.js` এলে unzip হয়নি।

১ মিনিট পরে (API ৬০ সেকেন্ড ক্যাশ থাকে):
```
curl -s https://suglow.com/api/frontend/product/show/skino-miracle-anti-acne-cleansing-foam100ml | grep -c "আনবক্সিং ভিডিও"
```
`1` এলে নতুন বাংলা লেখা চালু।

তারপর অ্যাডমিনে যে প্রোডাক্টটা আটকে ছিল সেটা একই বারকোডে আবার অ্যাড করুন — সেভ হবে।

## আপনাকে হাতে করতে হবে: ১০টা প্রোডাক্টের ছবি আবার আপলোড

এই ১০টা প্রোডাক্টের ছবির ফাইল সার্ভার থেকে হারিয়ে গেছে (সেপ্টেম্বরের আপলোড, ফোল্ডারগুলোই নেই — সার্ভারে
যাচাই করা)। তাই দোকানে ছবি ভাঙা দেখায় আর অ্যাডমিনে ডিফল্ট `preview.png` ছবি দেখায় — এটাই "সব ছবি এক রকম
হয়ে যায়"। কোড দিয়ে হারানো ফাইল ফেরানো যায় না; অ্যাডমিন → Products → প্রোডাক্ট খুলে → Images ট্যাবে পুরনো
ছবি মুছে নতুন ছবি দিন:

1. bright-lustrous-lip-essence-lip-glow-oil
2. kiss-beauty-24kgold-repair-and-moisturizing-primer-40ml3ml
3. bob-24k-gold-serum-face-primer-hyaluronic-acid-ll-aurum-glow-30ml
4. sheglam-good-grip-hydrating-primer-base-hydratante-good-grip-45ml
5. emami-7oils-in-one-non-sticky-hair-oil-strong-inside-set-outside-100ml
6. sheglam-pomplexion-pro-long-lasting-breathable-matte-foundation…
7. sheglam-setting-spray-control-long-lasting-24h-skinfinite-fixer…
8. fit-me-make-up-fix-24h-control-long-lasting-maybelline-skin-fixer-spray
9. waterproof-and-long-lasting-lip-linar-lively-24h-beauty-glazed
10. karite-cat-make-up-fix-spray-anti-oxidant-and-soothing-135ml
