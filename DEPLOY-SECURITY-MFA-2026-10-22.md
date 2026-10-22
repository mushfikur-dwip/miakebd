# DEPLOY — সিকিউরিটি: কুকিতে লগইন টোকেন, স্টাফ লগইনে OTP, অডিট কমান্ড (SECURITY-MFA, 2026-10-22)

ZIP: `suglow-SECURITY-MFA-2026-10-22.zip` (পুরো কোডবেস)। **ডাটাবেস মাইগ্রেশন নেই, নতুন composer প্যাকেজ নেই।**
JS বিল্ড বদলেছে: ডিপ্লয়ের পরে `app-0BwvIr3r.js` আসবে (আগে `app-5phUlDht.js`)।

লাইভে এখন SHOP-FIX জিপ আছে (চেক করা হয়েছে: `app-5phUlDht.js`)। এই জিপ সেটার উপরে শুধু আজকের সিকিউরিটি কাজ যোগ করে।

## ছবির তালিকার কোনটা আগে থেকেই ছিল, কোনটা আজ হলো

| তালিকা | অবস্থা |
|---|---|
| SQL injection | আগেই ঠিক ছিল (সব raw SQL বাইন্ডিং দিয়ে)। আজ একটা টেস্ট যোগ হলো যাতে কেউ ভবিষ্যতে ভ্যারিয়েবল ঢুকিয়ে দিলে টেস্ট ফেল করে। |
| XSS আটকানো | **আজ:** প্রোডাক্ট/পেজ/ব্লগ/নোটের রিচ-টেক্সট সেভ করার সময় পরিষ্কার হয় (script, onclick, javascript: লিংক বাদ; ফরম্যাটিং, ছবি, ইউটিউব থাকে)। সাথে Content-Security-Policy-র নিরাপদ অংশ (object-src none, base-uri self, frame-ancestors self)। |
| CSRF | আগেই: ওয়েব রুটে CSRF টোকেন, API-তে Bearer। **আজ:** কুকি-লগইনে CSRF আটকাতে কুকি শুধু তখনই কাজ করে যখন সাথে `x-api-key` হেডার আসে (অন্য সাইটের ফর্ম সেটা পাঠাতে পারে না) + SameSite=Lax। |
| ফাইল আপলোড যাচাই | আগেই বেশিরভাগ ছিল। **আজ:** থিম লোগো (সাইজ লিমিট ছিল না), প্রোফাইল ছবি, পুশ নোটিফিকেশন ছবি — সব জায়গায় `image` + সাইজ লিমিট। |
| Broken object level authorization | আগেই ঠিক ছিল। **আজ:** অন্যের অর্ডার/রিটার্ন/রিভিউ দেখতে গেলে খালি 200-এর বদলে 404। |
| Rate limiting | আগেই (প্রতিটা রুটে নামসহ bucket)। নতুন রুটগুলোতেও আছে। |
| JWT/টোকেন সিক্রেট | **আজ:** টোকেনের idle-মেয়াদ — স্টাফ ১৪ দিন, ক্রেতা ৯০ দিন ব্যবহার না হলে টোকেন মরে যায়। যারা ব্যবহার করছে তাদের কখনো লগআউট হবে না। |
| API কী সার্ভারে রাখা | আগেই: ব্রাউজারে শুধু পাবলিক আইডি যায় (Firebase web config, pixel id)। পেমেন্ট/SMS সিক্রেট কখনো ব্রাউজারে যায় না — চেক করা হয়েছে। |
| পাসওয়ার্ড হ্যাশ | আগেই bcrypt। |
| Multi-factor auth | **আজ:** স্টাফ (admin/manager/POS) নতুন ডিভাইস থেকে লগইন করলে ফোনে SMS কোড (SMS গেটওয়ে বন্ধ থাকলে ইমেইলে)। চেনা ডিভাইস ৯০ দিন কোড ছাড়াই। ক্রেতাদের কখনো জিজ্ঞাসা হয় না। |
| CORS | আগেই শুধু suglow.com। |
| localStorage থেকে টোকেন সরানো | **আজ:** টোকেন এখন HttpOnly কুকিতে, পেজের কোনো স্ক্রিপ্ট পড়তে পারে না। পুরনো সেশনের টোকেন প্রথম লোডে নিজে থেকেই কুকিতে চলে যায় — কেউ লগআউট হবে না। |
| পারমিশন সার্ভারে | আগেই (EnsureStaff + প্রতিটা admin রুটে permission, টেস্ট দিয়ে পাহারা)। |
| Row level security | আগেই: প্রতিটা ক্রেতার endpoint নিজের user_id দিয়ে স্কোপ করা। |
| Webhook সই যাচাই | আগেই: bKash execute/query সার্ভার-টু-সার্ভার + amount/invoice/trxID মিলিয়ে দেখা, SSLCommerz validation API। |
| SSRF | **আজ:** ব্লগের ফেসবুক ভিডিও লিংক resolver এখন শুধু facebook.com/fb.watch-এ যায় (আগে redirect ধরে যেকোনো ঠিকানায় যেতে পারত)। রিপোর্ট PDF-এর লোগো এখন ডিস্ক থেকে পড়ে, আগে নিজের সাইটে HTTP কল করত TLS যাচাই বন্ধ রেখে। |
| Source map | আগেই বন্ধ। আজ টেস্ট যোগ হলো। |
| ডিফল্ট পাসওয়ার্ড/PIN | **আজ:** `php artisan security:audit` কমান্ড — কোন স্টাফ অ্যাকাউন্ট 123456-এ, কোন ব্রাঞ্চ ডিফল্ট PIN-এ, APP_DEBUG, কুকি ফ্ল্যাগ ইত্যাদি একসাথে দেখায়। ডিফল্ট পাসওয়ার্ডে লগইন করলে অ্যাডমিনকে সতর্কবার্তা দেখায়। |
| লগে সংবেদনশীল তথ্য | **আজ:** লগ লেখার আগে password/token/api_key/otp/pin/card ধরনের key-র মান `[redacted]` হয়ে যায়। |
| Vulnerable dependency | composer audit: কোনো advisory নেই। npm (production): quill 1.x (অ্যাডমিন এডিটর) আর unhead-এর useHeadSafe — দুটোরই fix মানে breaking upgrade; আমাদের ব্যবহার ঝুঁকির পথে নয় (quill শুধু স্টাফ লেখে + আজকের sanitizer; useHeadSafe ব্যবহার হয় না)। আলাদা কাজ হিসেবে রাখা হলো। |

