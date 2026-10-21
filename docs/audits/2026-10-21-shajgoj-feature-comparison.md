# Shajgoj compared with Suglow

Checked on 21 October 2026. Comparison covers the public pages at
`shop.shajgoj.com`, readable public Suglow pages, and the current Suglow source
code. Features in code may still need configuration or deployment. No customer
account, checkout transaction, production database, or competitor admin system
was inspected. Some product pages are search-index snapshots, so individual
promotion amounts and availability must be checked again before use.

Suglow already has most core shopping functions. The clearest differences are
beauty-specific product discovery, structured product guidance, a points-to-voucher
program, and customer product questions. The table distinguishes missing systems
from features that can be improved using existing tools.

| Priority | Shajgoj feature and evidence | Suglow now | What is missing or incomplete |
| --- | --- | --- | --- |
| High | [Shopping by concern](https://shop.shajgoj.com/product-category/shop-by-concern-1-skin) | **Partial.** Categories, brands, prices and variations filter products. Blog concern tags lead to articles. | Dedicated product links/filters for concerns and skin/hair types. Start with curated categories and navigation; add structured product attributes if needed. Evidence: `app/Services/ProductService.php:655`, `app/Models/ProductTag.php:10`, `resources/js/components/frontend/blog/BlogConcernsComponent.vue:9`. |
| High | [Separate Ingredients and How To Use tabs](https://shop.shajgoj.com/product/nature-beauty-milk-face-wash-buy-1-get-1) | **Partial.** Rich descriptions, product videos, reviews, shipping/return text and SEO FAQ blocks exist. | Separate admin fields and consistent product tabs for ingredients, use instructions, suitability and cautions. Descriptions can already hold this text; the missing part is structure and presentation. Evidence: `app/Http/Requests/ProductRequest.php:61`, `app/Http/Resources/SimpleProductDetailsResource.php:38`, `resources/js/components/frontend/product/ProductDetailsComponent.vue:202`. |
| High | [Points earned on completed purchases and redeemed for vouchers](https://shop.shajgoj.com/points) | **A different reward program exists:** money-based wallet cashback, redemption and transaction history. | No points ledger or points-to-discount/free-delivery-voucher redemption flow found. Extend the existing reward system rather than rebuilding wallet payments. Evidence: `app/Models/WalletSetting.php:11`, `app/Observers/OrderObserver.php:170`, `resources/js/components/frontend/checkout/WalletRedeemComponent.vue:122`. |
| High | [Product-linked questions for beauty experts](https://shop.shajgoj.com/product/the-body-shop-detangling-comb) | **Partial support.** Phone and WhatsApp assistance exist; reviews and admin-written FAQs also exist. | No customer product-question records, answer moderation queue or managed expert chat found. The existing WhatsApp handoff already includes product/cart context. The missing part is an on-site question/answer workflow; appointment booking is a separate optional feature. Evidence: `resources/js/components/frontend/components/OrderHelpComponent.vue:19`, `app/Models/ProductReview.php:17`, `resources/js/components/frontend/product/ProductSeoBlocks.vue:46`. |
| Medium | [Combo](https://shop.shajgoj.com/product-category/combo) and [Buy 1 Get 1](https://shop.shajgoj.com/product-category/buy-1-get-1) shopping pages | **Partial.** Coupons, collections, campaigns and per-product special prices exist. A prepacked kit can be sold as one ordinary SKU. | Dedicated merchandising for these offers and, if required, stock-linked bundle/free-item rules. No automatic bundle or qualifying-quantity gift engine found in Suglow. Shajgoj's public pages prove the offers are displayed, not how its checkout engine implements them. Evidence: `app/Models/Promotion.php:24`, `app/Models/CampaignProduct.php:13`, `app/Support/OrderTotals.php:151`. |
| Medium | [Brand-specific spend threshold for free delivery](https://shop.shajgoj.com/product/nature-beauty-lemon-handwash-buy-1-get-1) | **Partial.** Product-level free shipping and product/flat/area shipping calculations exist. | No brand-qualified/cart-spend shipping threshold or qualifying-spend progress display found. The linked Shajgoj offer was visible in an indexed product-page snapshot; its current eligibility was not checkout-tested. Evidence: `app/Enums/ShippingType.php:7`, `app/Support/OrderTotals.php:199`. |
| Medium | [Public outlet directory with photos and maps](https://shop.shajgoj.com/shajgoj-outlet) | **Partial.** Two store addresses appear in the footer; outlets have address/coordinate data. Pickup is already available at checkout. | A dedicated public outlet page with maps, hours and contact information. Reuse existing outlets rather than creating a second store database. Evidence: `resources/js/components/layouts/frontend/FrontendFooterComponent.vue:112`, `app/Models/Outlet.php:12`, `resources/js/components/frontend/checkout/checkout/CheckoutComponent.vue:45`. |
| Lower | [Routine and tutorial content hub](https://shop.shajgoj.com/proper-skin-care-routine) | **Partial.** Suglow has a blog, blog categories/concerns and product videos. | A clearly linked routine/tutorial hub connecting educational content to relevant products. Much can be configured in the existing CMS. The Shajgoj page is an editorial/video hub; it is not evidence of an interactive skin quiz. Evidence: `app/Models/BlogPost.php:54`, `resources/js/router/modules/frontendRoutes.js`. |
| Verify first | [Published Shajgoj Android app](https://play.google.com/store/apps/details?id=com.shajgoj.shop) | Suglow supports Android/iOS app-link settings and notification tokens. | Native Suglow app publication could not be established from this web repository. No installable/offline PWA implementation was found. Do not treat a Firebase notification worker as an offline shopping app. Evidence: `app/Http/Requests/SiteRequest.php:40`, `public/firebase-messaging-sw.js`. |

Features already present in the current Suglow code include brand browsing and
brand-specific products, category browsing, product variants, coupons, flash
sales/campaigns, wishlist, customer reviews with photos, product videos, guest
checkout, order history, return/refund requests, wallet cashback/history, pickup,
outlet/POS/stock management, newsletter subscriptions, and phone/WhatsApp help.
The homepage text controls and `/brands` directory were also implemented in the
recent work; they should be deployed and verified rather than built again.
The public `/brands` URL could not be retrieved through the browsing tool during
this review, which does not by itself establish that the route is absent.

Other additions not found in Suglow are customer back-in-stock subscriptions,
referral/affiliate attribution and commission tracking, product comparison, and
an interactive beauty profile/quiz. These are potential future ideas, not
confirmed Shajgoj advantages from this inspection. Staff low-stock Telegram
alerts already exist and are different from customer restock subscriptions.

Search is also partly implemented: the mobile search drawer has live product
suggestions, while the desktop input submits a search. Recent/trending searches,
typo-tolerant search and a dedicated search engine integration were not found.
These are Suglow improvement opportunities; this review did not establish the
equivalent capabilities of Shajgoj's search engine.

Suggested order: first ship the working deployment and existing brand/homepage
changes, then improve concern navigation and structured product content. Next
extend rewards into points/vouchers, product questions, and promotion rules if
the business needs them. Finish with a public outlet page, routine hub and app
publication verification. This order is a product judgment based on the observed
gaps, not a measured revenue forecast.
