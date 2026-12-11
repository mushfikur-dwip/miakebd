# Variants on the Add Product form (2026-12-11)

## Why

Owner, 2026-12-11, with a photo of Products -> Add Product: "product ar varient ami add product page
theke add korte parbo amon system chai, jodi varient na thake tahole no varient select korbo ar varient
thakle size color wise varient select korte parbo, chaile 2 tai size and color dite parbo ar jodi chai
only size varient tahole seta oo possible, ami chaile alada varient a alada price set korte parbo ...
make plan, analyze other site varient system and execute it".

Variants already exist in the shop (Settings -> Product Attributes, and a product's own Variations tab),
but only after the product is saved, on another page, one combination per pop-up: a shirt in 4 sizes and
3 colours is 12 pop-ups. The owner wants to choose them while adding the product.

Found on the way: the Variations pop-up fails most of the time for a product on an EAN-13 or UPC-A
barcode, because it hands the 20-digit automatic SKU to the barcode drawer whole and the drawer then
reads digit 13 as a check digit (wrong 9 times in 10). The product form itself avoids this by drawing the
last 12 digits.

## How other shops do it

- **Shopify**: "Add options like size or color" on the product page; each option gets its values; a
  variant table with one row per combination appears (4 sizes x 3 colours = 12 rows), each row with its
  own price and SKU; rows can be bulk edited and a combination that does not exist can be deleted.
- **WooCommerce**: attributes with values, "Generate variations" makes every combination, bulk action
  "Set regular prices".
- **Daraz / Shopee seller centre**: Color Family and Size, then one SKU row per combination with price
  and Seller SKU; Shopee has "Apply To All" for the price.

Common to all: pick the values, the combinations are made for you, every row has its own price, one
button fills the same price everywhere, and a row that does not exist can be taken out.

## Approaches

1. **Build the variants inside Add Product, on the existing variation tables (chosen).** The form sends
   the chosen combinations with the product; the server makes the same rows the Variations pop-up makes.
   The till, website, stock, purchase and barcode screens already read those rows, so nothing else
   changes and old products stay as they are.
2. Save the product first, then open the Variations tab automatically. Rejected: still one pop-up per
   combination, which is the complaint.
3. A new, flat variants table (one row per combination with size/colour columns). Rejected: every screen
   that sells or counts a variant would have to be rewritten and old data migrated, for no gain the owner
   asked for.

The owner asked for plan and execution in one go, so the choices below are my calls unless marked.

## Design

**Form (Add Product only).** Under the Buying / Selling price row, a "Variants" block:

- Two radios: "No variants" (default, today's behaviour) and "This product has variants".
- With variants on, every variant type from Settings -> Product Attributes is one line of chips (Size:
  S M L XL ...). Ticking chips in one type only gives single-type variants (only sizes); ticking chips in
  two types gives every combination (S / Red, S / Blue ...). No separate "which types" step.
- "+ New" at the end of a line adds a value to that type, "+ New variant type" adds a type (e.g. Shade),
  both saved straight into Settings, like the brand quick-add.
- Recommended values (owner, same day: "in recommendation keep 50 ml, 100 ml, 200 ml"): 50 ml, 100 ml
  and 200 ml are always among the Size chips, whether Settings has them or not. They look like any
  other chip; the first tick saves the value into Settings (and makes the Size type when the shop has
  none), then ticks it. A shop with a Volume type gets them there instead. Names match without case or
  spaces ("100ML" counts as "100 ml"), so nothing is offered twice. The list is `SUGGESTED_TYPES` in
  `resources/js/services/productVariants.js`; quick taps are saved one after another.
- Below, one row per combination: name, price, SKU. Price starts as the Selling price and follows it
  until typed; "Same price for all" fills every row; SKU left empty is made automatically (20 digits,
  like the product SKU); the cross takes a combination out, "Put back" restores it.
- A line under the list says how many variants will be made and the lowest price (the price the website
  lists the product from).
- Saving with variants on but nothing ticked is stopped on the page with a plain message.
- Server errors on a row ("variations.2.sku") show under that row and in the form's error summary.
- Editing a product: the block is replaced by one line pointing at the product's Variations tab, where
  variants are changed after saving (unchanged, except the barcode fix).

**Server.** `POST /api/admin/product` accepts an optional `variations` list, on create only:
`[{ options: [option ids], price, sku? }]`.

- Rules: at most 100 rows; every option id exists; one option per type in a row; every row uses the same
  types; no combination twice; price as the Selling price rule (above zero); SKU digits only, up to 20,
  not used by a live product or another variation, not the product's own SKU, not twice in the list.
- The rows are written in the product's own transaction by `ProductVariationService`, through the same
  step the pop-up uses (now shared), in type order by attribute id - the order the pop-up has always
  used, so a variant added later from the Variations tab lands in the same tree.
- `products.variation_price` becomes the lowest variant price, as the pop-up does.
- Barcode pictures for variants: a number that carries a valid check digit (13 digits for EAN-13, 12 for
  UPC-A) is drawn as it is; any other length is drawn from its last 12 / 11 digits, as the product
  barcode is. This is the fix for the pop-up too.
- Quick-add of a variant type / value needs `settings` or `products_create` (was `settings` only), the
  same rule the brand quick-add has. Edit and delete stay `settings` only.

## Not changed

Stock (still added on the Stock page / purchases, never on this form), the till, the website's variant
picker, the Variations tab's own pop-up (apart from the barcode fix), Excel import, product photos. No
migration.

## Not in this round

- Bulk "make all combinations" for a product that already exists (the builder is its own component, so it
  can be put on the Variations tab later).
- A photo per variant, a buying price per variant: the tables have no place for them.

## Build steps

1. Tests first: `tests/Feature/ProductVariantsOnCreateTest.php` (saving, tree shape, prices, SKUs,
   barcodes, every refusal, edit ignores the list, pop-up with a 20-digit SKU), permission test for the
   quick-add.
2. `ProductVariationService`: shared `saveCombination()`, `storeMany()`, safe `barcodeImage()`.
3. `ProductRequest`: the `variations` rules on create; `ProductService::store()` calls `storeMany()`.
4. Quick-add permission on the two attribute controllers.
5. `resources/js/services/productVariants.js` (combinations, row state, payload, error mapping) with
   `tests/js/productVariants.test.js`.
6. `ProductVariantBuilderComponent.vue`, wired into `ProductCreateComponent.vue`; labels in en / bn / ar.
7. Browser check of the form with a mocked API, full test suites, build, release zip and deploy note.