## ক্রেতার জন্য কী বদলাবে

কিছু না। লগইন, চেকআউট, পেমেন্ট — সব আগের মতো। ফারাক শুধু ভেতরে: টোকেন এখন কুকিতে, ব্রাউজারের localStorage-এ নয়।
যারা এখন লগইন করা আছে তারা লগইন করাই থাকবে (প্রথম পেজ লোডে টোকেন কুকিতে সরে যায়)।
৯০ দিন সাইটে না এলে আবার লগইন করতে হবে — তার আগে নয়।

## স্টাফদের জন্য কী বদলাবে

- ডিপ্লয়ের পরে যে ব্রাউজার থেকে আজ (22 Oct, LOGIN-LOCK-এর পর) লগইন হয়েছে, সেটা চেনা — কোড লাগবে না।
- অন্য/নতুন ব্রাউজার থেকে লগইন করলে পাসওয়ার্ডের পর ৬ সংখ্যার কোড ফোনে SMS-এ আসবে (SMS গেটওয়ে বন্ধ থাকলে ইমেইলে)।
  ৫ বার ভুল দিলে আবার পাসওয়ার্ড থেকে শুরু। "Resend" সর্বোচ্চ ৩ বার। কোড ১০ মিনিট চলে।
- একবার কোড দিলে সেই ব্রাউজার ৯০ দিন চেনা থাকে।
- **বন্ধ করতে চাইলে:** Admin → Settings → Site → "Staff login code (OTP)" → Disable। অথবা সার্ভারে `php artisan security:mfa off`।
  কোড আসছে না আর চেনা ডিভাইসও হাতে নেই — এমন হলে SSH থেকে ওই কমান্ড।
- যার ফোন নেই (বা SMS বন্ধ) এবং ইমেইলও নেই, তার কাছে কোড পাঠানোর উপায় নেই — সে শুধু পাসওয়ার্ডে ঢুকবে, `security:audit` সেটা দেখাবে।
- `123456`-এর মতো ডিফল্ট পাসওয়ার্ডে লগইন করলে উপরে হলুদ সতর্কবার্তা আসবে "Change it now from your profile"। লগইন আটকাবে না।

## টেস্ট

- নতুন: `AuthCookieTest` (10), `StaffLoginOtpTest` (11), `TokenIdleExpiryTest` (5), `SecurityBaselineTest` (7), `SecurityAuditCommandTest` (3),
  `RichTextSanitizedOnSaveTest` (2), `HtmlSanitizerTest` (6), `RedactSecretsTest` (1); JS: `authTransport.test.js` (6), `sessionGuard.test.js` নতুন করে।
