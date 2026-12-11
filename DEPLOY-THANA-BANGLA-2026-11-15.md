> **DO NOT DEPLOY `suglow-THANA-BANGLA-2026-11-15.zip` (retired 2026-11-16).** It was not live yet on 16 Nov, and its code is inside `suglow-PRODUCT-REWRITE-2026-11-16.zip`, which was built on it: deploy that zip with `DEPLOY-PRODUCT-REWRITE-2026-11-16.md`. The old zip is in `old-releases-do-not-deploy`; deploying it after the new one would roll the site back. What this release fixes and its checks, below, come with the new zip. The description is kept as history.

# Deploy: Thana box fixed, with Bangla names (2026-11-15)

One zip: `suglow-THANA-BANGLA-2026-11-15.zip`, the whole website code. It is
built on `suglow-STEADFAST-2026-11-15.zip` (live since 15 Nov) and contains it,
so deploy only this zip, and never an older zip after it.

## What it fixes

- **The Thana box looked broken on the checkout form** when it was marked
  missing: it dropped about a line below District, its arrow stayed at the top,
  and a second red frame appeared around it. The same fault pushed the `+880`
  of the Phone box sideways when the phone was marked missing. Cause: a rule
  for every red-marked field in the site's stylesheet adds an invisible empty
  box in front of the field; inside this dropdown it took a whole line. The
  checkout form now switches that box off, and shows one clear red frame, also
  while the box is selected.
- **Bangla names.** Every thana now shows its English and its Bangla name, like
  the District box: `Mymensingh Sadar (ময়মনসিংহ সদর)`. It is the same on the
  checkout, on My Addresses, on the admin Add Order form and in the "Only these
  thanas" box of a delivery area. The English name is what is saved, so orders,
  delivery charges and the Steadfast address are unchanged. The Bangla page
  labels (থানা, "আপনার থানা বেছে নিন") were already there.
- **A cleaner thana list.** The upazila file the list was made from had broken
  and misspelt names: `{{198}}''{{199}}` for Cox's Bazar Sadar, `Netrakona-S
  Upazilla`, `Narundi Police I.C`, `angni`, `Joypurhat S`, `Komol Nagar`,
  `Daganbhyan`, and others. 43 names are now spelt properly, 6 missing
  upazilas are added (Lalmai, Guimara, Tarakanda, Gurudaspur, Naldanga,
  Singra), and Sylhet's "Nobigonj" (a Habiganj upazila) is now Osmani Nagar.
  603 thanas in all, each with a Bangla name.

## One thing to know

An address saved today with one of the 43 old, misspelt names (for example
"Comilla Sadar", now "Cumilla Sadar") no longer matches the list. Nothing
breaks: the customer is asked to pick the thana again, an old order keeps the
text it was placed with, and delivery is charged by the district until then.
Rangpur, Dhaka and the other districts with delivery charges are not affected;
none of their thana names changed.

## Deploy

Retired: no commands here. Deploy only the newest zip in the project folder
(on 16 Nov: `suglow-PRODUCT-REWRITE-2026-11-16.zip` with `DEPLOY-PRODUCT-REWRITE-2026-11-16.md`).
There is no migration and no new command in this release.

## Checks after the deploy

    curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1

`build/assets/app-C1AKtLXY.js` = the new code is live (before: `app-BRUvOA9_.js`).

    curl -s https://suglow.com/data/bd-thanas.json | head -c 80

Starts with `{"Bagerhat":[["Bagerhat Sadar","` (each thana is now a pair:
English, then Bangla). Before the deploy it started `{"Bagerhat":["Bagerhat Sadar"`.

In the browser, hard-refresh the checkout (Ctrl+F5), choose District
Mymensingh, press Continue with the Thana empty: the Thana box stays level with
District, with one red frame and "Please select your thana". Opening it lists
`Bhaluka (ভালুকা)`, `Dhobaura (ধোবাউড়া)` …

## What was tested

- PHPUnit, the whole suite, in a clean copy built from the live zip.
- `npm test`, the whole suite. `tests/js/thanaDelivery.test.js` now also
  checks: every English name reads as a name (none of the broken ones come
  back), every Bangla name is Bangla, the dropdown shows both and saves the
  English one, and the missing-box fix is in place.
- The checkout form opened in a browser (a stand-in API, nothing live): level
  with District when marked missing, one red frame while selected, `+880`
  stays put, English and Bangla names, Bangla page labels. My Addresses:
  names in both languages, and changing the district clears the thana.
