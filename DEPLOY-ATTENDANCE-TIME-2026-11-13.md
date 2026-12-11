# DO NOT DEPLOY: superseded (each employee's own last sign-in time, 13 November 2026)

**This zip must never be deployed again.** Its work went live with WARM-START on 13 November and
is in every later zip: WARM-START and ATTENDANCE-TELEGRAM (live since 13 November, bundle
`app-lLRWC5Nl.js`). Its migration (`attendance_pins.last_time`) is already in the live database.

- The zip is kept in `old-releases-do-not-deploy\` with every other old zip; its deploy commands
  are removed from this note. Only the newest zip stays in the project folder.
- Every zip is the whole codebase and the last one unzipped wins: deploying this one now would
  undo everything released after it, including the Telegram message on each sign-in. Deploy only
  the newest release a session hands over, using that zip's own DEPLOY note.

The rest of this note only describes the feature.

## What it adds

In **Attendance -> Admin -> PINs**, the form that sets an employee's PIN now
also has **Last time for sign-in**:

- **Same as the shop** (the time in the Settings tab, 10:15 AM unless you
  changed it). This is what everybody has until you choose otherwise.
- **A time of their own**, for example 9:30 AM for one employee and 2:00 PM
  for another.

After their own time that employee cannot sign in and is marked Absent. The
others are not affected: someone with a later time can still sign in after the
shop's time has passed, and someone with an earlier time is Absent as soon as
their own time has passed.

- For an employee who already has a PIN, press **Change PIN / time** and leave
  the two PIN boxes empty to change only the time.
- The employee's row shows "last time 2:00 PM" when they have a time of their
  own, and the board shows "sign in by 2:00 PM" under their name.
- If someone was already marked Absent today and you then give them a later
  time that has not passed yet, that automatic Absent is taken back and they
  can sign in. A sign-in or a mark you set yourself is never changed.
- Every change of a time is written in the History tab.
- The opening time (Settings) must stay before every employee's own time; the
  page tells you whose time is in the way.

## What was tested

- Script tests: 564 of 564 passed.
- Server tests (PHPUnit, in the clean copy this zip was made from): OK (1712 tests, 12922 assertions).
- Not checked in a browser this time: the new box uses the same three time
  selects as the Settings tab, which were checked in a browser on 2026-11-12.
- Not tested on the live MySQL database; the tests use a throwaway test
  database.

## History

- 13 Nov: built on `suglow-CASHIER-DRAWER-2026-11-13.zip`; bundle `app-vd1nLKsx.js`;
  sha256 be4913b6b3e2dbeceeb10835481c869e9c4fe411ae80bc42dc0af68c7636455e.
- 13 Nov: `suglow-WARM-START-2026-11-13.zip` was built on it and went live, which made this work
  live; every release since carries it.
- 13 Nov: retired as above when the old zips moved to `old-releases-do-not-deploy\`.
