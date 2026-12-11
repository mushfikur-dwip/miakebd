# Pictures for the fashion department (2026-11-15)

`fashion-art-2026-11-15.zip` is not website code. It holds four pictures. Use it
**after** `suglow-FASHION-2026-11-15.zip` is deployed and
`php artisan fashion:setup` has run (see `DEPLOY-FASHION-2026-11-15.md`).

## What is in it

Four category pictures, 1200 × 1200 JPEG, in the style of the shop's other
category pictures (a model, the blush studio backdrop, no text or logo):

- `public/images/art/categories/womens-fashion.jpg` — the **Women** button
- `public/images/art/categories/mens-fashion.jpg` — the **Men** button
- `public/images/art/categories/bags.jpg` — the **Bags** button
- `public/images/art/categories/fashion.jpg` — the Fashion category's own
  picture: its tile in the home page's category row and in the menu

The banner, `public/images/art/fashion-banner.jpg` (1689 × 600), is **not** in
the zip: it is uploaded in the admin (below).

The pictures were made with GPT Image on Higgsfield on 2026-11-15. They are
generated, not photographs of real people.

## Put the four pictures on the site (one line)

Upload `fashion-art-2026-11-15.zip` into `~/domains/suglow.com/public_html`, then:

    cd ~/domains/suglow.com/public_html && unzip -o fashion-art-2026-11-15.zip && rm fashion-art-2026-11-15.zip && php artisan categories:attach-art

Or line by line:

    cd ~/domains/suglow.com/public_html
    unzip -o fashion-art-2026-11-15.zip
    rm fashion-art-2026-11-15.zip
    php artisan categories:attach-art

`categories:attach-art` gives a picture only to categories that have none, so
the other categories keep theirs. Run it again any time; it never attaches the
same picture twice. A picture can still be changed in the admin afterwards.

## The banner

Admin → Settings → Product Categories → **Fashion** → edit → "Banner image
(wide)" → choose `public/images/art/fashion-banner.jpg` from the project
folder on this PC → Save.

## Check

    curl -s https://suglow.com/api/frontend/fashion | grep -o '"image":"[^"]*womens-fashion[^"]*"' | head -1

Prints an address ending in `womens-fashion-cover.jpg` once the pictures are
attached; nothing while the button has no picture.
