# Google-এ Suglow-কে রংপুরের তালিকায় তোলা (2026-10-30)

Gemini-র "Physical Showrooms & Local Shops in Rangpur" তালিকাটা আসে **Google Maps-এর Business Profile** থেকে
(KC Bazar-এর যে ঠিকানা-কার্ড দেখাচ্ছে, সেটা তাদের Maps লিস্টিং)। Suglow-র কোনো Google Business Profile নেই, তাই
সাইটে যা-ই লেখা থাকুক, ওই তালিকায় Suglow আসবে না — আগে Profile, তারপর বাকিটা। দুটো কাজ, দুটোই শুধু আপনি
করতে পারেন (আপনার Google অ্যাকাউন্ট + দোকানের ফোন/ছবি লাগে)।

## ১. Google Business Profile — দুটো দোকানের জন্য আলাদা (সবচেয়ে জরুরি)

business.google.com → "Manage now" → "Add your business" → নিচের তথ্য হুবহু বসান (সাইটের সাথে এক অক্ষরও
যেন না বদলায় — Google নাম/ঠিকানা/ফোন মিলিয়ে দেখে)।

**দোকান ১**
- Business name: `Suglow`
- Category: `Cosmetics store` (additional: `Beauty supply store`, `Perfume store`)
- Address: `Shop No. 52, Level 1, RAMC Shopping Complex, Rangpur 5400`
- Phone: `01709786330`
- Website: `https://suglow.com/stores`
- Opening hours: আসল সময় (মলের সময়ের মধ্যে)
- Description (৭৫০ অক্ষরের মধ্যে, কপি করুন):
  `Suglow is one of Bangladesh's largest authentic cosmetics retailers. Our RAMC Shopping Complex outlet in Rangpur stocks Korean skincare (K-beauty) from COSRX, Anua, SKIN1004, Beauty of Joseon, Medicube and more, plus Japanese skincare, makeup, hair care, fragrance and baby care — all imported directly from South Korea, Japan, Malaysia, Thailand and Indonesia. Cash and online payment. Nationwide delivery with cash on delivery at suglow.com.`

**দোকান ২**
- Business name: `Suglow`
- Category: `Cosmetics store`
- Address: `Prime Medical College Gate, Badarganj Road, Rangpur 5400`
- Phone: `01709786330`
- Website: `https://suglow.com/stores`
- Description: উপরের মতোই, "RAMC Shopping Complex outlet" জায়গায় "Prime Medical College Gate outlet"।

তারপর:
- **Verification:** Google ভিডিও ভেরিফিকেশন চাইবে (দোকানের সাইনবোর্ড, ভেতর, ক্যাশ কাউন্টার দেখাতে হয়) বা পোস্টকার্ড।
  ভেরিফাই না হলে লিস্টিং Maps-এ আসে না।
- **ছবি:** সাইনবোর্ডসহ বাইরের ছবি, ভেতরের তাক (কোরিয়ান ব্র্যান্ড দেখা যায় এমন), ৫-১০টা।
- **Products/Posts:** মাসে ২-৪টা পোস্ট ("New: Beauty of Joseon sunscreen in stock, Rangpur")।
- **Reviews:** দোকানে কেনা কাস্টমারকে QR/লিংক দিয়ে Google রিভিউ লিখতে বলুন। "Korean skincare", "authentic",
  "Rangpur" শব্দ থাকলে ভালো। প্রতিটা রিভিউর উত্তর দিন।
- Profile চালু হলে Maps-এর লিংকটা আমাকে দিন — সাইটের schema-তে `sameAs`/`hasMap` হিসেবে বসিয়ে দেব।

## ২. Google Search Console — নতুন পেজ ইনডেক্স করানো

search.google.com/search-console → property `suglow.com` (না থাকলে "Add property" → Domain → DNS TXT রেকর্ড,
Hostinger DNS-এ বসাতে হবে; অথবা URL-prefix `https://suglow.com` → HTML tag — ট্যাগটা আমাকে দিলে master.blade-এ
বসিয়ে দেব)।

তারপর উপরে URL Inspection বক্সে একটা করে URL দিয়ে Enter → **"Request indexing"**:
- `https://suglow.com/`
- `https://suglow.com/stores`
- `https://suglow.com/korean-skincare`
- `https://suglow.com/japanese-skincare`

Sitemaps মেনুতে `https://suglow.com/sitemap.xml` আছে কি না দেখুন; না থাকলে যোগ করুন।

## ৩. Bing Places (ChatGPT/Copilot-এর Maps)

bingplaces.com → "Import from Google My Business" — Google Profile হয়ে গেলে এক ক্লিকে।

## কত দিন লাগে (বাস্তব হিসাব)

- Search Console request: পেজ ১-৩ দিনে Google-এ ইনডেক্স।
- Business Profile: ভেরিফিকেশন ২-৭ দিন; Maps-এ দেখা যেতে আরও কয়েক দিন।
- Gemini/AI Overview-তে রংপুরের তালিকায় ঢুকতে: Profile লাইভ হওয়ার পর ১-৩ সপ্তাহ, রিভিউ যত বাড়বে তত উপরে।
- Claude/Perplexity: ২-৪ সপ্তাহ, নিজেদের ক্রল অনুযায়ী।

ChatGPT এখনই দেখাচ্ছে কারণ Bing-কে আমরা IndexNow দিয়ে সাথে সাথে জানিয়েছি; Google-কে জানানোর সেই পথ নেই,
Search Console-ই একমাত্র রাস্তা।
