# DO NOT DEPLOY: already live (Baby care shows 82 products) and superseded by suglow-AD-EVENTS-ALERT-2026-11-19.zip, which carries all of it. Deploy that zip instead (see DEPLOY-AD-EVENTS-ALERT-2026-11-19.md).

# Deploy: baby products into Baby care (2026-11-19)

One zip: `suglow-BABY-CARE-2026-11-19.zip`, the whole website code.

It is built on `suglow-POS-DISCOUNT-SIGN-2026-11-19.zip` (not deployed yet) and
contains it, so deploying this zip also ships the POS discount minus sign.
The site serves `suglow-BLOG-SET-2026-11-19.zip` today (bundle `app-DOSQVO_c.js`).
Deploy only this zip, and never an older zip after it.
Bundle after deploy: `app-MS604Ze_.js` (no front-end change of its own).
**No migration.**

## What was wrong

Owner, 19 Nov: "keep all baby product in baby care category". A scan of the
live shop that day (1,565 products) found 71 products in Baby care and 11 more
baby/kids products filed somewhere else, so a parent browsing Baby care never
saw them:

| Id | Product | Was in |
|---|---|---|
| 3693 | Aveeno Baby Soothing Relief Facial Cream 48g | Skin Care |
| 3726 | Aveeno Baby Dermexa Cream 100g | Skin Care |
| 3727 | Aveeno Baby Daily Moisture Lotion | Skin Care |
| 3728 | Aveeno Baby Soothing Relief Moisturizing Cream 100g | Skin Care |
| 3729 | Aveeno Baby Daily Moisture Wash and Shampoo | Skin Care |
| 3616 | Johnson's Milk + Rice Baby Bath 200ml | Skin Care |
| 3618 | Johnson's Baby Oil Lite 125ml | Skin Care |
| 3725 | Sebamed Childrens Shampoo 250ml | Skin Care |
| 3423 | Hi Papa Kids Crystal Sunscreen Spray | Skin Care |
| 3463 | Hi Papa Kids Moisturizing Mask | Mask |
| 2762 | Pureen Skin Protectant Powder Soothing Comfort 50g (a baby powder) | Skin Care |

Left where they are on purpose (the word "baby" is in the name, but they are
not baby products): Baby Kakra (claw clip), Baby Key Holder, Baby Butterfly
Hair Clips Set, An Guo Er Baby Skin Blender (make-up sponge).

## What changes

New command `php artisan products:baby-care` (`--dry-run` shows the list and
writes nothing). It moves the 11 products above into Baby care, then clears
the product pages, category pages and shop listings so the change shows at
once. A product moves only if its name still has the word it was checked by
(Aveeno, Johnson, Sebamed, Papa, Pureen). Running it twice is safe.

It also prints any OTHER product outside Baby care whose name looks like a
baby product (hidden or POS-only products the public scan could not see, or
products added later). Those are only listed, never moved: open them in the
admin and change the category by hand if they belong in Baby care.

## Deploy

Retired: do not deploy this zip. It is live since 19 Nov (the server's
RELEASE-MANIFEST.json said BABY-CARE-2026-11-19, and Baby care shows 82
products, so `products:baby-care` ran). Its code is inside
`suglow-AD-EVENTS-ALERT-2026-11-19.zip`: deploy that one with
`DEPLOY-AD-EVENTS-ALERT-2026-11-19.md`. The old zip is in
`old-releases-do-not-deploy`.

## Checks after deploy

    curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1

`build/assets/app-MS604Ze_.js` = this zip is live. `app-DOSQVO_c.js` = still the old code.

    curl -s -X POST https://suglow.com/api/frontend/product/category-wise-products -H "Content-Type: application/json" -d '{"category":"baby-care","paginate":1,"per_page":1}' | grep -o '"total":[0-9]*'

`"total":82` = moved (71 + 11). `"total":71` = `products:baby-care` has not run.
(A product added to or taken out of Baby care in the admin since 19 Nov changes
the number by that much.)

    curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" https://suglow.com/api/admin/setting/outlet

`401` = admin routes are cached correctly. `404` = run `php artisan route:cache` again.

Then open https://suglow.com/product-category/baby-care : the Aveeno Baby,
Johnson's Baby Oil Lite, Sebamed and Hi Papa Kids products are there.
