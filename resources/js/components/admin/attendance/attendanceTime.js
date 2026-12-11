/**
 * Dates and times for the Attendance page, worked out on the server's own
 * strings.
 *
 * Everything the server sends is a Bangladesh wall-clock value: a date as
 * `Y-m-d`, a sign-in time as `H:i:s`, a stamp as `Y-m-d H:i:s`. Building a
 * JavaScript `Date` out of one of those would read it in the browser's time
 * zone, so a till set to the wrong zone - or a phone travelling - could show
 * yesterday's board or decide a day had closed. Nothing here parses a stamp
 * into local time: the arithmetic runs on the pieces of the string, and the
 * one place a `Date` appears (`addSeconds`) uses the UTC getters only, which
 * makes it a plain calendar calculator with no zone in it.
 *
 * No imports on purpose: this module is exercised directly by
 * tests/js/attendance.test.js, which cannot load i18n or a .vue file.
 */

export const HOURS = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12];
export const MINUTES = Array.from({ length: 60 }, (value, index) => index);
export const MERIDIEMS = ["AM", "PM"];

export function pad2(value) {
    return String(value).padStart(2, "0");
}

/** The `Y-m-d` half of `Y-m-d H:i:s`; a bare date comes back unchanged. */
export function dateOf(stamp) {
    if (!stamp) {
        return "";
    }
    return String(stamp).trim().split(" ")[0];
}

/** The time half of a stamp, or a bare time, padded to `HH:mm:ss`. */
export function timeOf(stamp) {
    if (!stamp) {
        return "";
    }
    const parts = String(stamp).trim().split(" ");
    const time = parts.length > 1 ? parts[1] : parts[0];
    const [hour, minute, second] = time.split(":");

    if (hour === undefined || minute === undefined) {
        return "";
    }

    return pad2(Number(hour)) + ":" + pad2(Number(minute)) + ":" + pad2(Number(second || 0));
}

/**
 * 12-hour wording for a 24-hour server value: "09:05:30" or a whole stamp
 * becomes "9:05 AM". `meridiem` lets the page pass its own translated AM/PM.
 */
export function clockText(value, meridiem = { am: "AM", pm: "PM" }) {
    const time = timeOf(value);
    if (!time) {
        return "";
    }

    const [hour, minute] = time.split(":").map(Number);
    if (!Number.isFinite(hour) || !Number.isFinite(minute)) {
        return "";
    }

    const shown = hour % 12 === 0 ? 12 : hour % 12;

    return shown + ":" + pad2(minute) + " " + (hour < 12 ? meridiem.am : meridiem.pm);
}

/** "13:45" as the three selects hold it: {hour: 1, minute: 45, ampm: "PM"}. */
export function toParts(hhmm) {
    const time = timeOf(hhmm);
    const [hour, minute] = (time || "00:00:00").split(":").map(Number);

    return {
        hour: hour % 12 === 0 ? 12 : hour % 12,
        minute: minute,
        ampm: hour < 12 ? "AM" : "PM",
    };
}

/** The three selects back to the `H:i` the server validates. */
export function fromParts(parts) {
    const hour = Number(parts && parts.hour) || 12;
    const minute = Number(parts && parts.minute) || 0;
    const base = hour % 12;

    return pad2(parts && parts.ampm === "PM" ? base + 12 : base) + ":" + pad2(minute);
}

/**
 * A stamp plus some seconds, as a stamp. Used for the clock on the board: the
 * server's `now` plus the seconds since that answer arrived.
 */
export function addSeconds(stamp, seconds) {
    const date = dateOf(stamp);
    const time = timeOf(stamp);
    if (!date || !time) {
        return "";
    }

    const [year, month, day] = date.split("-").map(Number);
    const [hour, minute, second] = time.split(":").map(Number);
    // UTC in, UTC out: a calendar calculator, not a moment in any zone.
    const at = new Date(Date.UTC(year, month - 1, day, hour, minute, second) + (Number(seconds) || 0) * 1000);

    return at.getUTCFullYear() + "-" + pad2(at.getUTCMonth() + 1) + "-" + pad2(at.getUTCDate())
        + " " + pad2(at.getUTCHours()) + ":" + pad2(at.getUTCMinutes()) + ":" + pad2(at.getUTCSeconds());
}

