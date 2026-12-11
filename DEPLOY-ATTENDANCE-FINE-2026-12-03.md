> **DO NOT DEPLOY THIS ZIP (retired 2026-12-03).** It was live until suglow-GOOGLE-UPDATE-2026-12-03.zip, which is built on it and contains all of it (the attendance changes and the late-fine migration included). Deploying this one after GOOGLE-UPDATE would remove that release. Deploy it again only to undo GOOGLE-UPDATE.

# Deploy: Attendance without employee PIN + late fine (2026-12-03)

Zip: `suglow-ATTENDANCE-FINE-2026-12-03.zip`, built on the live `suglow-STORES-MAP-2026-11-23.zip`
(live bundle `app-xorGX7r7.js` checked 2026-12-03). New bundle: `app-CjlU_ANI.js`.

Only the attendance files change; everything else is byte-identical to STORES-MAP.
Never deploy STORES-MAP after this zip.

## What changes

- Staff no longer type a PIN. Each row on the Attendance board has a **Shift in** button: one tap.
- The admin area still needs the admin PIN. The old "PINs" tab is now **Employees**: add to /
  remove from attendance, and an own on-time limit per employee. Everyone who had a PIN stays on the list.
- **Up to 10:15**: on time. **10:16 - 12:30**: shift-in still works, late, fined **2 Tk per minute**
  (10:16 = 1 min = 2 Tk). **From 12:31**: shift-in closed, Absent.
- Late minutes and the fine are saved on the day's record: board, month sheet (orange ring,
  Late / Fine totals), Excel export and the Telegram message show them.
- New settings (Admin -> Settings): **Shift-in closes** (12:30) and **Late fine per minute (Tk)** (2; 0 = no fine).
- Deploy day: anyone the old rule already marked Absent at 10:16 today is taken back and can still shift in until 12:30.

## Migration (1)

`2026_12_03_000001_add_late_fine_to_attendances` adds `late_minutes` and `fine` (both nullable) to `attendances`.
Export the database in phpMyAdmin first.

## Commands (one per line)

Upload the zip into `public_html` with File Manager, then over SSH:

```
cd ~/domains/suglow.com/public_html
ls -lh suglow-ATTENDANCE-FINE-2026-12-03.zip
php artisan down
unzip -o suglow-ATTENDANCE-FINE-2026-12-03.zip -x public/llms.txt
rm suglow-ATTENDANCE-FINE-2026-12-03.zip
composer dump-autoload
php artisan optimize:clear
php artisan migrate --force
php artisan route:cache
php artisan view:cache
php artisan up
```

## One click

```
cd ~/domains/suglow.com/public_html && { [ -f suglow-ATTENDANCE-FINE-2026-12-03.zip ] || mv ~/suglow-ATTENDANCE-FINE-2026-12-03.zip . ; } && php artisan down --retry=60 && unzip -o suglow-ATTENDANCE-FINE-2026-12-03.zip -x public/llms.txt && rm suglow-ATTENDANCE-FINE-2026-12-03.zip && composer dump-autoload && php artisan optimize:clear && php artisan migrate --force && php artisan route:cache && php artisan view:cache ; php artisan up
```

## Checks after deploy

```
curl -s https://suglow.com/ | grep -o 'build/assets/app-[A-Za-z0-9_-]*[.]js' | head -1
curl -s -o /dev/null -w "%{http_code}\n" -H "Accept: application/json" https://suglow.com/api/admin/attendance/board
php artisan migrate:status | grep late_fine
```

- `build/assets/app-CjlU_ANI.js` = new bundle is live (anything else: the unzip did not happen).
- `401` = attendance routes are there; `404` = run `php artisan route:cache`.
- `Ran` beside `add_late_fine_to_attendances` = migration done.
- Then open Admin -> Attendance: rows show **Shift in**, and Admin -> Settings shows "Shift-in closes 12:30 PM" and "Late fine per minute 2".
