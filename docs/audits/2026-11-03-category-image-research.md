# Category image research (2026-11-03)

Goal: replace Suglow's 13 category images with a consistent set generated in Higgsfield,
based on how competitor beauty shops make theirs.

## How the research was done

Six researchers surveyed 18 shops. They downloaded about 160 real category tiles and inspected
each one: pixel size, format, weight, style, text, products shown, and how the set holds together.
A synthesis pass, an adversarial critique and a revision followed. The samples stay in
`%TEMP%\suglow-cat-research\` and are not committed.

| Group | Sites |
|---|---|
| Bangladesh leaders | shop.shajgoj.com, beautybooth.com.bd |
| Bangladesh K-beauty | kireibd.com, banglashoppers.com, ogerio.com |
| Other BD sellers | daraz.com.bd, kcbazar.com, authenticmakeupstorebd.com |
| K-beauty specialists | global.oliveyoung.com, yesstyle.com, stylevana.com, sokoglam.com |
| South Asia majors | nykaa.com (app only), tirabeauty.com, purplle.com |
| Western premium | sephora.com, ulta.com, cultbeauty.co.uk, lookfantastic.com |

## What competitors do

- **Text-free art with an HTML label is the norm among the leaders.** Ulta, YesStyle, Soko Glam,
  Tira, Beauty Booth, Kirei and KC Bazar keep text out of the image. Shajgoj, Authentic Makeup
  Store and Ogerio bake the name in. At tile size that text is tiny, can't be translated, gets
  cut by crops, and one shop shipped the misspelling "FRAGNANCE".
- **One dominant subject on a calm background** is the only pattern that still reads at 40-90px
  (Ulta, Soko Glam, the Daraz beauty icons). Collages and flat-lays (KC Bazar, Cult Beauty)
  turn into confetti at phone size.
- **One shared background colour, light and scale makes a set** (Soko Glam lavender, Ulta,
  KC Bazar, Kirei's "Shop by Concern"). Sets without one (Kirei's featured row, Ogerio,
  Stylevana) look like a collage of ads.
- **A category-only prop beats a bottle.** A pump is a pump, but a rubber duck says baby, a
  straw hat says sunscreen, and a sheet mask with eye holes says mask (Kirei, Beauty Booth).
- **People-led tiles fail small.** Every tile reads as "smiling woman" (Authentic Makeup Store,
  Beauty Booth). Shajgoj's local South Asian models with big props are the best of that type.
- **BD shops already ship AI art.** Beauty Booth has a "chatgpt-image" file, and Kirei and
  Authentic Makeup Store use it too. The AI's invented pack labels ("WHITENING CREAM",
  pseudo-Japanese names) are the main failure. On a shop selling authentic imports they look
  counterfeit.
- **File weight.** Ulta serves 2-3 KB AVIF made from big masters. Kirei and Beauty Booth serve
  1.5-2 MB PNGs into 120px tiles.
- **Category og:image is neglected almost everywhere.** Suglow already sends one per category.

**Bangladesh vs international.** BD shops treat tiles as small campaign posters: loud
gradients, baked text, models, promos in category slots. The international leaders treat them
as calm wayfinding pictures. No BD competitor has a calm, brand-coloured, text-free,
single-object set. Shajgoj has also retired the blue-sky-and-yellow look that Suglow uses now.

## Problems with the current Suglow images

1. English names are baked in, while the HTML already prints the name. The square crop cuts
   them ("IN CARE", "MAKEUP"), and they don't follow the Bangla/English switch.
2. The files are landscape (327x183), but every place they appear is square (homepage) or
   portrait (220x300 mega menu).
3. Mask and Lip Care have no image at all.
4. The blue and yellow clash with the logo palette (blush #F7E6DE / #EAC4BD, rose #C15246,
   gold #C69E5F).
5. **Code:** `ProductCategory::registerMediaConversions()` chains `->width(252)->height(183)`,
   and the height wins. Every homepage tile is therefore 183px tall, which is blurry on phones
   (the ~94px visible image needs about 280px at 3x). The cover conversion upscales to 1440px.
   This has to be fixed and deployed before the new art is uploaded.

## Directions considered

| | Direction | Verdict |
|---|---|---|
| A | Photo-real, unbranded hero object per category, composited on exact blush #F7E6DE | Research pick: strongest competitor evidence (Ulta, Soko Glam) |
| B | Soft 3D clay object per category on the same blush (matches the site's empty-cart / 404 art) | Equal alternative; no competitor uses it |
| C | Hands + texture editorial (one South Asian skin tone, no faces) | Campaign banners only: too risky for 13 consistent tiles |

The rules shared by A and B:
- one object (plus at most one small cue) per category, with no text, logos or people;
- a mid-to-dark rose, gold or charcoal mass so the tile reads at 94px;
- the subject inside the central 64% of the width, so the top-anchored 220x300 mega-menu crop keeps it;
- an opaque 1200x1200 JPEG master.

## What the categories actually sell (live site, 2026-11-03)

This decides which object each tile shows:
- **Accessories:** makeup brushes, eyebrow razors, nail glue, shower gloves. Toothpaste,
  mouthwash and a chocolate jar are also filed here; that's a data clean-up for the admin.
- **Personal Care:** mostly deodorant roll-ons (Rexona, Nivea, FA, Lady Speed Stick), cleansing
  bars, intimate wash.
- **Fragrance:** body sprays (Dove, Fogg, Wild Stone, Axe) and perfumes.
- **Men Care:** men's roll-ons, face washes, shaving gel.
- **Baby Care:** lotions, powders, oils, washes.
- **Lip Care:** lip crayons, tints, balms, glosses.
- **Mask:** sheet masks, mud masks, gel masks.
- **Moisturizer:** face creams, gel moisturizers, body lotions.
- **Hair Care:** shampoos (mostly Sunsilk), combs, hair gel, serum.

## Pilot (Higgsfield, gpt_image_2_5, 2k, transparent, 2.75 credits each)

Personal Care, Baby Care and Lip Care were generated in both A and B, composited onto exact
#F7E6DE, and checked in a copy of the real card (white, 8px padding, 12px rounded image) at
112px and 180px and in the 220x300 menu crop.

- No image has invented text.
- Masters are 40-50 KB at 1200x1200.
- B reads better at phone size: chunkier shapes and darker masses.
- A looks more like real product photography.

Higgsfield jobs: A e43fc7e3, e1889401, 8f006eae; B 79919ed7, 382d0f84, 8a97f95d.

## Update 2026-11-05: model photos, as Shajgoj does

The owner first picked the photo-object style (A), and those 13 were built (zip
CATEGORY-ART-2026-11-03, never deployed). On 2026-11-05 they asked instead for "direct picture
with model like shajgoj". That set replaces A under the same file names.

- **Kept from Shajgoj:** one South Asian model per tile, waist-up and centred, doing the
  category action with the product held large by her face. Examples: a dropper on the cheek,
  a sheet mask and headband, a brush with a compact, a perfume spray, a mother holding her
  baby. Men Care uses a young man.
- **Changed for Suglow:**
  - a blush studio backdrop in the logo palette instead of the magenta-yellow gradient;
  - no baked-in name, because the tile prints it;
  - modest styling: long sleeves and high necklines, Personal Care fully dressed.
- **Model:** GPT Image 2.5 (high, 2k, opaque). Higgsfield Soul 2.0 was tried and rejected:
  two of its three pilots printed invented label text on the products.
- **Safety filter:** Personal Care was refused three times, for a bathrobe/after-bath scene and
  for any roll-on or deodorant wording. The final picture shows a body-wash bottle and a foamy
  soap bar.
- **Checks:** every tile was checked at full size for invented text, logos and hands, and at
  112px, 180px and the 220x300 menu crop.
- **Files:** masters are 1200x1200 JPEG, 109-181 KB.
- **Known trait:** GPT Image tends to draw lighter skin than asked, so the prompts spell out warm
  light-brown or medium-brown South Asian skin.

## Next steps

1. The owner picks A or B; one style for all 13 categories.
2. Generate the other 10 in the chosen style, then composite, run the 94px check and the
   2x-zoom no-glyph check.
3. Fix the thumb and cover conversions (square crop), test, deploy.
4. Upload the 13 masters through the admin category editor. Each upload gets a new media id,
   so the CDN cache refreshes on its own.