- PHPUnit পুরো স্যুট: 732 টেস্ট / 7579 assertion — প্রথম রানে একটা ফেল (আপলোড ফাইলের sandbox CSP হেডার আমার নতুন CSP-তে ঢেকে যাচ্ছিল), ঠিক করে ওই দুটো ফাইল আবার চালিয়ে পাস। JS: 125/125 পাস।

## ডিপ্লয় (SSH) — এক লাইনে

জিপটা আগে `~/domains/suglow.com/public_html`-এ আপলোড করুন, তারপর এটা একবার পেস্ট করুন:

```
cd ~/domains/suglow.com/public_html && php artisan down --retry=60 && unzip -o -q suglow-SECURITY-MFA-2026-10-22.zip && rm suglow-SECURITY-MFA-2026-10-22.zip && composer dump-autoload && php artisan optimize:clear && php artisan route:cache && php artisan view:cache ; php artisan up ; php artisan security:audit
```

শেষের `; php artisan up` ইচ্ছা করেই `&&` নয়: মাঝের কোনো ধাপ ব্যর্থ হলেও সাইট আবার চালু হবে।
শেষে `security:audit`-এর টেবিল আসবে — FAIL লাইনগুলো আপনার হাতে ঠিক করার জিনিস (নিচে দেখুন)।

## ডিপ্লয় (SSH) — এক এক করে

```
cd ~/domains/suglow.com/public_html
php artisan down --retry=60
unzip -o -q suglow-SECURITY-MFA-2026-10-22.zip
rm suglow-SECURITY-MFA-2026-10-22.zip
composer dump-autoload
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan up
php artisan security:audit
```

`bash scripts/deploy.sh` চালাবেন না (এই হোস্টিং-এ sodium নেই)। `config:cache` / `optimize` / `storage:link`-ও চালাবেন না।

## .env — ঐচ্ছিক (না দিলেও ডিফল্ট কাজ করবে)

```
SANCTUM_STAFF_IDLE_MINUTES=20160
SANCTUM_CUSTOMER_IDLE_MINUTES=129600
SESSION_SECURE_COOKIE=true
DEBUGBAR_ENABLED=false
```

`SESSION_SECURE_COOKIE=true` আর `DEBUGBAR_ENABLED=false` আগের রিভিউতেও বলা ছিল; `security:audit` না থাকলে FAIL দেখাবে।

## ডিপ্লয়ের পরে চেক

1. নতুন বিল্ড এসেছে (`build/assets/app-0BwvIr3r.js` আসা উচিত):
   ```
   curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
   ```
2. নতুন হেডার আছে (`content-security-policy: object-src 'none'; ...` আসা উচিত):
   ```
   curl -s -I https://suglow.com/ | grep -i content-security-policy
   ```
3. রুট ক্যাশ ঠিক আছে (401 আসা উচিত, 404 মানে route:cache হয়নি):
   ```
   curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" https://suglow.com/api/auth/cookie -X POST
   ```
4. **অডিট:** `php artisan security:audit` — প্রতিটা FAIL-এর পাশে কী করতে হবে লেখা থাকবে। সাধারণত:
   - Staff passwords FAIL → Admin → Administrators/Employees থেকে ওই অ্যাকাউন্টের পাসওয়ার্ড বদলান।
   - Branch cash PINs / Payment-method PIN FAIL → Cash Calculation পেজ থেকে PIN বদলান।
   - SESSION_SECURE_COOKIE / Debugbar FAIL → উপরের .env লাইন।
5. **নিজে একবার লগইন করে দেখুন** (ফোন থেকে, যেটা দিয়ে আজ লগইন হয়নি): পাসওয়ার্ডের পরে কোড চাইবে, SMS আসবে, কোড দিলে ঢুকবে।
   পরেরবার একই ফোনে কোড চাইবে না।
6. একজন ক্রেতা হিসেবে (বা গেস্ট চেকআউট) একটা অর্ডার দিয়ে দেখুন — আগের মতোই চলবে।

## কী ফিরিয়ে নেওয়া যায়

- শুধু OTP বন্ধ করতে: Settings → Site → Disable, বা `php artisan security:mfa off`। বাকি সব থাকবে।
- পুরোটা: আগের `suglow-SHOP-FIX-2026-10-22.zip` একই কমান্ডে বসালে আগের অবস্থা। কুকিতে থাকা টোকেন তখন কাজ করবে না বলে
  ক্রেতাদের একবার লগইন করতে হবে (ডাটাবেসে কিছু বদলায়নি, তাই আর কিছু হারাবে না)।
