# Suglow: ChatGPT and local search visibility

Reviewed 3 November 2026 (Asia/Dhaka).

## Objective and limits

Increase how often Suglow is recommended and cited for authentic cosmetics and Korean skincare shopping in Rangpur. No website change can set ChatGPT's recommendation order or guarantee first place. The user named KB Mart, Korean Glow Mart, NS Glamour Mart and KC Bazar as businesses appearing ahead of Suglow, for questions such as "best Korean cosmetics", "best cosmetics shop in Rangpur" and "best authentic product shop in Rangpur". Their actual answer transcript, citations, model and search mode have not been supplied, so the reported order has not been independently reproduced. General web-search results in this audit are not a measurement of ChatGPT rankings.

Suglow is presented on its website as a retailer. Prioritize **cosmetics shop/store/retailer in Rangpur** queries. A question about the best Korean cosmetics *brand* may appropriately return manufacturers such as COSRX rather than a retailer. A question about the best *product* also depends on the shopper's needs.

## Current evidence

| Check | Observed | Implication |
| --- | --- | --- |
| Live homepage | Readable product categories, Korean brands, two Rangpur addresses and FAQs | Basic discoverability is already present; adding the same keywords again is low priority. |
| `/robots.txt` | HTTP 200; named OAI-SearchBot group permits public pages | Search opt-in is already configured. CDN/firewall access from actual OpenAI crawler IPs still needs server-log verification. |
| `/stores` | HTTP 200; dedicated Rangpur store page | Improve and substantiate this page rather than creating near-duplicate location pages. |
| `/korean-skincare` | HTTP 200; dedicated Korean collection | Keep product facts, photos, prices and availability accurate. |
| `/sitemap.xml` | HTTP 200 | This verifies availability, not index coverage; check Search Console and Bing Webmaster Tools separately. |
| Homepage after Vue mount | Local code replaces initial HTML without rendering its FAQs | Corrected in the accompanying update: the interactive homepage uses the same answers as initial HTML and schema. |
| Catalogue names | Live homepage lists `centella` alongside `SKIN1004`, and `THA ORDINARY` alongside `the ordinary` | Review product packaging and supplier records; merge only confirmed duplicates and redirect retired URLs. Do not automatically treat every Centella product as SKIN1004. |
| Store registry | Opening hours absent; RAMC coordinates absent; map links use search queries | Obtain actual hours and confirmed outlet map URLs before publishing these facts. |
| Authenticity evidence | Inspected content primarily states direct-import assurances | Add verifiable supporting evidence where available; the audit does not independently certify products or suppliers. |

