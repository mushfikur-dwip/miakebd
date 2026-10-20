# Store pages for suglow.com: About us, Support, Legal and the policies

Drafted 2026-10-19 from facts in the code and on the live site. Each `.html` file here holds one
page body, ready to paste into **Admin → Settings → Pages**. Nothing is in the database until
someone pastes it there. Do not write pages from this machine: the local `.env` points at the
production database.

## Before you publish

1. **Change the Rangpur delivery charge to ৳50** in Admin → Settings → Order Areas. The owner set
   it at ৳50 on 2026-10-19, and the pages say ৳50, but the live checkout still charged ৳60 that
   day. The policy and the checkout must agree.
2. All `[[CONFIRM` markers were resolved on 2026-10-19, dated "Last updated: 19 October 2026".
   Facts still unknown were left out rather than guessed, so add them when you have them:
   - legal business name and trade licence number: the Legal page's "Business information",
     Terms section 1 and Privacy "Who we are" say only "Suglow";
   - bKash as a payment method: not mentioned, because online payment is off at checkout
     (bKash refunds are mentioned);
   - court of jurisdiction, opening the parcel in front of the rider, and the rule for refused
     parcels: not mentioned;
   - return window: 3 days (the draft default, never changed by the owner).

## The pages

The footer and the checkout list pages by when they were created, oldest first. So **add the new
pages in the order below**: the checkout line then reads "I agree to the Terms and Conditions,
Privacy Policy, Return and Refund Policy, Shipping and Delivery Policy."

| File | In the admin | Title (type exactly) | Address | Menu Section |
|---|---|---|---|---|
| `about-us.html` | **Edit** existing page | About us | /page/about-us | **Support** (was Legal) |
| `support.html` | **Edit** existing page | Support | /page/support | Support |
| `legal.html` | **Edit** existing page | Legal | /page/legal | **Support** (was Legal) |
| `terms-and-conditions.html` | Add page, 1st | Terms and Conditions | /page/terms-and-conditions | Legal |
| `privacy-policy.html` | Add page, 2nd | Privacy Policy | /page/privacy-policy | Legal |
| `return-and-refund-policy.html` | Add page, 3rd | Return and Refund Policy | /page/return-and-refund-policy | Legal |
| `shipping-and-delivery-policy.html` | Add page, 4th | Shipping and Delivery Policy | /page/shipping-and-delivery-policy | Legal |

Why:

- **The address is made from the title** every time the page is saved (`Str::slug`). Renaming
  "About us" or "Legal" would move the page and break existing links, Google results and
  llms.txt. Write "and", never "&": "Terms & Conditions" becomes `/page/terms-conditions`.
