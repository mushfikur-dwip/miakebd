> **DO NOT DEPLOY THIS ZIP (retired 2026-11-14).** It was replaced by POS-RECEIPT-LINK (built on it), and every later zip contains it. The zip itself is in `old-releases-do-not-deploy`. Deploying it would roll the site back. Deploy only the newest zip in the project folder (on 14 Nov: `suglow-POS-RECEIPT-LINK-2026-11-14.zip`). The description below is kept as history.

# Deploy: a Telegram message when an employee signs in (2026-11-13)

Zip: `suglow-ATTENDANCE-TELEGRAM-2026-11-13.zip`

Built on `suglow-WARM-START-2026-11-13.zip`, which the site was serving when
this was written (bundle `app-CBrNMjZn.js`). Every other file is the same as
in that zip. Deploy only this zip, and never an older zip after it.

## What it adds

Each time an employee signs in with their PIN, the shop's Telegram chat - the
same bot and chat as the POS alerts (Admin -> Settings -> Telegram) - gets:

    Rima signed in
    Time: 9:05 AM, Fri 13 Nov 2026
    Branch: Rangpur Main
    Login used: Owner
    Device: Shop till

- **Branch** only when the employee is assigned to one; **Device** only on a
  device approved in the attendance Settings tab.
- **Login used** is the website account that was logged in where the PIN was
  typed. If one employee signs a colleague in from her own phone, her name
  shows here.
- Nothing is sent for a wrong PIN, a second tap, a day you marked yourself, or
  a sign-in refused because it is too late. The PIN is never in the message.
- Turn it off or on in **Attendance -> Admin -> Settings -> "Telegram message
  when an employee signs in"** (on to begin with). The shop-wide Telegram
  switch (Settings -> Telegram) stops it as well.
- The message is sent just after the till has its answer, so a slow or broken
  Telegram never delays or blocks a sign-in.

No migration, no new table, no new package, no new route, no `.env` change.

## Deploy

Retired: no commands here. Deploy only the newest zip in the project folder.

`migrate` prints "Nothing to migrate" (this release has no migration; the line
only catches an earlier one that was skipped). The last line refills the shop's
ready answers that `optimize:clear` emptied, as WARM-START's note does.

Never `config:cache`, `optimize` or `storage:link` on this server.

## Checks after the deploy

1. The site serves this release's script (it should print
   `build/assets/app-lLRWC5Nl.js`):

       curl -s -A "Mozilla/5.0" https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1

2. Attendance -> Admin -> Settings: under "Sign-in only on approved devices"
   there is a ticked box "Telegram message when an employee signs in". If it is
   missing, reload the page once.
3. The next sign-in posts the message in the shop's Telegram chat. If none
   arrives: check that Settings -> Telegram is switched on (the POS alerts go
   to the same chat).

## What was tested

- Script tests: 568 of 568 passed.
- Server tests (PHPUnit, in the clean copy this zip was made from): 1724 tests, 13102 assertions: 1723 passed in the full run; one timing-sensitive SEO sitemap test (not attendance) missed by one second between two clock readings and passed when run again on its own.
  Four of them are new: the message's exact wording; that nothing is sent for
  a wrong PIN, a second tap, an admin mark or a late tap; the on/off switch;
  and that a Telegram that is off, unreachable or refusing never stops a
  sign-in.
- Not sent to the real Telegram: the tests use a stand-in, so the first real
  message arrives at the next sign-in after the deploy.
- Not checked in a browser: the new tick box is a copy of the one above it.