/** The clock is at or past the start of `hhmm` (the opening time). */
export function reached(stamp, hhmm) {
    const time = timeOf(stamp);

    return !!time && !!hhmm && time >= hhmm + ":00";
}

/**
 * The clock is past the whole `hhmm` minute (the last time). The server
 * accepts 10:15:59 and refuses 10:16:00, so the page must draw the line in
 * the same place or the button would vanish a minute early.
 */
export function passed(stamp, hhmm) {
    const time = timeOf(stamp);

    return !!time && !!hhmm && time > hhmm + ":59";
}

/** "before" | "open" | "after", by the same rule as the server's. */
export function windowState(stamp, opensAt, lastTime) {
    if (!reached(stamp, opensAt)) {
        return "before";
    }

    return passed(stamp, lastTime) ? "after" : "open";
}

/** "2026-11" moved by whole months, without a Date and without a zone. */
export function monthShift(month, by) {
    const [year, number] = String(month || "").split("-").map(Number);
    if (!Number.isFinite(year) || !Number.isFinite(number)) {
        return month;
    }

    const index = year * 12 + (number - 1) + (Number(by) || 0);

    return Math.floor(index / 12) + "-" + pad2((index % 12) + 1);
}

/** The month a `Y-m-d` date (or a whole stamp) belongs to. */
export function monthOf(date) {
    return dateOf(date).slice(0, 7);
}

/** "November 2026" in the admin panel's language. */
export function monthLabel(month, locale = "en") {
    const [year, number] = String(month || "").split("-").map(Number);
    if (!Number.isFinite(year) || !Number.isFinite(number)) {
        return String(month || "");
    }

    try {
        return new Intl.DateTimeFormat(locale, { month: "long", year: "numeric", timeZone: "UTC" })
            .format(new Date(Date.UTC(year, number - 1, 1)));
    } catch (e) {
        // An unknown locale: the plain value is still readable.
        return month;
    }
}

/**
 * The day the vuepic picker was left on, as the `Y-m-d` the server wants.
 *
 * With utc="false" - a truthy string, which is how every picker in this admin
 * is written - the picker does not hand back a Date: it hands back that moment
 * as a UTC string ("2026-11-24T23:31:00.000Z" for the 25th picked at 5:31 in
 * the morning in Dhaka). Read back through the browser's own clock it is the
 * day that was tapped, whatever zone the browser is in. Cutting the first ten
 * characters off the string instead would save the day before.
 */
export function ymd(picked) {
    if (!picked) {
        return "";
    }

    const date = typeof picked.getFullYear === "function" ? picked : new Date(picked);
    if (Number.isNaN(date.getTime())) {
        return "";
    }

    return date.getFullYear() + "-" + pad2(date.getMonth() + 1) + "-" + pad2(date.getDate());
}

/**
 * A `Y-m-d` string as a local Date, for the picker only. Built from the three
 * numbers rather than `new Date(value)`, which would read it as UTC midnight
 * and show the day before west of Greenwich.
 */
export function parseYmd(value) {
    const date = dateOf(value);
    if (!date) {
        return null;
    }

    const [year, month, day] = date.split("-").map(Number);
    if (!Number.isFinite(year) || !Number.isFinite(month) || !Number.isFinite(day)) {
        return null;
    }

    return new Date(year, month - 1, day);
}

/** dd-mm-yyyy, as this admin panel shows dates. */
export function dmy(value) {
    const date = dateOf(value);

    return date ? date.split("-").reverse().join("-") : "";
}
