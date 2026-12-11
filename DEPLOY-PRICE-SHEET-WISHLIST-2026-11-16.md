> **DO NOT DEPLOY `suglow-PRICE-SHEET-WISHLIST-2026-11-16.zip` (retired 2026-11-17).** It is what the site was serving on 17 Nov (bundle `app-DLsRagER.js`; `/api/admin/price-sheet` answered 401), and its code is inside `suglow-ORDER-ACTIONS-2026-11-17.zip`, which was built on it: deploy that zip with `DEPLOY-ORDER-ACTIONS-2026-11-17.md`. The old zip is in `old-releases-do-not-deploy`; deploying it after the new one would roll the site back (the Online Orders list would lose its Accept / Reject / Cancel buttons and Parcel column). The new zip's `php artisan migrate --force` also runs this release's five migrations if they were not run then. The description below is kept as history, and "To go back" still applies.

# Deploy: Price Sheet, one-click price change, Wishlist Box (2026-11-16)

One zip: `suglow-PRICE-SHEET-WISHLIST-2026-11-16.zip`.

It is built on `suglow-PRODUCT-REWRITE-2026-11-16.zip`, which is what the site
is serving today (bundle `app-C1AKtLXY.js`; both of its content files were
already applied on 16 Nov: the two old addresses answer 301). Deploy only this
zip, and never an older zip after it.

**This release has migrations. Export the database in phpMyAdmin before you
deploy.** They add one column and three small tables, add two sidebar entries,
and repair one price column (see "The price sort" below). Nothing is deleted.

## What it adds

### 1. Price Sheet (sidebar: Product & Stock -> Price Sheet)

Every product in one list with one **special price** box beside its name.

- Type a price in the box and press Enter (or just leave the box). It is saved
  at once and the box says "Saved". There is no Save button and no file to
  import. Enter moves to the next product; the arrow keys move up and down.
- Empty the box to end the special price.
- You can also copy a column of prices from Excel and paste it into a box: it
  fills that product and the ones below it. A blank cell skips its product.
- The "Saving" column shows the percent off as you type. More than half off is
  marked "Check the price" (usually a slipped digit); it is still saved.
- A special price must be above 0 and lower than the regular price, otherwise
  the box turns red and says why. Nothing is saved for that product; the other
  products you typed are.
