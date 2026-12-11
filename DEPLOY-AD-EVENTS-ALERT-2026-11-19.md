> **DO NOT DEPLOY THIS ZIP: it is inside suglow-SITEMAP-2026-11-19.zip (built on it 2026-11-19). Deploy that one; the checks below still apply after it.**

# Deploy: ad events are kept when Meta refuses them, and Telegram tells you (2026-11-19)

One zip: `suglow-AD-EVENTS-ALERT-2026-11-19.zip`, the whole website code.

It is built on `suglow-BABY-CARE-2026-11-19.zip`, which is what the site serves
today (its RELEASE-MANIFEST.json says BABY-CARE-2026-11-19; bundle
`app-MS604Ze_.js`). Deploy only this zip, and never an older zip after it.
PHP only: the bundle stays `app-MS604Ze_.js`. **No migration, no new package.**

Not in this zip: the blog post files the blog session changed after the
BABY-CARE zip was made (database/data/blog, changed 19 Nov 15:59). This zip
carries the BABY-CARE copies of them, the same as the live site.

## What was wrong

From 18 Nov about 12:00 (Bangladesh time) Meta refused every server-side ad
event (the Conversions API): the access token in the server `.env` had lost
its permission to the Suglow dataset. Meta's answer, word for word:

    400 {"error":{"message":"Unsupported post request. Object with ID
    '1570304934158671' does not exist, cannot be loaded due to missing
    permissions, or does not support this operation. ...",
    "type":"GraphMethodException","code":100,"error_subcode":33}}

The browser pixel kept working, so nothing looked wrong. Three things kept it
hidden for a day and a half:

1. The sender treated every refusal as "this one event is malformed" and
   dropped it, one by one, so the queue always looked empty and the refused
   events were gone for good.
2. It wrote the refusal as a warning, and the live server only writes errors
   to laravel.log (`LOG_LEVEL=error`), so the log said nothing.
3. Nothing told the shop.

The token itself is fixed separately (a new token from Events Manager in
`META_CAPI_TOKEN`); this release is about the next time.

## What changes

- **Meta: a refusal that is not about the event keeps the events.** A refused
  token or lost access (Meta codes 190, 102, 10, 200-299, 100/33, or HTTP
  401/403) keeps every waiting event; they go out as soon as Meta accepts
  again (Meta takes events up to 7 days old). Meta's rate limits (codes 4, 17,
  32, 613, 80004, HTTP 429) also keep them, quietly. Only an event Meta calls
  malformed is still dropped, so one bad event cannot block the rest - and
  that drop is now written to laravel.log as an error with Meta's reason.
- **Telegram tells you.** When Meta (or TikTok) refuses the website's ad events
  over the token, the shop's Telegram chat (Admin -> Settings -> Telegram, the
  same chat as the order alerts) gets one message with the platform's own
  reason and what to fix, then a reminder once a day while it lasts, and a
  "accepting the website's ad events again" message when it works again.
- **laravel.log says it**: one error line an hour while it lasts
  ("Meta is refusing the website's ad events; they are kept ...").
- TikTok already kept its events on a token problem; it now also sends the
  Telegram message and the error line.

Files: `app/Support/AdEventsAlert.php` (new),
`app/Services/MetaConversionsService.php`, `app/Services/TikTokEventsService.php`,
`tests/Feature/MetaConversionsTest.php`, `tests/Feature/TikTokEventsTest.php`.

## Deploy

Do not deploy this zip on its own any more: `suglow-SITEMAP-2026-11-19.zip`
is built on it and contains every file of it. Deploy that one
(DEPLOY-SITEMAP-2026-11-19.md). This zip is in old-releases-do-not-deploy.

## Checks after deploy

    grep -o '"release": *"[^"]*"' RELEASE-MANIFEST.json

`"release":  "AD-EVENTS-ALERT-2026-11-19"` = this zip is live.

    grep -c "REFUSED_ACCESS" app/Services/MetaConversionsService.php

A number above 0 = the new sender is in place.

    php artisan meta:send-events ; php artisan tiktok:send-events

No error printed = both senders run.

    curl -s -o /dev/null -w "%{http_code}\n" https://suglow.com/

`200` = the site is up.

If the Meta token is still wrong, within a minute or two the Telegram chat
gets "Meta stopped accepting the website's ad events". With the new token in
place, Telegram stays quiet.

## What was not verified

- Meta's exact error codes for an expired token and a missing permission come
  from Meta's Graph API error reference, not from this account; the 100/33
  case is the real answer this server got on 19 Nov.
- Telegram sending was tested against a stand-in (as the order alerts are), not
  the real bot. It only sends when Telegram is switched on in Admin -> Settings
  -> Telegram.

## What was tested

- PHPUnit, the whole suite, and `npm test`, the whole suite, in a clean copy of
  BABY-CARE with only these files added.
- `MetaConversionsTest` (11 new): every access refusal keeps all events and
  makes one request (four cases, including the real 18 Nov answer); kept events
  go out once Meta accepts again; a rate limit keeps them without an alert;
  access lost part-way through keeps the rest while a malformed event is still
  dropped; one Telegram message, not one a minute, with Meta's reason and
  META_CAPI_TOKEN in it, and a reminder after a day; a "working again" message
  once, then silence; the refusal and a dropped event are logged at error level.
- `TikTokEventsTest` (2 new): a wrong token sends one Telegram message and one
  error line; the "working again" message when TikTok accepts.