- **Every page in the Legal menu section is listed in the checkout's "I agree to …" line.**
  About us and the Legal index page are not policies, so they move to the Support section
  (the footer's "Quick Links" column).
- There is no Cookie Policy page: at the owner's request the only mention of Facebook and TikTok
  tracking is one sentence in the Privacy Policy. Keep that sentence. Meta's and TikTok's
  advertising terms require a privacy-policy notice wherever their pixels run.

## How to paste a page

The admin editor (Quill) has no HTML view, so paste the rendered page, not its source:

1. Double-click the `.html` file so it opens in Chrome. You will see the formatted page.
2. Click on the page, press **Ctrl+A**, then **Ctrl+C**.
3. In Admin → Settings → Pages, open the page (or Add Page). Fill in Title, Menu Section and
   Status = Active as in the table.
4. Click inside **Description**. If it has old text, press **Ctrl+A** there first. Then press
   **Ctrl+V**.
5. Check the editor shows bold headings, bullet lists and links. If any link turned blue in the
   editor, select all (Ctrl+A), open the text colour button **A** and pick the first (black)
   swatch. That removes copied colours only. Headings and links stay.
6. Save, then open the page on suglow.com to check it.

Tested 2026-10-19 against Quill 1.3.7, the same version as the admin. Headings, paragraphs,
blank lines, bullet lists, bold text and phone/email/web links all come through. Quill adds
"open in new tab" to links, which is fine.

## Page styling (needs the next deploy)

On the live site, headings and links inside CMS pages looked exactly like body text: Tailwind's
reset overrides Quill's theme styles. `resources/js/components/frontend/page/PageComponent.vue`
now styles them like blog articles (bold headings, brand-coloured underlined links, paragraph
spacing) and hides the empty spacer lines, which the new margins replace.

The pages read fine before that deploy: the blank lines in the drafts keep sections apart. They
look better after it. The change ships with the next `npm run build` + full-codebase zip
(see `DEPLOY-STEPS.md`).

## After publishing

Run on the server, from the site directory:

```bash
php artisan seo:llms
php artisan sitemap:generate
php artisan indexnow:submit
```

- The storefront's page list is cached for up to 5 minutes. Saving in the admin clears it, so
  the footer and checkout update on the next page load.
- `sitemap:generate` and `seo:llms` also run every night (02:00 and 02:10); running them now
  just saves a day. The sitemap picks up every active page by itself.
- llms.txt lists every active page once the `GenerateLlmsTxt` change from 2026-10-19 is deployed.
  Before that deploy it links only About us, Support and Legal; the Legal page links to the rest.

## Check

```bash
curl -s https://suglow.com/api/frontend/page | grep -o '"slug":"[^"]*"'
```

You should see `about-us`, `support`, `legal`, `terms-and-conditions`, `privacy-policy`,
`return-and-refund-policy` and `shipping-and-delivery-policy`. Then open the checkout and check
the "I agree to …" line lists the four policies.

## Facts used, and where they came from

- Phone 01709786330, 24/7, Bangla and English: `App\Support\SiteSchema`.
- Email support@suglow.com and company address: live Admin → Settings → Company.
- Outlets: `SiteSchema` and the footer. The Prime outlet is on Badarganj Road (owner,
  2026-10-19). The outlet record in Admin → Outlets still says "Pirjabad Road".
- Delivery charges: Rangpur ৳50, Dhaka ৳95, every other district ৳120 (owner, 2026-10-19; the
  ৳120 is the live area-wise default). The checkout matches by **district**, so "Dhaka" means the
  whole Dhaka district, not only the city. Change the Shipping page if these settings change.
  No free-delivery line: the page points to the Offers page instead.
- Returns (owner, 2026-10-19): no change-of-mind returns, even unopened. Accepted returns come
  back to either Rangpur shop or by courier. Refunds go to bKash or wallet balance within 7 days,
  which is also used for cancelled and undelivered orders.
- Quality (owner, 2026-10-19): every product is checked for condition before it is sent.
- Delivery in 1-3 days: the `<noscript>` copy in `master.blade.php`.
- Payment: cash on delivery and wallet balance are on. **Online payment (bKash) is switched off
  at checkout right now** (`site_online_payment_gateway` = off), so bKash wording is marked
  `[[CONFIRM`.
- Cancelling: customers can cancel their own order only while it is Pending
  (`FrontendOrderService::changeStatus`).
- Returns: account → Order History → delivered order → Return Request, with a reason and up to
  5 photos; staff accept or reject with a reason (`ReturnAndRefundService`). Automatic wallet
  refunds are off, so refunds are paid by hand.
- Wrong-price cancellations: the Bangla checkout notice in the admin settings.
- Imports from South Korea, Japan, Malaysia, Thailand and Indonesia, every product authentic:
  the owner, 2026-10-19. The homepage FAQ/schema, `<noscript>`, `CollectionSeo` and llms.txt
  were updated to match the same day (uncommitted, ships with the next deploy). The two short
  homepage meta descriptions in `master.blade.php` still say "Malaysia, Thailand & Indonesia",
  because the full list would make them too long.
- Bangladesh rules the drafts stay within: Consumer Rights Protection Act 2009 (complaints to
  DNCRP, hotline 16121). The Digital Commerce Operation Guidelines 2021 set delivery within 5 days
  in the same city and 10 days elsewhere, refunds within 10 days when an order is not delivered,
  complaints answered within 72 hours, business records kept 6 years, and disclosure of how
  personal data is used.
