# DO NOT DEPLOY: already live (its 47 photos were on the site when checked 2026-12-04). Zip moved to old-releases-do-not-deploy.
# DEPLOY: product-photos-2026-12-02.zip (photos only, no code)

47 web photos with the Suglow watermark for products added since 20 Nov (ids 3791-3854).
sha256 4cc119c7581e4da6a2fdc1961e753768d8ae7b101c1583c6fe824252f66364b0, 3.35 MB,
entries product-photos-2026-12-02/<id>.jpg. No code zip needed: products:attach-photos is live.

Upload the zip to public_html with File Manager, then over SSH:

    cd ~/domains/suglow.com/public_html
    ls -lh product-photos-2026-12-02.zip
    unzip -o product-photos-2026-12-02.zip -d storage/app
    rm product-photos-2026-12-02.zip
    php artisan products:attach-photos --dir=storage/app/product-photos-2026-12-02 --dry-run
    php artisan products:attach-photos --dir=storage/app/product-photos-2026-12-02
    php artisan feeds:products

One line:

    cd ~/domains/suglow.com/public_html && unzip -o product-photos-2026-12-02.zip -d storage/app && rm product-photos-2026-12-02.zip && php artisan products:attach-photos --dir=storage/app/product-photos-2026-12-02 && php artisan feeds:products

Check: products without a photo should drop from 198 to about 151:

    curl -s https://suglow.com/api/frontend/product | grep -o 'default.\{1,2\}product.\{1,2\}cover.png' | wc -l

Skipped (not 100% sure): 3800 3803 3810 3820 3821 3827 3833 3836 3837 3843 3846 3847 3849 3855.