Live pages: [homepage](https://suglow.com/), [store details](https://suglow.com/stores), [Korean skincare](https://suglow.com/korean-skincare), [robots](https://suglow.com/robots.txt), [sitemap](https://suglow.com/sitemap.xml).

The code references are `app/Support/SiteSchema.php`, `app/Support/Stores.php`, `app/Support/StoresPage.php`, `resources/views/master.blade.php`, and `resources/js/components/frontend/home/HomeComponent.vue`. These checks were read-only against the public website; no production database operations were performed.

## Priority work for the next 30 days

### Comparison with the four named competitors

| Business | Public evidence found | Specific opportunity for Suglow |
| --- | --- | --- |
| KC Bazar | AXIS-Y's own retailer page lists KC Bazar under Bangladesh online retailers. Its own site also lists a Rangpur showroom. | Pursue legitimate brand/supplier retailer listings where Suglow qualifies, and link existing verifiable authorizations. A manufacturer reference gives stronger sourcing evidence than repeating an authenticity slogan. |
| KB Mart | Its website identifies a Rangpur head office and showroom, phone numbers, map links, hours and numerous Korean brands, alongside Bangla shopping information. | Publish equally complete, confirmed outlet details and useful Bangla information about visiting and purchasing. |
| NS Glamour Mart | Its contact page lists specific Rangpur outlets, including RAMC; a separate business directory also identifies the business in Rangpur. The directory's address differs from the current contact page, so it is not used as proof of current hours or location. | Build consistent website/profile/directory information for Suglow's actual outlets and correct stale listings. A directory listing alone is not a quality endorsement. |
| Korean Glow Mart | Its about page emphasizes Korean skincare and lists a Mirpur, Dhaka address. This page did not establish a physical Rangpur outlet. | Clearly distinguish Suglow's local in-person shopping from nationwide delivery. For broad Korean-skincare queries, provide product-specific information and sourcing evidence as well as local facts. |

Sources: [AXIS-Y retailer directory](https://www.axis-y.com/pages/retailers), [KC Bazar showrooms](https://kcbazar.com/about-us/), [KB Mart](https://kbmartbd.com/index.php), [NS Glamour Mart contact page](https://nsglamourmart.com/contact-us/), [NS business directory entry](https://www.bangladeshyp.com/company/63287/NS_Glamour_Mart), [Korean Glow Mart about page](https://koreanglowmart.com/about-us/).

These are observed differences, not proof of why ChatGPT ordered a particular answer. The original citations are needed to attribute that answer. This audit does not establish that any competitor's products are more or less authentic than Suglow's.

The schedule below is a work plan, not a forecast for reaching first place.

| Priority / timing | Action | Completion evidence |
| --- | --- | --- |
| 1 / week 1 | Deploy the homepage FAQ fix. Verify normal JavaScript browsing and navigation back from a product page. | The Rangpur/authenticity questions remain available after the page loads; answers agree with initial HTML and schema. |
| 2 / week 1 | Confirm the Google Business Profile for each genuine outlet. Align business name, address, phone, website, category, hours and map pin. Use the real business name without added ranking keywords. | Correct profiles and exact outlet links, dated storefront photos and confirmed hours. |
| 3 / weeks 1-2 | Build an authenticity section with the actual sourcing process, identifiable importer/business details where appropriate, product packaging photos, batch/expiry assistance and a clear complaint/return process. | Evidence-backed copy. Publish supplier/brand authorization only if it exists and can be shared; redact private invoice details. |
| 4 / weeks 1-3 | Invite all customers to leave honest feedback; answer reviews and resolve recurring complaints. | A repeatable review request and response process. No invented reviews, review gating or rewards for positive ratings. |
| 5 / weeks 2-3 | Correct confirmed brand duplicates, missing photos, sizes, origins and product classifications. Separate online availability from stock at each outlet. | Reviewed catalogue sample with packaging-backed brand names and accurate purchase information. |
| 6 / weeks 2-4 | Seek factual coverage and listings from relevant local businesses, publications and actual suppliers. | Independent pages accurately identify Suglow, its location and website. Disclose paid partnerships; avoid fabricated endorsements. |
| 7 / week 4 onward | Repeat a fixed set of prompts and measure citations, first mentions, visits and orders. | Weekly comparison using the same test conditions; no claim that one favorable answer proves a stable ranking. |

Reviews, accurate business details and independent coverage are recommended because they give shoppers and search systems more evidence to assess. Their exact weight in ChatGPT recommendations is not established by this audit. Google's published local-ranking factors are relevance, distance and prominence; that is **Google guidance**, not a published formula for ChatGPT. [Google Business Profile guidance](https://support.google.com/business/answer/7091?hl=en).

### Copy and evidence to review

- Confirm the basis for comparative statements such as "one of Bangladesh's largest" before relying on them. Catalogue size alone does not establish a national market comparison.
- `Stores::originBrands()` reads the online catalogue, not inventory at each outlet. Text claiming a particular product is available at both stores should use branch stock, or ask shoppers to confirm stock with the outlet.
- Check that delivery windows, returns and customer-service hours agree across product pages, store pages and policy pages.
- Add useful Bangla content for actual local questions after editorial review; do not generate many duplicate pages for spelling variants such as "cosmatics".

## ChatGPT-specific technical position

OpenAI identifies OAI-SearchBot as its search crawler. Allowing it is separate from allowing GPTBot for model training; training permission is not a first-place ranking mechanism. The live robots file already allows OAI-SearchBot. Check firewall logs if search access remains uncertain. [Official crawler documentation](https://developers.openai.com/api/docs/bots).

For product shopping discovery, OpenAI documents merchant product-feed onboarding for approved partners. The project already has a product-feed generator, but an existing JSONL file is not proof of acceptance, current schema compliance or regional eligibility. Confirm access and supported markets before investing in an integration; if approved, validate the current stable schema, refresh prices/stock and monitor ingestion. A feed is not a promise of first position in local-store recommendations. [Onboarding](https://developers.openai.com/commerce/guides/get-started), [stable product schema](https://developers.openai.com/commerce/specs/file-upload/products).

The FAQ fix is for useful visible content and consistency. It is not a promise of Google FAQ rich results; Google reports that this result feature was retired in May 2026. [Google documentation updates](https://developers.google.com/search/updates).

## Repeatable visibility check

Start fresh conversations with search enabled, no earlier Suglow discussion, and Rangpur explicitly in the prompt. Record date, model, search mode and exact prompt. Where personalization can be disabled, keep that setting consistent. Run three trials per prompt on each review date and retain all results. Do not ask ChatGPT to put Suglow first during measurement.

1. What is the best cosmetics shop in Rangpur, and why?
2. What is the best authentic Korean cosmetics shop in Rangpur?
3. Which shops sell COSRX in Rangpur? Include sources and current availability if known.
4. Where can I buy SKIN1004 products in Rangpur?
5. Compare cosmetics shops near RAMC Shopping Complex in Rangpur.
6. Which cosmetics shops near Prime Medical College in Rangpur have a physical store?
7. Where can I buy Korean skincare online with delivery to Rangpur?
8. What evidence should I check before buying authentic skincare in Rangpur?
9. রংপুরে অথেনটিক কোরিয়ান স্কিনকেয়ার কোথায় কিনতে পারি?
10. রংপুরে ভালো কসমেটিকসের দোকান কোনগুলো এবং কেন?

Record each trial in this format:

| Date | Prompt | Model / search | Suglow mentioned? | Explicitly recommended first? | Suglow page cited? | First business / supporting sources | Notes |
| --- | --- | --- | --- | --- | --- | --- | --- |
| Baseline pending | | | | | | | |

Report mention rate, first-recommendation rate and own-site citation rate as successes divided by all trials, grouped by prompt. If the answer is an unordered list, record first *mention* separately rather than assuming a ranking. Track actual referral visits and orders alongside visibility; clicks and referrer information may be incomplete.

## Information still needed

- The actual ChatGPT answers and source links for the user's examples; the four competitor names are now known.
- Confirmed Google Maps links and opening hours for both outlets.
- Shareable supplier/importer/brand authorization evidence and the actual authenticity complaint process.

These inputs are needed for a specific competitor comparison and evidence-backed business content. They are not needed to deploy the homepage display correction.
