# Product Photos for Products With No Picture: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Give every storefront product that has no picture (1,061 of 1,562 on 2026-11-13) a real photo of that exact product, cleaned up and watermarked with the Suglow logo. Skip a product when no correct photo can be found.

**Architecture:** The photo work runs on this PC in `C:\Users\User\suglow-product-photos` (outside the project, so nothing gets committed by accident, and outside %TEMP%, which gets swept). For each product: search the web by name, pick a candidate, look at it to confirm that it is the same product, polish it with sharp, add the watermark, and save it as `output/<product id>.jpg`. Every decision is logged in `manifest.csv`. A new server command, `products:attach-photos`, then attaches each file to its product on the live site. It works the same way as `brands:attach-art`: it only fills products that still have no picture and is safe to run twice.

**Tech Stack:** Node + sharp 0.33 (tool folder), WebSearch/WebFetch/curl for finding images, Laravel 10 + Spatie Media Library (attach command), PHPUnit.

**Spec:** the owner's request of 2026-11-13: "get the product name search in web choose the correct image polish it and choose that for our site image of the product, if you can not find right image then skip that product, always keep the image 100% actual image, can use higgsfield but first use your own skills, always make watermark of suglow on every photo of product".

## Global Constraints

- **Real photo of the exact product.** Brand, product line, shade/number and pack size must match the product name wherever the pack shows them. No AI-generated or AI-redrawn product images. If unsure, skip and write the reason in the manifest.
- **Sources, in order:** the brand's official website or official store, then large retailers' plain product shots (white or plain background). Never use an image that carries another shop's watermark or logo, and never remove one. Never use another Bangladeshi shop's own photographs (Shajgoj, Ogerio and the like).
- **Polish with sharp first:** fix orientation, trim plain borders, centre on a pure white 1200x1200 square with 6% padding, mild sharpen, JPEG quality 86, at most 250 KB.
- **Higgsfield only when sharp cannot do it:** `remove_background` for a busy background, `upscale_image` for a source under 600 px. Afterwards, check the label text against the original.
- **Watermark on every photo:** the live theme logo (round Suglow badge, `/storage/46/Image_202512251518-Photoroom.png`), trimmed, bottom-right, 17% of the width, 24 px margin, 90% opacity.
- **Never replace a photo** a product already has, including one staff add before the deploy.
- **Never write to the production database from this PC** (the local `.env` points at it). Photos reach the site only through the deployed command.

## Review Focus

1. Staff add a photo to a product between this count and the deploy: the command leaves that product alone (test `test_product_with_a_photo_is_left_alone`).
2. A product is deleted after the count: its file is reported and skipped, with no error (test `test_file_for_a_missing_product_is_skipped`).
3. A stray file in the folder (`notes.txt`, `12a.jpg`, an empty file): skipped (test `test_non_photo_files_are_skipped`).
4. The command runs twice: no second copy of a photo (test `test_second_run_adds_nothing`).
5. A POS-only or inactive product id shows up in the folder: it still gets the photo, because the rule is "no picture", not "listed" (covered by test 1's fixture setup).

---

### Task 1: Photo tools (polish, watermark, contact sheet)

**Files (outside the repo):** `C:\Users\User\suglow-product-photos\tool\polish.mjs`, `sheet.mjs`, `list.mjs`

- [ ] `list.mjs`: fetch `https://suglow.com/api/frontend/product` and write `todo.json` with id, name, sku and slug for every product whose cover is `images/default/product/cover.png`.
- [ ] `polish.mjs <src> <id>`: apply the polish and watermark from Global Constraints and write `output/<id>.jpg`. It refuses a source under 300 px on its short side.
- [ ] `sheet.mjs <ids...>`: write a contact sheet (source on the left, result on the right, name underneath) for review.
- [ ] Check: polish one known product and look at the result.

### Task 2: Pilot (about 12 products across categories)

- [ ] For each product: search, download candidates to `raw/<id>/`, look at them, choose one or skip, polish, and log `id, name, status (done|skipped), source page, image url, note` in `manifest.csv`.
- [ ] Contact sheet to the owner. **The owner approves the look and the watermark before Task 3.**

### Task 3: All remaining products, in batches

- [ ] Batches of about 40 products, in id order, worked by subagents that follow the Task 2 rules. Each subagent writes only its own manifest file and output files. Call `get_usage` before each batch and stop near 85% of the plan window. Progress lives in the manifest, so "continue" resumes.
- [ ] Spot-check every batch on a contact sheet before it counts as done.

### Task 4: `products:attach-photos` command

**Files:**
- Create: `app/Console/Commands/AttachProductPhotos.php`
- Test: `tests/Feature/AttachProductPhotosTest.php`

**Interfaces:**
- Signature: `products:attach-photos {--dry-run} {--dir=}`. The default dir is `storage_path('app/product-photos')`. Files are named `<product id>.jpg`.
- Attach with `addMedia($path)->preservingOriginal()->usingFileName($product->slug . '.jpg')->withCustomProperties(['suglow_photo_sha1' => sha1_file($path)])->toMediaCollection('product')`, then `CachePublicResponse::flush()` once at the end.
- Output: one table row per file (`id`, `product`, `result`), and a final line `N product(s) given a photo.`

- [ ] Write the tests named in Review Focus, plus `test_photo_is_attached_to_a_product_without_one` and `test_dry_run_changes_nothing`. Run them and see them fail.
- [ ] Implement the command. Run the tests and the full PHPUnit suite until they pass.

### Task 5: Ship

- [ ] Photos zip `suglow-PRODUCT-PHOTOS-<date>.zip` (forward-slash names, `product-photos/<id>.jpg`), checked by listing it.
- [ ] Code zip through `make-zip.ps1`, built on the current chain head, plus `DEPLOY-PRODUCT-PHOTOS-<date>.md`.
- [ ] Hand-off in the chat: upload both zips, unzip the photos into `storage/app/`, run `php artisan products:attach-photos --dry-run`, then run it without `--dry-run`, then `seo:llms`, the product feed and `indexnow:submit --all`. Post-deploy check: the number of products whose cover is still the default.