- A product that already has a percent offer from its own page shows that
  price in its box, with a note under it ("20% offer until 28-11-2026").
  Typing a price there replaces the percent offer with your price: no end
  date, and the product leaves the flash sale (a flash sale is set on the
  product's own Offer tab). Emptying such a box asks first: "This is a 20%
  offer set on the product page. End it?" with **End the offer** and
  **Keep it**. Nothing is changed until you answer.
- Search by name or barcode, pick a category (with its sub-categories) or a
  brand, or tick "Only products with a special price".

**The switch at the top: "Special price for".**

- **Whole shop** (the default). The price shows on every page of the website
  and at the POS till, with the regular price crossed out, until you empty the
  box. It has no end date.
- **Campaign: <name>**. The boxes hold that campaign's prices, exactly the
  "Special Price" of the Campaigns screen: only customers on that campaign's
  page pay it, between the campaign's dates. This replaces adding products to
  a campaign one at a time. The Campaign's own Products tab has a new
  "Open price sheet" button that opens the sheet on that campaign.

A product that is sold in variations takes no typed price for the whole shop
(one price cannot be right for every size); its box is grey. Today no product
has variations.

### 2. Increase / decrease all prices (two buttons at the top of the sheet)

- Choose Increase or Decrease, type how much, and choose Percent or Taka.
- Choose which products: all, one category (with its sub-categories), or one
  brand.
- New prices are rounded to 1 taka (or 5 or 10, your choice). A price never
  moves the wrong way and never becomes 0: a 15 taka item cannot be "decreased
  by 50 taka", it is skipped and counted.
- **Before anything changes** the box shows how many prices will change, five
  examples (old price -> new price), and warnings: how many would sell below
  their buying price, and what happens to special prices. The button is named
  after the count ("Increase 1565 prices") and only works once that preview is
  on screen.
- Special prices you typed stay exactly as typed, unless you tick "Change
  special prices by the same amount too". A special price that would no longer
  be lower than the new regular price is ended (the preview says how many).
- Never changed: buying prices, and campaign prices.
- The same price is used by the website and the POS till, so both change.
- **If the box shows an error after you pressed the button** (a slow line, a
  time-out), the change may still have been made. The button switches itself
  off and the box says so. Look at "Price changes" under the sheet: if the
  change is listed there, it was made, and you must not press again. If it is
  not listed, press "Show what will change" and then the button once more.

**Undo.** Under the sheet is "Price changes": every change with the date, who
made it and how many prices it changed. The newest one has an **Undo** button,
which puts every price back exactly as it was (decreasing by 10% does *not*
undo an increase of 10%; Undo does). A product whose price somebody edited by
hand after the change is left alone and counted. An older change can be undone
after the newer one.

### 3. Wishlist Box (sidebar: Users -> Wishlist Box)

- One list of what customers want: the hearts they pressed on the website
  ("Website") and the wishes your staff note down ("Staff"), newest first, with
  the customer's name and phone number (tap it on a phone to call).
- **Add a wish**: type the customer's name or number. Customers on your list
  are offered as you type; pick one, or simply type a name for someone who has
  no account. The same for the product: pick one from your list, or type the
  name of something the shop does not stock yet. A short note is optional.
- Search by customer, phone or product; show only website hearts or only
  staff notes. A staff note can be deleted; a customer's own heart cannot.
- A wish added by staff is the shop's note. It is not put into the customer's
  own wishlist on the website.

### 4. The price sort on the website (a repair)

"Price low to high", "Price high to low" and the price slider on category
pages were not following the real prices: on 16 Nov the low-to-high list
opened 160, 750, 750, 1400... They read a second price column that was only
filled when a product was first added, not when its price was edited or when
products were imported from Excel. The one-click price change writes every
price, so this had to be put right: the migration fills that column for every
product, and from now on it follows every price edit.

### 5. The product page's Offer tab

A product whose special price was typed in the Price Sheet now says so on its
Offer tab ("... special price of 1490 typed in the Price Sheet. Saving an
offer here replaces it with a percent offer ..."). The Offer tab still works
as before for percent offers with dates and for the flash sale.

## Who can open the new pages

- **Price Sheet: the Admin role only.** Whoever opens it can change what every
  customer pays, so no other role gets it automatically. To give it to a role:
  Settings -> Role & Permissions -> that role -> tick "Price Sheet".
  A campaign's prices also need that role's Campaigns "edit" tick.
- **Wishlist Box: every staff role** (Admin, Manager, POS Operator, Stuff), so
  a wish can be noted at the counter. Untick "Wishlist Box" for a role that
  should not see it.

## Deploy

Retired: no commands here. Deploy only the newest zip in the project folder
(on 17 Nov: `suglow-ORDER-ACTIONS-2026-11-17.zip` with `DEPLOY-ORDER-ACTIONS-2026-11-17.md`).
Its migrations were: `add_special_price_to_products_table`, `create_price_changes_tables`,
`create_manual_wishes_table`, `add_price_sheet_and_wishlist_box_menus`,
`sync_variation_price_with_selling_price`.

## Checks after the deploy

The new bundle is being served. This must print
`build/assets/app-DLsRagER.js` (before the deploy: `app-C1AKtLXY.js`):

    curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1

The new routes are there (each must print 401; 404 means `route:cache` did not
run):

    curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" https://suglow.com/api/admin/price-sheet
    curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" https://suglow.com/api/admin/wishlist-box

The price sort is repaired (the prices must now go up, smallest first):

    curl -s -X POST https://suglow.com/api/frontend/product/category-wise-products -H "Accept: application/json" -H "Content-Type: application/json" -d '{"sort_by":"price_low_to_high","per_page":12}' | grep -o '"flat_price":"[0-9.]*"' | head -12

In the admin: reload the page once. "Price Sheet" is in the sidebar under
Product & Stock and "Wishlist Box" under Users. If the Price Sheet is missing,
the account you are signed in with is not in the Admin role.

A first try that changes nothing for customers for long: in the Price Sheet
type a special price on one product, open that product on the website (the
regular price is crossed out), then empty the box again.

## Good to know

- **A POS till that is already open keeps the prices it loaded.** After a
  one-click change, or after typing special prices, reload the POS page on
  each till (F5) before the next sale, so the cashier sells at the new price.
  The website needs nothing: it shows the new prices on the next page load.
- After a one-click change each product page's price for Google follows at
  once. The Google/Meta product feed is rebuilt every hour by itself. The
  generated SEO descriptions that mention a price are rewritten every night
  at 02:20; to refresh them right after a big change:

      php artisan seo:generate

- A percent offer set on the product page (20% off) keeps its percent when
  prices change, so its price can end in paisa (319 at 10% off is 287.10).
  Special prices typed in the sheet never do.
- Until you make your first change, "Price changes" under the sheet is empty.

## To go back

A price change: use Undo in the Price Sheet.

The release itself: deploy `suglow-PRODUCT-REWRITE-2026-11-16.zip` again (it is
kept in `old-releases-do-not-deploy`). The new column and tables can stay; the
older code does not read them, and the repaired sort column is correct for it
too. Special prices typed in the sheet keep working after going back (they are
ordinary offers), but they would then follow the percent, not the typed amount,
if a regular price is edited.
