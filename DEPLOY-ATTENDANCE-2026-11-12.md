# DO NOT DEPLOY: superseded (employee attendance, 12 November 2026)

**This zip must never be deployed again.** Attendance was live by 13 November, and every later
zip carries this work: HERO-STILL, CASHIER-DRAWER, ATTENDANCE-TIME, WARM-START and
ATTENDANCE-TELEGRAM (live since 13 November, bundle `app-lLRWC5Nl.js`).

- The zip is kept in `old-releases-do-not-deploy\` with every other old zip; its deploy commands
  are removed from this note. Only the newest zip stays in the project folder.
- Every zip is the whole codebase and the last one unzipped wins: deploying this one now would
  undo everything released after it, including each employee's own last time and the Telegram
  message. Deploy only the newest release a session hands over, using that zip's own DEPLOY note.

The rest of this note only describes the feature.

## What it adds

- An **Attendance** page in the admin panel: in the sidebar under Employees,
  and as a button on the Employees page.
- Each employee taps their name and types their own PIN. They are marked
  Present with the Bangladesh time. Sign-in is open from 6:00 AM to 10:15 AM;
  Monday is the off day. After 10:15 AM anyone who has not signed in is Absent.
- Two wrong PINs lock that PIN for 15 minutes.
- An **Admin** area behind the attendance PIN: the month sheet, correcting a
  day (Absent to Present, Leave, Clear) with a note, setting and removing
  employee PINs, unlocking, the settings (off days, the two times, how many
  tries, how long a lock lasts, approved devices), special days (a holiday, or
  a working Monday), the history of every change and wrong try, and Excel.
- Nothing for customers: no page, link, wording or request on the shop side.
- One fix that came with it: in the Customer Follow-up Excel file, a name or a
  note that starts with "=" is now plain text, not a formula.

## First-time setup (about five minutes)

1. Attendance -> **Admin** -> type the attendance PIN. Until you change it,
   it is the starting PIN you asked for.
2. **Settings** tab -> "Change the admin PIN". Do this first if any staff
   member knows the starting PIN: whoever has this PIN can correct a day.
3. **PINs** tab -> "Set PIN" for each employee (4 to 8 digits). An employee is
   counted from the day they get a PIN, or from the next day if it is given
   after 10:15 AM, so nobody is marked Absent for today by being added late.
4. Tell each employee their PIN in private.

## Good to know

- **Who sees the page:** every staff role is given the "Attendance"
  permission, so the page opens under whichever account the shop computer is
  logged in with. Untick it per role in Roles & Permissions if you want. The
  owner's own account (Admin role) is not on the attendance list; only
  employees are.
- **Any device:** as you chose, sign-in works on any phone or computer where a
  staff account is logged in. To limit it later: Settings -> "Sign-in only on
  approved devices", after approving each device from that device.
- **Forgotten admin PIN:** over SSH,
  `php artisan attendance:reset-admin-pin` puts the starting PIN back.
- **Branches:** an account limited to one branch sees and manages only that
  branch's employees, with or without the PIN.
- No new package, no cron job and no `.env` change.

## What was tested

- Script tests: 548 of 548 passed.
- Server tests (PHPUnit, in the clean copy this zip was made from): OK (1706 tests, 12848 assertions).
- The page itself in a real browser at phone width and at till width, in
  English and Bangla, against two weeks of activity recorded from the real
  server code: sign-in by touch and by keyboard, a wrong PIN, the lock, every
  kind of day, and all four admin tabs.
- Not tested on the live MySQL database: the tests run on a throwaway test
  database, and a second reviewer read the code for anything that behaves
  differently on MySQL.

## History

- 12 Nov: built on `suglow-CASH-LOCK-2026-11-12.zip`; bundle `app-Db73bDjj.js`;
  sha256 f28bd63114c702312cf17e92eabcc487112654fb6021563e87be8ad91b2f99fa.
  `suglow-HERO-STILL-2026-11-12.zip` was built on it, and every release since carries it.
- 13 Nov: attendance live (the attendance address answered 401 and real PINs were being set).
- 13 Nov: retired as above when the old zips moved to `old-releases-do-not-deploy\`.
