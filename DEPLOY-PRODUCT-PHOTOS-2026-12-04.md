# DEPLOY: product-photos-2026-12-04.zip (photos only, no code)

68 web photos with the Suglow watermark for products that show the grey "no image" placeholder:
54 of the 64 products added since 2 Dec (ids 3856-3919) and 14 older products that were skipped before
and were searched again. Rule this time (owner, 4 Dec): only a 100% match - brand, line, size and
shade/scent match our name AND the barcode (SKU) confirms it. No photos from other Bangladeshi shops,
none with shop stickers, none made by AI.

sha256 471969b66a841f331a4bf31a55175a5c8721414cd259fdbacb8f7a17efe4aa20, 4.61 MB, 68 entries
product-photos-2026-12-04/<id>.jpg. No code zip needed: products:attach-photos is live. It never
touches a product that already has a photo, so running it twice is safe.

Upload the zip to public_html with File Manager, then over SSH:

    cd ~/domains/suglow.com/public_html
    ls -lh product-photos-2026-12-04.zip
    unzip -o product-photos-2026-12-04.zip -d storage/app
    rm product-photos-2026-12-04.zip
    php artisan products:attach-photos --dir=storage/app/product-photos-2026-12-04 --dry-run
    php artisan products:attach-photos --dir=storage/app/product-photos-2026-12-04
    php artisan feeds:products

One line:

    cd ~/domains/suglow.com/public_html && ls product-photos-2026-12-04.zip && unzip -o product-photos-2026-12-04.zip -d storage/app && rm product-photos-2026-12-04.zip && php artisan products:attach-photos --dir=storage/app/product-photos-2026-12-04 && php artisan feeds:products

Check: products without a photo should drop from 215 to about 147:

    curl -s https://suglow.com/api/frontend/product | grep -o 'default.\{1,2\}product.\{1,2\}cover.png' | wc -l

The 147 products still without a photo, with the reason and what to do for each, are in
C:\Users\User\Documents\Suglow-products-without-photo-2026-12-04.xlsx (sheet "No photo").
